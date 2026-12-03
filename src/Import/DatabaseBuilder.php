<?php

declare(strict_types=1);

namespace CallAtlas\Import;

use PDO;

/**
 * Builds a complete, self-contained lookup database from the parsed sources.
 * The file is written once and never modified afterwards; the API opens it read-only.
 */
final class DatabaseBuilder
{
    public const SCHEMA_VERSION = 1;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE meta (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        ) WITHOUT ROWID;

        CREATE TABLE source (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            url TEXT NOT NULL,
            license TEXT NOT NULL,
            attribution TEXT NOT NULL,
            version TEXT NOT NULL,
            retrieved TEXT NOT NULL,
            sha256 TEXT NOT NULL
        ) WITHOUT ROWID;

        CREATE TABLE entity (
            id INTEGER PRIMARY KEY,
            cty_prefix TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            adif INTEGER NOT NULL,
            is_dxcc INTEGER NOT NULL,
            dxcc_name TEXT NOT NULL,
            dxcc_prefix TEXT NOT NULL,
            iso_code TEXT,
            country_name TEXT
        );

        -- Prefixes (exact = 0) and exact callsigns (exact = 1) with all
        -- overrides already applied, so a lookup is a single indexed read.
        CREATE TABLE callsign_rule (
            exact INTEGER NOT NULL,
            pattern TEXT NOT NULL,
            entity_id INTEGER NOT NULL REFERENCES entity(id),
            continent TEXT NOT NULL,
            cq_zone INTEGER NOT NULL,
            itu_zone INTEGER NOT NULL,
            lat REAL NOT NULL,
            lon REAL NOT NULL,
            utc_offset REAL NOT NULL,
            coordinates_overridden INTEGER NOT NULL,
            PRIMARY KEY (exact, pattern)
        ) WITHOUT ROWID;

        CREATE TABLE region_ruleset (
            id TEXT PRIMARY KEY,
            country TEXT NOT NULL,
            version TEXT NOT NULL,
            region_type TEXT NOT NULL,
            basis TEXT NOT NULL,
            digit_suffix_gives_operating_region INTEGER NOT NULL,
            notes TEXT NOT NULL
        ) WITHOUT ROWID;

        CREATE TABLE region_rule (
            adif INTEGER NOT NULL,
            prefix TEXT NOT NULL,
            ruleset_id TEXT NOT NULL REFERENCES region_ruleset(id),
            name TEXT NOT NULL,
            subdivision_code TEXT NOT NULL,
            PRIMARY KEY (adif, prefix)
        ) WITHOUT ROWID;
        SQL;

    /**
     * @param array{content: string, url: string, retrieved: string} $cty
     * @param array<int, array{iso_code: ?string, country_name: ?string}> $countries
     * @param list<array<string, mixed>> $rulesets
     * @return string the dataset version written to the database
     */
    public function build(string $path, array $cty, array $countries, string $countriesSha256, array $rulesets): string
    {
        $data = (new CtyCsvParser())->parse($cty['content']);
        $ctySha256 = hash('sha256', $cty['content']);
        $version = $this->datasetVersion($data->version, $ctySha256, $countriesSha256, $rulesets);

        if (file_exists($path) && !unlink($path)) {
            throw new ImportError("Cannot replace $path.");
        }
        $db = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode = DELETE; PRAGMA foreign_keys = ON;');
        $db->beginTransaction();
        $db->exec(self::SCHEMA);

        $dxccNames = [];
        foreach ($data->entities as $entity) {
            if ($entity['is_dxcc']) {
                $dxccNames[$entity['adif']] ??= [$entity['name'], $entity['cty_prefix']];
            }
        }

        $insertEntity = $db->prepare('INSERT INTO entity (cty_prefix, name, adif, is_dxcc, dxcc_name, dxcc_prefix, iso_code, country_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $insertRule = $db->prepare('INSERT INTO callsign_rule VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($data->entities as $entity) {
            // WAE-only entities (*4U1V, *IT9, ...) share the ADIF number of the DXCC entity they belong to.
            [$dxccName, $dxccPrefix] = $dxccNames[$entity['adif']]
                ?? throw new ImportError("cty.csv: {$entity['cty_prefix']} refers to DXCC entity {$entity['adif']}, which has no line of its own.");
            $country = $countries[$entity['adif']] ?? ['iso_code' => null, 'country_name' => null];
            $insertEntity->execute([
                $entity['cty_prefix'], $entity['name'], $entity['adif'], (int) $entity['is_dxcc'],
                $dxccName, $dxccPrefix, $country['iso_code'], $country['country_name'],
            ]);
            $entityId = (int) $db->lastInsertId();
            foreach ($entity['rules'] as $rule) {
                $insertRule->execute([
                    (int) $rule['exact'], $rule['pattern'], $entityId, $rule['continent'], $rule['cq_zone'], $rule['itu_zone'],
                    $rule['lat'], $rule['lon'], $rule['utc_offset'], (int) $rule['coordinates_overridden'],
                ]);
            }
        }

        $insertRuleset = $db->prepare('INSERT INTO region_ruleset VALUES (?, ?, ?, ?, ?, ?, ?)');
        $insertRegion = $db->prepare('INSERT INTO region_rule VALUES (?, ?, ?, ?, ?)');
        $insertSource = $db->prepare('INSERT INTO source VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rulesets as $ruleset) {
            $insertRuleset->execute([
                $ruleset['id'], $ruleset['country'], $ruleset['version'], $ruleset['region_type'], $ruleset['basis'],
                (int) $ruleset['digit_suffix_gives_operating_region'], $ruleset['notes'],
            ]);
            foreach ($ruleset['dxcc_entities'] as $adif) {
                if (!isset($dxccNames[$adif])) {
                    throw new ImportError("Region rules '{$ruleset['id']}' refer to DXCC entity $adif, which is not in cty.csv.");
                }
                foreach ($ruleset['rules'] as $rule) {
                    $insertRegion->execute([$adif, $rule['prefix'], $ruleset['id'], $rule['name'], $rule['subdivision_code']]);
                }
            }
            $source = $ruleset['source'];
            $insertSource->execute([
                'regions-' . $ruleset['id'], $source['title'], $source['url'], $source['license'],
                $source['publisher'], $ruleset['version'], $source['retrieved'],
                hash('sha256', json_encode($ruleset, JSON_THROW_ON_ERROR)),
            ]);
        }

        $insertSource->execute([
            'cty', 'AD1C Country Files (cty.csv)', $cty['url'],
            'MIT-style permission notice by the Country Files author; full text: https://www.country-files.com/copyright/',
            'Country Files by Jim Reisert AD1C, https://www.country-files.com/',
            $data->version, $cty['retrieved'], $ctySha256,
        ]);
        $insertSource->execute([
            'countries', 'callatlas DXCC entity to ISO 3166-1 map (data/countries.csv)',
            'https://www.iso.org/iso-3166-country-codes.html', 'Maintained by the callatlas project; ISO 3166-1 alpha-2 codes',
            'callatlas contributors', substr($countriesSha256, 0, 12), $cty['retrieved'], $countriesSha256,
        ]);

        $insertMeta = $db->prepare('INSERT INTO meta VALUES (?, ?)');
        foreach ([
            'schema_version' => (string) self::SCHEMA_VERSION,
            'dataset_version' => $version,
            'cty_version' => $data->version,
            'built_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'duplicates_ignored' => (string) $data->duplicatesIgnored,
        ] as $key => $value) {
            $insertMeta->execute([$key, $value]);
        }
        $db->commit();
        $db->exec('ANALYZE; VACUUM;');
        $db = null;

        return $version;
    }

    /**
     * Same inputs give the same version, so ETags stay valid across rebuilds
     * and only change when the data does.
     *
     * @param list<array<string, mixed>> $rulesets
     */
    private function datasetVersion(string $ctyVersion, string $ctySha256, string $countriesSha256, array $rulesets): string
    {
        $fingerprint = hash('sha256', implode("\n", [
            self::SCHEMA_VERSION,
            $ctySha256,
            $countriesSha256,
            json_encode($rulesets, JSON_THROW_ON_ERROR),
        ]));
        return $ctyVersion . '-' . substr($fingerprint, 0, 10);
    }
}
