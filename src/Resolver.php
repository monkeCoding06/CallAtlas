<?php

declare(strict_types=1);

namespace CallAtlas;

/**
 * Turns a parsed query into the public lookup result.
 *
 * Order of precedence: an exact callsign listed in cty.csv, then the longest
 * matching prefix. Regions come from the versioned rule sets and are only
 * reported when they are certain for the location in question; the home
 * region of a portable or foreign-prefixed call is never reused for the
 * operating location.
 */
final class Resolver
{
    public const MAX_ALTERNATIVES = 5;

    private const LOCATION_FIELDS = ['continent', 'cq_zone', 'itu_zone', 'utc_offset'];

    /** @var array<string, true> source ids referenced by the current result */
    private array $usedSources = [];

    public function __construct(private readonly Dataset $dataset)
    {
    }

    /** @return array<string, mixed> */
    public function resolve(Query $query): array
    {
        $this->usedSources = [];
        $result = match ($query->kind) {
            'prefix' => $this->resolvePrefix($query),
            'callsign' => $this->resolveCallsign($query),
            'compound' => $this->resolveCompound($query),
        };

        return [
            'query' => [
                'normalized' => $query->normalized,
                'kind' => $query->kind,
                'modifiers' => $query->modifierNames(),
                'area_digit' => $query->areaDigit === null ? null : (int) $query->areaDigit,
            ],
            'status' => $result['status'],
            // A matching prefix says nothing about whether the callsign is issued or active.
            'callsign_assignment' => $query->kind === 'prefix' ? null : 'unverified',
            'operating' => $result['operating'] ?? null,
            'home' => $result['home'] ?? null,
            'alternatives' => array_slice($result['alternatives'] ?? [], 0, self::MAX_ALTERNATIVES),
            'alternatives_truncated' => ($result['alternatives_truncated'] ?? false) || count($result['alternatives'] ?? []) > self::MAX_ALTERNATIVES,
            'notes' => array_values(array_unique($result['notes'] ?? [])),
            'sources' => $this->dataset->sources(array_keys($this->usedSources)),
            'dataset' => ['version' => $this->dataset->version],
        ];
    }

    /** @return array<string, mixed> */
    private function resolvePrefix(Query $query): array
    {
        $prefix = $query->parts[0];
        $base = $this->dataset->longestPrefix($prefix);
        $extensions = $this->dataset->extensionsOf($prefix);
        $candidates = $base === null ? $extensions : [$base, ...$extensions];
        if ($candidates === []) {
            return ['status' => 'unmatched'];
        }

        $truncated = count($extensions) >= Dataset::MAX_CANDIDATE_GROUPS;
        $adifs = array_values(array_unique(array_column($candidates, 'adif')));
        if ($truncated) {
            // The capped groups may not show every entity, so ask for the entities directly.
            $adifs = array_values(array_unique([...$adifs, ...$this->dataset->entitiesUnder($prefix)]));
        }
        $entityIds = array_values(array_unique(array_column($candidates, 'entity_id')));

        // Only report what every possible match agrees on: OE2 can only be Austria,
        // but K could be the mainland, Alaska, Hawaii or one of many exceptions.
        $shared = [];
        foreach (self::LOCATION_FIELDS as $field) {
            $values = array_unique(array_map(static fn (array $c): string => var_export($c[$field], true), $candidates));
            $shared[$field] = !$truncated && count($values) === 1 ? $candidates[0][$field] : null;
        }
        $coordinateKeys = array_unique(array_map(static fn (array $c): string => $c['lat'] . '/' . $c['lon'], $candidates));
        $sharedCoordinates = !$truncated && count($coordinateKeys) === 1;

        $notes = [];
        $row = $candidates[0];
        if (count($adifs) === 1) {
            $region = $this->regionFor((int) $row['adif'], $prefix, true);
            $location = $this->location($row, ['type' => 'partial_prefix', 'value' => $prefix], $region, $prefix, $sharedCoordinates);
            if (count($entityIds) > 1) {
                $location['wae_entity'] = null;
            }
            foreach (self::LOCATION_FIELDS as $field) {
                $location[$field] = $shared[$field];
            }
            if (in_array(null, $shared, true) || !$sharedCoordinates) {
                $notes[] = 'partial_prefix_fields_differ';
            }
            if ($region === null && $this->hasRegionRules((int) $row['adif'])) {
                $notes[] = 'region_not_determined_by_prefix';
            }
            return ['status' => 'matched', 'operating' => $location, 'notes' => $notes];
        }

        $alternatives = [];
        foreach ($candidates as $candidate) {
            $alternatives[$candidate['adif']] ??= $this->alternative($candidate, $candidate['exact'] ? 'exact_callsign' : 'prefix');
        }
        $location = $this->emptyLocation(['type' => 'partial_prefix', 'value' => $prefix], $prefix);
        foreach (self::LOCATION_FIELDS as $field) {
            $location[$field] = $shared[$field];
        }
        // Several DXCC entities can still lie in one country (EA: Spain, Balearic and Canary Islands, Ceuta & Melilla).
        $isoCodes = array_unique(array_column($candidates, 'iso_code'));
        if (!$truncated && count($isoCodes) === 1 && $row['iso_code'] !== null) {
            $location['country'] = ['name' => $row['country_name'], 'iso_code' => $row['iso_code']];
            $location['label'] = $this->label($location);
        }
        return [
            'status' => 'ambiguous',
            'operating' => $location,
            'alternatives' => array_values($alternatives),
            'alternatives_truncated' => $truncated,
            'notes' => ['prefix_matches_several_entities'],
        ];
    }

    /** @return array<string, mixed> */
    private function resolveCallsign(Query $query): array
    {
        $callsign = $query->parts[0];
        $home = $this->locateCallsign($callsign);
        $plain = $query->modifiers === [] && $query->areaDigit === null;

        if ($plain) {
            return $home === null
                ? ['status' => 'unmatched']
                : ['status' => 'matched', 'operating' => $home, 'notes' => $this->exceptionNotes($home)];
        }

        $notes = [];
        $exact = $this->dataset->exactCallsign($query->normalized);
        if ($exact !== null) {
            // cty.csv lists some portable calls (EA6SX/2, VK2BYF/P) as exceptions of their own.
            $operating = $this->location($exact, ['type' => 'exact_callsign', 'value' => $query->normalized], null, $query->normalized);
            $notes[] = 'exact_callsign_exception';
        } elseif (($mode = $query->noEntityMode()) !== null) {
            $operating = $this->noEntityLocation($mode, $query->normalized);
            $notes[] = 'no_dxcc_entity_while_' . $mode;
        } elseif ($query->areaDigit !== null) {
            return $this->resolveAreaDigit($query, $callsign, $home);
        } elseif ($home === null) {
            return ['status' => 'unmatched'];
        } else {
            $operating = $home;
            $operating['resolved_from'] = $query->normalized;
            if ($query->stationMayHaveMoved() && $home['region'] !== null) {
                $operating['region'] = null;
                $operating['label'] = $this->label($operating);
                $notes[] = 'operating_region_unknown_for_portable_or_mobile';
            }
        }

        return [
            'status' => $home === null && $operating['match']['type'] !== 'exact_callsign' ? 'unmatched' : 'matched',
            'operating' => $operating,
            'home' => $home,
            'notes' => $notes,
        ];
    }

    /**
     * W1ABC/4 or OE3ABC/1: the digit replaces the call area digit. It names the
     * operating region only where the rule set says so (Austria, AFV § 22).
     *
     * @param array<string, mixed>|null $home
     * @return array<string, mixed>
     */
    private function resolveAreaDigit(Query $query, string $callsign, ?array $home): array
    {
        if ($home === null) {
            return ['status' => 'unmatched'];
        }
        $operatingCall = Query::withAreaDigit($callsign, $query->areaDigit);
        $row = $this->dataset->longestPrefix($operatingCall);
        if ($row === null || $row['adif'] !== $home['dxcc']['adif']) {
            $alternatives = [$this->alternativeFromLocation($home, 'home_entity')];
            if ($row !== null) {
                $alternatives[] = $this->alternative($row, 'area_digit_prefix');
            }
            return [
                'status' => 'ambiguous',
                'operating' => null,
                'home' => $home,
                'alternatives' => $alternatives,
                'notes' => ['area_digit_changes_entity'],
            ];
        }

        $region = $this->regionFor((int) $row['adif'], $operatingCall, false);
        if ($region !== null && !$this->dataset->ruleset($region['ruleset_id'])['digit_suffix_gives_operating_region']) {
            $region = null;
        }
        $notes = [];
        if ($region === null && $home['region'] !== null) {
            $notes[] = 'operating_region_unknown_for_portable_or_mobile';
        }
        $operating = $this->location($row, ['type' => 'prefix', 'value' => $row['pattern']], $region, $query->normalized);
        return ['status' => 'matched', 'operating' => $operating, 'home' => $home, 'notes' => $notes];
    }

    /** @return array<string, mixed> */
    private function resolveCompound(Query $query): array
    {
        [$first, $second] = $query->parts;
        $roles = $this->compoundRoles($first, $second);

        if ($roles === null) {
            $alternatives = [];
            foreach ([[$first, $second], [$second, $first]] as [$locationPrefix, $homeCall]) {
                $row = $this->dataset->longestPrefix($locationPrefix);
                $alternative = $row === null ? $this->unmatchedAlternative() : $this->alternative($row, 'location_prefix');
                $alternatives[] = ['location_prefix' => $locationPrefix, 'home_callsign' => $homeCall] + $alternative;
            }
            return ['status' => 'ambiguous', 'alternatives' => $alternatives, 'notes' => ['ambiguous_slash_notation']];
        }

        [$locationPrefix, $homeCall] = $roles;
        $home = $this->locateCallsign($homeCall);
        $notes = [];

        $exact = $this->dataset->exactCallsign($query->normalized);
        if ($exact !== null) {
            $operating = $this->location($exact, ['type' => 'exact_callsign', 'value' => $query->normalized], null, $query->normalized);
            $notes[] = 'exact_callsign_exception';
        } elseif (($mode = $query->noEntityMode()) !== null) {
            $operating = $this->noEntityLocation($mode, $query->normalized);
            $notes[] = 'no_dxcc_entity_while_' . $mode;
        } else {
            $row = $this->dataset->longestPrefix($locationPrefix);
            if ($row === null) {
                return ['status' => 'unmatched', 'home' => $home, 'notes' => ['location_prefix_not_found']];
            }
            // The location prefix alone decides the region (OE2/DL1ABC is in Salzburg).
            // Nothing from the home call carries over.
            $region = $this->regionFor((int) $row['adif'], $locationPrefix, false);
            $operating = $this->location($row, ['type' => 'location_prefix', 'value' => $row['pattern']], $region, $query->normalized);
        }

        return ['status' => 'matched', 'operating' => $operating, 'home' => $home, 'notes' => $notes];
    }

    /**
     * Decides which part of X/Y is the location prefix. A part that isn't shaped
     * like a callsign is the prefix (DL/OE2FOX). If both are, a part that is
     * itself a listed prefix wins (VP2E/W1ABC); otherwise we can't tell.
     *
     * @return array{string, string}|null [location prefix, home callsign]
     */
    private function compoundRoles(string $first, string $second): ?array
    {
        $firstIsCall = Query::looksLikeCallsign($first);
        $secondIsCall = Query::looksLikeCallsign($second);
        if ($firstIsCall !== $secondIsCall) {
            return $firstIsCall ? [$second, $first] : [$first, $second];
        }
        $firstIsPrefix = $this->dataset->isListedPrefix($first);
        $secondIsPrefix = $this->dataset->isListedPrefix($second);
        if ($firstIsPrefix === $secondIsPrefix) {
            return null;
        }
        return $firstIsPrefix ? [$first, $second] : [$second, $first];
    }

    /** Location of a plain callsign: exact entry first, else the longest prefix. @return array<string, mixed>|null */
    private function locateCallsign(string $callsign): ?array
    {
        $exact = $this->dataset->exactCallsign($callsign);
        $row = $exact ?? $this->dataset->longestPrefix($callsign);
        if ($row === null) {
            return null;
        }
        $match = $exact !== null
            ? ['type' => 'exact_callsign', 'value' => $callsign]
            : ['type' => 'prefix', 'value' => $row['pattern']];
        return $this->location($row, $match, $this->regionFor((int) $row['adif'], $callsign, false), $callsign);
    }

    /**
     * The region rule matching $value, where a rule prefix must be followed by
     * a letter or the end, so OE2 matches OE2FOX and OE2 but not OE20ABC.
     * With $partial set, $value is an incomplete prefix and every more specific
     * rule must agree, otherwise the region is unknown.
     *
     * @return array<string, mixed>|null
     */
    private function regionFor(int $adif, string $value, bool $partial): ?array
    {
        $rules = $this->dataset->regionRules($adif, $value, $partial);
        $match = null;
        $extensions = [];
        foreach ($rules as $rule) {
            $length = strlen($rule['prefix']);
            if ($length > strlen($value)) {
                $extensions[] = $rule;
                continue;
            }
            $next = $value[$length] ?? '';
            if (str_starts_with($value, $rule['prefix']) && !ctype_digit($next) && ($match === null || $length > strlen($match['prefix']))) {
                $match = $rule;
            }
        }
        if ($match === null) {
            return null;
        }
        foreach ($extensions as $extension) {
            if ($extension['subdivision_code'] !== $match['subdivision_code']) {
                return null;
            }
        }
        return $match;
    }

    private function hasRegionRules(int $adif): bool
    {
        return $this->dataset->regionRules($adif, '', true) !== [];
    }

    /**
     * @param array<string, mixed> $row
     * @param array{type: string, value: string} $match
     * @param array<string, mixed>|null $region
     * @return array<string, mixed>
     */
    private function location(array $row, array $match, ?array $region, string $callsign, bool $withCoordinates = true): array
    {
        $this->usedSources['cty'] = true;
        if ($row['iso_code'] !== null) {
            $this->usedSources['countries'] = true;
        }
        $regionOut = null;
        if ($region !== null) {
            $ruleset = $this->dataset->ruleset($region['ruleset_id']);
            $this->usedSources['regions-' . $region['ruleset_id']] = true;
            $regionOut = [
                'name' => $region['name'],
                'type' => $ruleset['region_type'],
                'subdivision_code' => $region['subdivision_code'],
                'basis' => $ruleset['basis'],
                'matched_prefix' => $region['prefix'],
                'source' => 'regions-' . $region['ruleset_id'],
            ];
        }

        $location = [
            'resolved_from' => $callsign,
            'label' => null,
            'match' => $match,
            'country' => $row['iso_code'] === null ? null : ['name' => $row['country_name'], 'iso_code' => $row['iso_code']],
            'dxcc' => ['name' => $row['dxcc_name'], 'adif' => (int) $row['adif'], 'primary_prefix' => $row['dxcc_prefix']],
            'wae_entity' => $row['is_dxcc'] ? null : ['name' => $row['entity_name'], 'prefix' => ltrim($row['cty_prefix'], '*')],
            'region' => $regionOut,
            'continent' => $row['continent'],
            'cq_zone' => (int) $row['cq_zone'],
            'itu_zone' => (int) $row['itu_zone'],
            'utc_offset' => (float) $row['utc_offset'],
            'coordinates' => $withCoordinates ? [
                'lat' => (float) $row['lat'],
                'lon' => (float) $row['lon'],
                // Entity or prefix centres from cty.csv: a representative point, never a station's QTH.
                'scope' => $row['coordinates_overridden'] ? 'prefix' : ($row['is_dxcc'] ? 'dxcc_entity' : 'wae_entity'),
                'is_station_location' => false,
            ] : null,
        ];
        $location['label'] = $this->label($location);
        return $location;
    }

    /**
     * @param array{type: string, value: string} $match
     * @return array<string, mixed>
     */
    private function emptyLocation(array $match, string $callsign): array
    {
        return [
            'resolved_from' => $callsign,
            'label' => null,
            'match' => $match,
            'country' => null,
            'dxcc' => null,
            'wae_entity' => null,
            'region' => null,
            'continent' => null,
            'cq_zone' => null,
            'itu_zone' => null,
            'utc_offset' => null,
            'coordinates' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function noEntityLocation(string $mode, string $callsign): array
    {
        $location = $this->emptyLocation(['type' => 'no_entity', 'value' => $mode], $callsign);
        $location['label'] = $mode === 'maritime_mobile' ? 'Maritime mobile' : 'Aeronautical mobile';
        return $location;
    }

    /** "Austria · Salzburg", "Austria", or the DXCC name where no country is established. */
    private function label(array $location): ?string
    {
        $name = $location['country']['name'] ?? $location['dxcc']['name'] ?? null;
        if ($name === null) {
            return null;
        }
        return $location['region'] === null ? $name : $name . ' · ' . $location['region']['name'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function alternative(array $row, string $via): array
    {
        $this->usedSources['cty'] = true;
        if ($row['iso_code'] !== null) {
            $this->usedSources['countries'] = true;
        }
        $country = $row['iso_code'] === null ? null : ['name' => $row['country_name'], 'iso_code' => $row['iso_code']];
        return [
            'label' => $row['dxcc_name'],
            'via' => $via,
            'matched' => $row['pattern'],
            'country' => $country,
            'dxcc' => ['name' => $row['dxcc_name'], 'adif' => (int) $row['adif'], 'primary_prefix' => $row['dxcc_prefix']],
        ];
    }

    /** @return array<string, mixed> */
    private function unmatchedAlternative(): array
    {
        return ['label' => null, 'via' => 'location_prefix', 'matched' => null, 'country' => null, 'dxcc' => null];
    }

    /**
     * @param array<string, mixed> $location
     * @return array<string, mixed>
     */
    private function alternativeFromLocation(array $location, string $via): array
    {
        return [
            'label' => $location['dxcc']['name'],
            'via' => $via,
            'matched' => $location['match']['value'],
            'country' => $location['country'],
            'dxcc' => $location['dxcc'],
        ];
    }

    /**
     * @param array<string, mixed> $location
     * @return list<string>
     */
    private function exceptionNotes(array $location): array
    {
        return $location['match']['type'] === 'exact_callsign' ? ['exact_callsign_exception'] : [];
    }
}
