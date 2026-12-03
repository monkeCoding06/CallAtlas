<?php

declare(strict_types=1);

namespace CallAtlas\Import;

/**
 * Parses AD1C's cty.csv (https://www.country-files.com/). The file is treated
 * as untrusted input: every field is checked and anything unexpected aborts
 * the import with the line number.
 *
 * Quirks of the format, all documented at https://www.country-files.com/cty-dat-format/:
 *  - Longitudes are positive for West and UTC offsets have the opposite sign
 *    (Germany is listed as -1.0). Both are flipped here so callers get the usual
 *    East-positive longitude and UTC+1 for Germany. Flipping uses 0.0 - x
 *    because -x would turn 0.0 into -0.0, which JSON prints as "-0.0".
 *  - "=CALL" entries are exact callsigns, not prefixes.
 *  - Per-entry overrides: (n) CQ zone, [n] ITU zone, <lat/long>, {continent}, ~offset~.
 *  - A primary prefix starting with "*" is a WAE-only entity, not a DXCC entity.
 *  - The release date is hidden as the pseudo callsign =VERyyyymmdd.
 *  - The first occurrence of a duplicate prefix or callsign wins.
 */
final class CtyCsvParser
{
    private const CONTINENTS = ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'];
    private const MAX_PATTERN_LENGTH = 20;

    public function parse(string $csv): CtyData
    {
        if (preg_match('/[^\x00-\x7F]/', $csv) === 1) {
            throw new ImportError('cty.csv contains non-ASCII bytes.');
        }
        $lines = preg_split('/\r?\n/', rtrim($csv, "\r\n"));
        $entities = [];
        $seen = [];
        $version = null;
        $duplicates = 0;

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $fields = explode(',', $line);
            if (count($fields) !== 10) {
                throw new ImportError("cty.csv line $lineNumber: expected 10 fields, got " . count($fields) . '.');
            }
            [$primary, $name, $adif, $continent, $cq, $itu, $lat, $lon, $offset, $list] = $fields;

            // Primary prefixes may carry a lowercase tag to tell entities apart: 3D2/c, FT/z, VP8/h.
            if (preg_match('#^\*?[A-Z0-9]{1,6}(/[a-z])?$#', $primary) !== 1) {
                throw new ImportError("cty.csv line $lineNumber: invalid primary prefix.");
            }
            if (preg_match('/^[\x20-\x7E]{1,64}$/', $name) !== 1 || trim($name) !== $name) {
                throw new ImportError("cty.csv line $lineNumber: invalid entity name.");
            }
            if (isset($entities[$primary])) {
                throw new ImportError("cty.csv line $lineNumber: primary prefix $primary appears twice.");
            }

            $entity = [
                'cty_prefix' => $primary,
                'name' => $name,
                'adif' => $this->int($adif, 1, 999, $lineNumber, 'entity number'),
                'is_dxcc' => !str_starts_with($primary, '*'),
                'continent' => $this->continent($continent, $lineNumber),
                'cq_zone' => $this->int($cq, 1, 40, $lineNumber, 'CQ zone'),
                'itu_zone' => $this->int($itu, 1, 90, $lineNumber, 'ITU zone'),
                'lat' => $this->float($lat, -90, 90, $lineNumber, 'latitude'),
                'lon' => 0.0 - $this->float($lon, -180, 180, $lineNumber, 'longitude'),
                'utc_offset' => 0.0 - $this->float($offset, -14, 14, $lineNumber, 'UTC offset'),
                'rules' => [],
            ];

            if (!str_ends_with($list, ';')) {
                throw new ImportError("cty.csv line $lineNumber: prefix list must end with ';'.");
            }
            $tokens = preg_split('/ +/', trim(substr($list, 0, -1)), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($tokens as $token) {
                $rule = $this->rule($token, $entity, $lineNumber);
                if ($rule['exact'] && preg_match('/^VER(\d{8})$/', $rule['pattern'], $m) === 1) {
                    $version ??= $m[1];
                    continue;
                }
                $key = ($rule['exact'] ? '=' : '') . $rule['pattern'];
                if (isset($seen[$key])) {
                    $duplicates++;
                    continue;
                }
                $seen[$key] = true;
                $entity['rules'][] = $rule;
            }
            $entities[$primary] = $entity;
        }

        if ($version === null) {
            throw new ImportError('cty.csv has no =VERyyyymmdd version marker.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Ymd', $version);
        if ($date === false || $date->format('Ymd') !== $version) {
            throw new ImportError("cty.csv version marker VER$version is not a valid date.");
        }

        return new CtyData($version, array_values($entities), $duplicates);
    }

    /**
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    private function rule(string $token, array $entity, int $lineNumber): array
    {
        $pattern = '#^(=?)([A-Z0-9/]{1,' . self::MAX_PATTERN_LENGTH . '})((?:\(\d+\)|\[\d+\]|<[-0-9.]+/[-0-9.]+>|\{[A-Z]{2}\}|~[-0-9.]+~)*)$#';
        if (preg_match($pattern, $token, $m) !== 1) {
            throw new ImportError("cty.csv line $lineNumber: invalid prefix entry '" . substr($token, 0, 40) . "'.");
        }
        $rule = [
            'pattern' => $m[2],
            'exact' => $m[1] === '=',
            'continent' => $entity['continent'],
            'cq_zone' => $entity['cq_zone'],
            'itu_zone' => $entity['itu_zone'],
            'lat' => $entity['lat'],
            'lon' => $entity['lon'],
            'utc_offset' => $entity['utc_offset'],
            'coordinates_overridden' => false,
        ];
        preg_match_all('#\((\d+)\)|\[(\d+)\]|<([-0-9.]+)/([-0-9.]+)>|\{([A-Z]{2})\}|~([-0-9.]+)~#', $m[3], $overrides, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($overrides as $o) {
            if ($o[1] !== null) {
                $rule['cq_zone'] = $this->int($o[1], 1, 40, $lineNumber, 'CQ zone override');
            } elseif ($o[2] !== null) {
                $rule['itu_zone'] = $this->int($o[2], 1, 90, $lineNumber, 'ITU zone override');
            } elseif ($o[3] !== null) {
                $rule['lat'] = $this->float($o[3], -90, 90, $lineNumber, 'latitude override');
                $rule['lon'] = 0.0 - $this->float($o[4], -180, 180, $lineNumber, 'longitude override');
                $rule['coordinates_overridden'] = true;
            } elseif ($o[5] !== null) {
                $rule['continent'] = $this->continent($o[5], $lineNumber);
            } else {
                $rule['utc_offset'] = 0.0 - $this->float($o[6], -14, 14, $lineNumber, 'UTC offset override');
            }
        }
        return $rule;
    }

    private function int(string $value, int $min, int $max, int $lineNumber, string $what): int
    {
        if (preg_match('/^\d{1,3}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new ImportError("cty.csv line $lineNumber: invalid $what '" . substr($value, 0, 10) . "'.");
        }
        return (int) $value;
    }

    private function float(string $value, float $min, float $max, int $lineNumber, string $what): float
    {
        if (preg_match('/^-?\d{1,3}(\.\d{1,4})?$/', $value) !== 1 || (float) $value < $min || (float) $value > $max) {
            throw new ImportError("cty.csv line $lineNumber: invalid $what '" . substr($value, 0, 10) . "'.");
        }
        return (float) $value;
    }

    private function continent(string $value, int $lineNumber): string
    {
        if (!in_array($value, self::CONTINENTS, true)) {
            throw new ImportError("cty.csv line $lineNumber: invalid continent '" . substr($value, 0, 10) . "'.");
        }
        return $value;
    }
}
