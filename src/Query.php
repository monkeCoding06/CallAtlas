<?php

declare(strict_types=1);

namespace CallAtlas;

/**
 * A validated, normalized lookup query.
 *
 * kind is one of:
 *  - "prefix":   a bare or partial prefix such as OE, OE2, KH6 (no suffix letters after the call area digit)
 *  - "callsign": a single full callsign such as OE2FOX, optionally with modifiers (OE2FOX/P)
 *  - "compound": a callsign combined with a location prefix (DL/OE2FOX, W1ABC/KH6), or two parts whose roles the resolver must decide
 */
final class Query
{
    public const MAX_LENGTH = 32;

    /**
     * Operating suffixes we understand. The value says whether the station may be
     * somewhere other than its home call area, so its home region must not be reused.
     */
    public const MODIFIERS = [
        'P' => 'portable',
        'M' => 'mobile',
        'A' => 'alternative_location',
        'B' => 'beacon',
        'QRP' => 'low_power',
        'MM' => 'maritime_mobile',
        'AM' => 'aeronautical_mobile',
    ];

    /** Modifiers that don't move the station: QRP only says something about power. */
    private const STATIONARY_MODIFIERS = ['QRP'];

    /**
     * @param list<string> $parts      non-modifier segments in input order (1 or 2)
     * @param list<string> $modifiers  modifier segments in input order, without the area digit
     */
    private function __construct(
        public readonly string $normalized,
        public readonly string $kind,
        public readonly array $parts,
        public readonly array $modifiers,
        public readonly ?string $areaDigit,
    ) {
    }

    public static function parse(string $raw): self
    {
        if (strlen($raw) > self::MAX_LENGTH * 2) {
            throw new InvalidQuery('query_too_long', 'The query must be at most ' . self::MAX_LENGTH . ' characters.');
        }
        $trimmed = trim($raw, " \t\r\n");
        if ($trimmed === '') {
            throw new InvalidQuery('missing_query', 'Pass a callsign or prefix in the q parameter.');
        }
        if (strlen($trimmed) > self::MAX_LENGTH) {
            throw new InvalidQuery('query_too_long', 'The query must be at most ' . self::MAX_LENGTH . ' characters.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidQuery('control_character', 'The query contains control characters.');
        }
        // strtoupper only touches ASCII letters since PHP 8.2, and anything else is rejected right after.
        $normalized = strtoupper($trimmed);
        if (preg_match('#^[A-Z0-9/]+$#', $normalized) !== 1) {
            throw new InvalidQuery('unsupported_character', 'Only letters A-Z, digits and "/" are allowed.');
        }

        $segments = explode('/', $normalized);
        if (in_array('', $segments, true)) {
            throw new InvalidQuery('unsupported_syntax', 'Empty segment: "/" must separate a callsign from a prefix or suffix.');
        }

        [$parts, $modifiers, $areaDigit] = self::splitModifiers($segments);

        if (count($parts) === 1) {
            if (self::looksLikeCallsign($parts[0])) {
                return new self($normalized, 'callsign', $parts, $modifiers, $areaDigit);
            }
            if ($modifiers !== [] || $areaDigit !== null) {
                throw new InvalidQuery('unsupported_syntax', 'Suffixes like /P need a full callsign, not a prefix.');
            }
            return new self($normalized, 'prefix', $parts, [], null);
        }

        if (!self::looksLikeCallsign($parts[0]) && !self::looksLikeCallsign($parts[1])) {
            throw new InvalidQuery('unsupported_syntax', 'A compound call needs a full callsign, e.g. DL/OE2FOX.');
        }
        if ($areaDigit !== null) {
            throw new InvalidQuery('unsupported_syntax', 'Use either a location prefix or a call area digit, not both.');
        }
        return new self($normalized, 'compound', $parts, $modifiers, null);
    }

    /**
     * A full callsign has a prefix with at least one letter, a call area digit and
     * suffix letters: OE2FOX, 9A1A, 2E0ABC, 3D2AB. A bare prefix like OE2, 9A or KH6 doesn't.
     */
    public static function looksLikeCallsign(string $segment): bool
    {
        return preg_match('/^[A-Z0-9]*[A-Z][0-9]+[A-Z]+$/', $segment) === 1;
    }

    /** True when a suffix means the station may operate outside its home call area. */
    public function stationMayHaveMoved(): bool
    {
        return array_diff($this->modifiers, self::STATIONARY_MODIFIERS) !== [];
    }

    /** "maritime_mobile" or "aeronautical_mobile" when the station is in no DXCC entity at all. */
    public function noEntityMode(): ?string
    {
        foreach (['MM', 'AM'] as $modifier) {
            if (in_array($modifier, $this->modifiers, true)) {
                return self::MODIFIERS[$modifier];
            }
        }
        return null;
    }

    /** @return list<string> descriptive names of the modifiers, e.g. ["portable", "low_power"] */
    public function modifierNames(): array
    {
        return array_map(static fn (string $m): string => self::MODIFIERS[$m], $this->modifiers);
    }

    /**
     * Peels known suffixes (and one call area digit) off the end. They only count
     * as suffixes after the first segment, so M/DL1ABC still means "England".
     *
     * @param list<string> $segments
     * @return array{list<string>, list<string>, ?string}
     */
    private static function splitModifiers(array $segments): array
    {
        $modifiers = [];
        $areaDigit = null;
        while (count($segments) > 1) {
            $last = $segments[count($segments) - 1];
            if (isset(self::MODIFIERS[$last])) {
                $modifiers[] = $last;
            } elseif (preg_match('/^[0-9]$/', $last) === 1) {
                if ($areaDigit !== null) {
                    throw new InvalidQuery('unsupported_syntax', 'Only one call area digit suffix is allowed.');
                }
                $areaDigit = $last;
            } else {
                break;
            }
            array_pop($segments);
        }
        if (count($segments) > 2) {
            throw new InvalidQuery('unsupported_syntax', 'Too many "/" segments; use PREFIX/CALL or CALL/PREFIX plus optional suffixes.');
        }
        if (count(array_unique($modifiers)) !== count($modifiers)) {
            throw new InvalidQuery('unsupported_syntax', 'A suffix is repeated.');
        }
        return [array_values($segments), array_reverse($modifiers), $areaDigit];
    }

    /** Callsign with the call area digit replaced by the /digit suffix (W1ABC/4 → W4ABC), or the call unchanged. */
    public static function withAreaDigit(string $callsign, ?string $digit): string
    {
        if ($digit === null) {
            return $callsign;
        }
        return (string) preg_replace('/^(.*?)[0-9]([A-Z]+)$/', '${1}' . $digit . '${2}', $callsign);
    }
}
