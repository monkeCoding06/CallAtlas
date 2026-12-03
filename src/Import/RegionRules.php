<?php

declare(strict_types=1);

namespace CallAtlas\Import;

/**
 * Loads and validates the regional rule sets in data/regions/*.json.
 *
 * Each file covers one country and maps call area prefixes (OE2, VK3, ...) to a
 * subdivision. Rules are versioned and cite their source, so contributors can
 * add a country without touching PHP. See docs/DATA_SOURCES.md for the format.
 */
final class RegionRules
{
    private const TOP_LEVEL_KEYS = ['id', 'country', 'dxcc_entities', 'version', 'region_type', 'basis', 'digit_suffix_gives_operating_region', 'source', 'notes', 'rules'];
    private const SOURCE_KEYS = ['title', 'publisher', 'url', 'provision', 'license', 'retrieved'];
    private const RULE_KEYS = ['prefix', 'name', 'subdivision_code'];
    /**
     * What the region says about a callsign. Austria ties the digit to the fixed
     * station location (AFV § 5), Canada to where the licensee lives (RIC-9).
     */
    private const BASES = ['fixed_station_location', 'licensee_residence'];

    /** @return list<array<string, mixed>> */
    public function loadDirectory(string $directory): array
    {
        $files = glob(rtrim($directory, '/\\') . '/*.json');
        if ($files === false) {
            throw new ImportError("Cannot list region rules in $directory.");
        }
        sort($files);
        $rulesets = [];
        $claimed = [];
        foreach ($files as $file) {
            $ruleset = $this->loadFile($file);
            if (isset($rulesets[$ruleset['id']])) {
                throw new ImportError(basename($file) . ": rule set id {$ruleset['id']} is used twice.");
            }
            foreach ($ruleset['dxcc_entities'] as $adif) {
                if (isset($claimed[$adif])) {
                    throw new ImportError(basename($file) . ": DXCC entity $adif already has rules in {$claimed[$adif]}.");
                }
                $claimed[$adif] = basename($file);
            }
            $rulesets[$ruleset['id']] = $ruleset;
        }
        return array_values($rulesets);
    }

    /** @return array<string, mixed> */
    public function loadFile(string $file): array
    {
        $name = basename($file);
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new ImportError("Cannot read $name.");
        }
        try {
            $ruleset = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ImportError("$name: invalid JSON ({$e->getMessage()}).");
        }
        if (!is_array($ruleset)) {
            throw new ImportError("$name: expected a JSON object.");
        }

        $this->requireKeys($ruleset, self::TOP_LEVEL_KEYS, $name);
        $this->requireString($ruleset['id'], '/^[a-z0-9-]{2,32}$/', "$name: id");
        $this->requireString($ruleset['country'], '/^[A-Z]{2}$/', "$name: country");
        $this->requireString($ruleset['version'], '/^\d{4}-\d{2}-\d{2}(\.\d+)?$/', "$name: version");
        $this->requireString($ruleset['region_type'], '/^[a-z_]{3,32}$/', "$name: region_type");
        if (!in_array($ruleset['basis'], self::BASES, true)) {
            throw new ImportError("$name: basis must be one of " . implode(', ', self::BASES) . '.');
        }
        if (!is_bool($ruleset['digit_suffix_gives_operating_region'])) {
            throw new ImportError("$name: digit_suffix_gives_operating_region must be true or false.");
        }
        if (!is_string($ruleset['notes'])) {
            throw new ImportError("$name: notes must be a string.");
        }
        if (!is_array($ruleset['dxcc_entities']) || $ruleset['dxcc_entities'] === [] || !array_is_list($ruleset['dxcc_entities'])) {
            throw new ImportError("$name: dxcc_entities must be a non-empty list.");
        }
        foreach ($ruleset['dxcc_entities'] as $adif) {
            if (!is_int($adif) || $adif < 1 || $adif > 999) {
                throw new ImportError("$name: dxcc_entities must contain ADIF entity numbers.");
            }
        }

        if (!is_array($ruleset['source'])) {
            throw new ImportError("$name: source must be an object.");
        }
        $this->requireKeys($ruleset['source'], self::SOURCE_KEYS, "$name: source");
        foreach (self::SOURCE_KEYS as $key) {
            $this->requireString($ruleset['source'][$key], '/^.{1,500}$/u', "$name: source.$key");
        }
        $this->requireString($ruleset['source']['url'], '#^https://#', "$name: source.url");

        if (!is_array($ruleset['rules']) || $ruleset['rules'] === [] || !array_is_list($ruleset['rules'])) {
            throw new ImportError("$name: rules must be a non-empty list.");
        }
        $prefixes = [];
        foreach ($ruleset['rules'] as $i => $rule) {
            $where = "$name: rules[$i]";
            if (!is_array($rule)) {
                throw new ImportError("$where must be an object.");
            }
            $this->requireKeys($rule, self::RULE_KEYS, $where);
            $this->requireString($rule['prefix'], '/^[A-Z0-9]{1,6}$/', "$where.prefix");
            $this->requireString($rule['name'], '/^\S.{0,63}$/u', "$where.name");
            $this->requireString($rule['subdivision_code'], '/^' . $ruleset['country'] . '-[A-Z0-9]{1,3}$/', "$where.subdivision_code");
            if (isset($prefixes[$rule['prefix']])) {
                throw new ImportError("$where: prefix {$rule['prefix']} is listed twice.");
            }
            $prefixes[$rule['prefix']] = true;
        }
        return $ruleset;
    }

    /**
     * @param array<mixed> $object
     * @param list<string> $keys
     */
    private function requireKeys(array $object, array $keys, string $where): void
    {
        $actual = array_keys($object);
        sort($actual);
        $expected = $keys;
        sort($expected);
        if ($actual !== $expected) {
            throw new ImportError("$where: expected exactly the keys " . implode(', ', $keys) . '.');
        }
    }

    private function requireString(mixed $value, string $pattern, string $where): void
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new ImportError("$where is missing or invalid.");
        }
    }
}
