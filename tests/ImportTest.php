<?php

declare(strict_types=1);

use CallAtlas\Import\CountryMap;
use CallAtlas\Import\CtyCsvParser;
use CallAtlas\Import\ImportError;
use CallAtlas\Import\RegionRules;

/** @return array<string, array<string, mixed>> entities of the real-line fixture, keyed by cty prefix */
function sample_entities(): array
{
    static $entities = null;
    if ($entities === null) {
        $data = (new CtyCsvParser())->parse(file_get_contents(FIXTURES . '/cty-sample.csv'));
        $entities = array_column($data->entities, null, 'cty_prefix');
    }
    return $entities;
}

/** @return array<string, mixed> the rule for a pattern within one entity */
function sample_rule(string $entity, string $pattern, bool $exact): array
{
    foreach (sample_entities()[$entity]['rules'] as $rule) {
        if ($rule['pattern'] === $pattern && $rule['exact'] === $exact) {
            return $rule;
        }
    }
    throw new AssertionFailed("no rule $pattern in $entity");
}

function write_temp(string $name, string $content): string
{
    $path = temp_dir() . '/' . $name;
    file_put_contents($path, $content);
    return $path;
}

/** @return array<string, mixed> a valid rule set to break in tests */
function valid_ruleset(): array
{
    return json_decode(file_get_contents(PROJECT_DIR . '/data/regions/at.json'), true);
}

return [
    'reads the version from the =VER marker and not as a callsign' => function (): void {
        $data = (new CtyCsvParser())->parse(file_get_contents(FIXTURES . '/cty-sample.csv'));
        assert_same('20261130', $data->version);
        foreach ($data->entities as $entity) {
            foreach ($entity['rules'] as $rule) {
                assert_true(!str_starts_with($rule['pattern'], 'VER2'), 'VER marker must not become a callsign');
            }
        }
    },

    'flips longitude and UTC offset to East-positive' => function (): void {
        $cases = [
            // cty prefix => [lat, lon, utc_offset] as the API must report them
            'OE' => [47.33, 13.33, 1.0],
            'DL' => [51.0, 10.0, 1.0],
            'K' => [37.6, -91.87, -5.0],
            'KH6' => [21.12, -157.48, -10.0],
            'VK' => [-23.7, 132.33, 10.0],
            '3D2/c' => [-22.0, 175.0, 12.0],
        ];
        foreach ($cases as $prefix => [$lat, $lon, $offset]) {
            $entity = sample_entities()[$prefix];
            assert_same($lat, $entity['lat'], "$prefix lat");
            assert_same($lon, $entity['lon'], "$prefix lon");
            assert_same($offset, $entity['utc_offset'], "$prefix utc offset");
        }
    },

    'never produces negative zero' => function (): void {
        $line = 'G,England,223,EU,14,27,52.77,0.00,0.0,G;';
        $data = (new CtyCsvParser())->parse($line . "\nVE,Canada,1,NA,5,9,44.35,78.75,5.0,VE =VER20261130;");
        assert_same('0.0', json_encode($data->entities[0]['lon'], JSON_PRESERVE_ZERO_FRACTION));
        assert_same('0.0', json_encode($data->entities[0]['utc_offset'], JSON_PRESERVE_ZERO_FRACTION));
    },

    'separates exact callsigns from prefixes' => function (): void {
        assert_same(true, sample_rule('*4U1V', '4U1VIC', true)['exact']);
        assert_same(false, sample_rule('OE', 'OE', false)['exact']);
        assert_same(true, sample_rule('VK', 'VK2BYF/P', true)['exact']);
    },

    'applies zone overrides per entry' => function (): void {
        $vk4 = sample_rule('VK', 'VK4', false);
        assert_same(55, $vk4['itu_zone']);
        assert_same(30, $vk4['cq_zone'], 'CQ zone stays at the entity value');
        $ah0ab = sample_rule('K', 'AH0AB', true);
        assert_same(3, $ah0ab['cq_zone']);
        assert_same(6, $ah0ab['itu_zone']);
    },

    'applies coordinate, continent and time overrides' => function (): void {
        // The current cty.csv uses none of these, so this is the real OE line with overrides added.
        $line = 'OE,Austria,206,EU,15,28,47.33,-13.33,-1.0,OE OE9<47.25/-9.75>{AF}~-2.0~;';
        $data = (new CtyCsvParser())->parse($line . "\nVE,Canada,1,NA,5,9,44.35,78.75,5.0,VE =VER20261130;");
        $rule = $data->entities[0]['rules'][1];
        assert_same('OE9', $rule['pattern']);
        assert_same(47.25, $rule['lat']);
        assert_same(9.75, $rule['lon']);
        assert_same(true, $rule['coordinates_overridden']);
        assert_same('AF', $rule['continent']);
        assert_same(2.0, $rule['utc_offset']);
    },

    'keeps the first of duplicate entries' => function (): void {
        // *4U1V comes before OE in cty.csv and both list =4U1VIC.
        assert_same(true, sample_rule('*4U1V', '4U1VIC', true)['exact']);
        foreach (sample_entities()['OE']['rules'] as $rule) {
            assert_true($rule['pattern'] !== '4U1VIC', '4U1VIC must not be listed twice');
        }
    },

    'flags WAE-only entities instead of dropping them' => function (): void {
        assert_same(false, sample_entities()['*4U1V']['is_dxcc']);
        assert_same(206, sample_entities()['*4U1V']['adif']);
        assert_same(true, sample_entities()['OE']['is_dxcc']);
    },

    'rejects malformed cty.csv content' => function (): void {
        $version = "\nVE,Canada,1,NA,5,9,44.35,78.75,5.0,VE =VER20261130;";
        $good = 'OE,Austria,206,EU,15,28,47.33,-13.33,-1.0,OE;';
        $cases = [
            'nine fields' => 'OE,Austria,206,EU,15,28,47.33,-13.33,OE;' . $version,
            'bad continent' => str_replace(',EU,', ',XX,', $good) . $version,
            'zone out of range' => str_replace(',15,', ',41,', $good) . $version,
            'bad latitude' => str_replace('47.33', '91.00', $good) . $version,
            'missing semicolon' => rtrim($good, ';') . $version,
            'bad token' => str_replace('OE;', 'OE OE"1;', $good) . $version,
            'unknown override' => str_replace('OE;', 'OE OE1#5#;', $good) . $version,
            'non-ascii' => str_replace('Austria', 'Österreich', $good) . $version,
            'no version marker' => $good,
            'invalid version date' => $good . "\nVE,Canada,1,NA,5,9,44.35,78.75,5.0,VE =VER20261399;",
            'duplicate primary prefix' => $good . "\n" . $good . $version,
        ];
        foreach ($cases as $name => $csv) {
            try {
                (new CtyCsvParser())->parse($csv);
            } catch (ImportError) {
                continue;
            }
            throw new AssertionFailed("$name: accepted");
        }
    },

    'parses the real bundled cty.csv' => function (): void {
        $data = (new CtyCsvParser())->parse(file_get_contents(PROJECT_DIR . '/data/cty/cty.csv'));
        assert_same(346, count($data->entities));
    },

    'loads the real region rules for Austria and Canada' => function (): void {
        $rulesets = array_column((new RegionRules())->loadDirectory(PROJECT_DIR . '/data/regions'), null, 'id');
        assert_same(['at', 'ca'], array_keys($rulesets));
        assert_same(9, count($rulesets['at']['rules']));
        assert_same(9, count(array_unique(array_column($rulesets['at']['rules'], 'subdivision_code'))));
    },

    'rejects invalid region rule files' => function (): void {
        $mutations = [
            'extra key' => fn (array $r): array => $r + ['extra' => 1],
            'missing key' => function (array $r): array { unset($r['basis']); return $r; },
            'unknown basis' => fn (array $r): array => ['basis' => 'guess'] + $r,
            'bad prefix' => function (array $r): array { $r['rules'][0]['prefix'] = 'oe1'; return $r; },
            'duplicate prefix' => function (array $r): array { $r['rules'][1]['prefix'] = 'OE1'; return $r; },
            'code of another country' => function (array $r): array { $r['rules'][0]['subdivision_code'] = 'DE-BY'; return $r; },
            'plain http source' => function (array $r): array { $r['source']['url'] = 'http://example.org'; return $r; },
            'entity number as string' => fn (array $r): array => ['dxcc_entities' => ['206']] + $r,
            'empty rules' => fn (array $r): array => ['rules' => []] + $r,
        ];
        foreach ($mutations as $name => $mutate) {
            $file = write_temp('at.json', json_encode($mutate(valid_ruleset())));
            assert_throws(ImportError::class, fn () => (new RegionRules())->loadFile($file), null);
        }
        assert_throws(ImportError::class, fn () => (new RegionRules())->loadFile(write_temp('x.json', '{"id":')));
    },

    'rejects two rule sets for the same entity' => function (): void {
        $dir = temp_dir();
        $copy = valid_ruleset();
        file_put_contents("$dir/a.json", json_encode($copy));
        $copy['id'] = 'at-copy';
        file_put_contents("$dir/b.json", json_encode($copy));
        assert_throws(ImportError::class, fn () => (new RegionRules())->loadDirectory($dir), 'already has rules');
    },

    'maps every DXCC entity in cty.csv to a country row' => function (): void {
        $countries = (new CountryMap())->load(PROJECT_DIR . '/data/countries.csv');
        $data = (new CtyCsvParser())->parse(file_get_contents(PROJECT_DIR . '/data/cty/cty.csv'));
        foreach ($data->entities as $entity) {
            assert_true(array_key_exists($entity['adif'], $countries), "ADIF {$entity['adif']} ({$entity['name']}) has no row in countries.csv");
        }
        assert_same(['iso_code' => 'AT', 'country_name' => 'Austria'], $countries[206]);
        assert_same(['iso_code' => null, 'country_name' => null], $countries[522]);
    },

    'rejects invalid country map rows' => function (): void {
        $header = "adif,iso_code,country_name,note\n";
        foreach ([
            '206,AUT,Austria,',
            '206,at,Austria,',
            '206,AT,,',
            '206,,,',
            '206,,Austria,disputed',
            'x,AT,Austria,',
            "206,AT,Austria,\n206,AT,Austria,",
        ] as $row) {
            $file = write_temp('countries.csv', $header . $row . "\n");
            assert_throws(ImportError::class, fn () => (new CountryMap())->load($file));
        }
    },
];
