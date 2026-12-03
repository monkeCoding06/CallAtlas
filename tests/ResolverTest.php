<?php

declare(strict_types=1);

use CallAtlas\Import\KnownExamples;
use CallAtlas\Resolver;

/** @param array<string, mixed> $expectations path => value */
function expect_lookup(string $q, array $expectations): void
{
    $result = lookup($q);
    foreach ($expectations as $path => $expected) {
        assert_same($expected, at($result, $path), "$q $path");
    }
}

return [
    'required examples from the specification' => function (): void {
        expect_lookup('OE', ['status' => 'matched', 'operating.label' => 'Austria', 'operating.country.iso_code' => 'AT', 'operating.region' => null]);
        expect_lookup('oe2', ['status' => 'matched', 'operating.label' => 'Austria · Salzburg', 'operating.region.subdivision_code' => 'AT-5']);
        expect_lookup('OE2FOX', [
            'status' => 'matched',
            'callsign_assignment' => 'unverified',
            'operating.label' => 'Austria · Salzburg',
            'home' => null,
        ]);
        expect_lookup('DL/OE2FOX/P', [
            'status' => 'matched',
            'operating.country.name' => 'Germany',
            'operating.region' => null,
            'home.country.name' => 'Austria',
            'home.region.name' => 'Salzburg',
            'query.modifiers' => ['portable'],
        ]);
    },

    'all nine Austrian Bundesländer, as prefix and as callsign' => function (): void {
        $states = [
            1 => ['Wien', 'AT-9'], 2 => ['Salzburg', 'AT-5'], 3 => ['Niederösterreich', 'AT-3'],
            4 => ['Burgenland', 'AT-1'], 5 => ['Oberösterreich', 'AT-4'], 6 => ['Steiermark', 'AT-6'],
            7 => ['Tirol', 'AT-7'], 8 => ['Kärnten', 'AT-2'], 9 => ['Vorarlberg', 'AT-8'],
        ];
        foreach ($states as $digit => [$name, $code]) {
            foreach (["OE$digit", "oe{$digit}abc", "OE{$digit}XAA"] as $q) {
                expect_lookup($q, [
                    'status' => 'matched',
                    'operating.dxcc.adif' => 206,
                    'operating.region.name' => $name,
                    'operating.region.subdivision_code' => $code,
                    'operating.region.type' => 'federal_state',
                    'operating.region.basis' => 'fixed_station_location',
                    'operating.label' => "Austria · $name",
                ]);
            }
        }
    },

    'Austrian calls without a Bundesland digit get no region' => function (): void {
        expect_lookup('OE0ABC', ['operating.dxcc.adif' => 206, 'operating.region' => null]);
        // A rule prefix must end at the call area digit: OE20 is not OE2.
        expect_lookup('OE20ABC', ['operating.dxcc.adif' => 206, 'operating.region' => null]);
    },

    'representative international prefixes' => function (): void {
        $cases = [
            'W1AW' => [291, 'US', 'NA'], 'DL1ABC' => [230, 'DE', 'EU'], 'G4ABC' => [223, 'GB', 'EU'],
            'JA1ABC' => [339, 'JP', 'AS'], 'VK2ABC' => [150, 'AU', 'OC'], 'ZS6ABC' => [462, 'ZA', 'AF'],
            'PY2ABC' => [108, 'BR', 'SA'], 'LU1ABC' => [100, 'AR', 'SA'], '9A1A' => [497, 'HR', 'EU'],
            '4X1AB' => [336, 'IL', 'AS'], 'VK9XX' => [35, 'CX', 'OC'], 'KH6ABC' => [110, 'US', 'OC'],
            'KL7ABC' => [6, 'US', 'NA'], 'VP2EAB' => [12, 'AI', 'NA'], 'BV2AB' => [386, 'TW', 'AS'],
        ];
        foreach ($cases as $q => [$adif, $iso, $continent]) {
            expect_lookup($q, [
                'status' => 'matched',
                'operating.dxcc.adif' => $adif,
                'operating.country.iso_code' => $iso,
                'operating.continent' => $continent,
                'operating.region' => null,
            ]);
        }
    },

    'Canadian provinces come from the licensee residence rules' => function (): void {
        expect_lookup('VE3ABC', ['operating.region.subdivision_code' => 'CA-ON', 'operating.region.basis' => 'licensee_residence']);
        expect_lookup('VA7XYZ', ['operating.region.subdivision_code' => 'CA-BC']);
        expect_lookup('VO2AB', ['operating.region.subdivision_code' => 'CA-NL']);
        expect_lookup('VE0ABC', ['operating.dxcc.adif' => 1, 'operating.region' => null]);
        expect_lookup('CY0AA', ['operating.dxcc.adif' => 211, 'operating.region' => null]);
    },

    'longest prefix wins and zone overrides are kept' => function (): void {
        expect_lookup('KH6ABC', ['operating.match.value' => 'KH6', 'operating.dxcc.name' => 'Hawaii']);
        expect_lookup('VP2EAB', ['operating.match.value' => 'VP2E']);
        expect_lookup('VK4ABC', ['operating.match.value' => 'VK4', 'operating.itu_zone' => 55, 'operating.cq_zone' => 30]);
        expect_lookup('VK3ABC', ['operating.itu_zone' => 59]);
    },

    'coordinates are East-positive entity centres, never a station location' => function (): void {
        expect_lookup('DL1ABC', ['operating.coordinates.lon' => 10.0, 'operating.coordinates.scope' => 'dxcc_entity', 'operating.coordinates.is_station_location' => false]);
        expect_lookup('W1AW', ['operating.coordinates.lon' => -91.87, 'operating.utc_offset' => -5.0]);
        expect_lookup('OE2FOX', ['operating.coordinates.lat' => 47.33, 'operating.coordinates.lon' => 13.33]);
    },

    'exact callsign exceptions take precedence' => function (): void {
        expect_lookup('4U1VIC', [
            'operating.match.type' => 'exact_callsign',
            'operating.dxcc.name' => 'Austria',
            'operating.wae_entity.name' => 'Vienna Intl Ctr',
            'operating.coordinates.scope' => 'wae_entity',
            'operating.region' => null,
        ]);
        expect_lookup('AH0AB', ['operating.match.type' => 'exact_callsign', 'operating.dxcc.adif' => 291, 'operating.cq_zone' => 3, 'operating.itu_zone' => 6]);
        expect_lookup('KC4/KL5SE', ['operating.match.type' => 'exact_callsign', 'operating.dxcc.name' => 'Antarctica', 'home.dxcc.name' => 'Alaska']);
        expect_lookup('EA6SX/2', ['operating.match.type' => 'exact_callsign', 'operating.dxcc.adif' => 281, 'home.dxcc.adif' => 21]);
    },

    'a shorter partial prefix does not hide more specific exceptions' => function (): void {
        $result = lookup('KH6');
        assert_same('ambiguous', $result['status']);
        assert_same(null, $result['operating']['dxcc']);
        assert_same('Hawaii', $result['alternatives'][0]['label'], 'the plain prefix match comes first');
        assert_true(count($result['alternatives']) <= Resolver::MAX_ALTERNATIVES, 'alternatives are bounded');

        $result = lookup('K');
        assert_same('ambiguous', $result['status']);
        assert_same(Resolver::MAX_ALTERNATIVES, count($result['alternatives']));
        assert_same(true, $result['alternatives_truncated']);

        // Different DXCC entities (Spain, Balearic and Canary Islands, Ceuta & Melilla), all in Spain.
        expect_lookup('EA', ['status' => 'ambiguous', 'operating.label' => 'Spain', 'operating.country.iso_code' => 'ES', 'operating.dxcc' => null]);
        // VK covers Australia but also VK9X, VK0H and others.
        expect_lookup('VK', ['status' => 'ambiguous', 'operating.country' => null]);
    },

    'partial prefixes report only shared fields' => function (): void {
        expect_lookup('W1', ['status' => 'matched', 'operating.dxcc.adif' => 291, 'operating.match.type' => 'partial_prefix']);
        expect_lookup('JA1', ['status' => 'matched', 'operating.dxcc.adif' => 339, 'operating.cq_zone' => 25, 'notes' => []]);
        // Every VA call is Canadian, but exceptions under VA have other CQ/ITU zones.
        expect_lookup('VA', ['status' => 'matched', 'operating.dxcc.adif' => 1, 'operating.cq_zone' => null, 'operating.itu_zone' => null, 'operating.region' => null]);
        assert_true(in_array('partial_prefix_fields_differ', lookup('VA')['notes'], true), 'VA notes the dropped fields');
    },

    'portable and mobile calls never reuse the home region' => function (): void {
        foreach (['OE2FOX/P', 'OE2FOX/M', 'OE2FOX/A', 'OE2FOX/B'] as $q) {
            expect_lookup($q, ['operating.label' => 'Austria', 'operating.region' => null, 'home.region.name' => 'Salzburg']);
        }
        expect_lookup('OE2FOX/QRP', ['operating.region.name' => 'Salzburg', 'home.region.name' => 'Salzburg']);
        expect_lookup('OE2FOX/3', ['operating.region.name' => 'Niederösterreich', 'home.region.name' => 'Salzburg']);
        expect_lookup('OE2FOX/3/P', ['operating.region.name' => 'Niederösterreich']);
        expect_lookup('OE2/DL1ABC', ['operating.label' => 'Austria · Salzburg', 'home.label' => 'Germany']);
        expect_lookup('OE/DL1ABC/P', ['operating.region' => null, 'home.region' => null]);
        // Canada's region is the licensee's residence; a digit suffix doesn't name an operating province.
        expect_lookup('VE3ABC/2', ['operating.region' => null, 'home.region.subdivision_code' => 'CA-ON']);
    },

    'maritime and aeronautical mobile have no DXCC entity' => function (): void {
        foreach (['OE2FOX/MM' => 'maritime_mobile', 'W1ABC/AM' => 'aeronautical_mobile', 'DL/OE2FOX/MM' => 'maritime_mobile'] as $q => $mode) {
            expect_lookup($q, [
                'status' => 'matched',
                'operating.match.type' => 'no_entity',
                'operating.match.value' => $mode,
                'operating.dxcc' => null,
                'operating.country' => null,
                'operating.coordinates' => null,
            ]);
        }
        expect_lookup('OE2FOX/MM', ['home.region.name' => 'Salzburg']);
    },

    'compound calls pick the prefix side' => function (): void {
        expect_lookup('W1ABC/KH6', ['operating.dxcc.adif' => 110, 'home.dxcc.adif' => 291]);
        expect_lookup('VP2E/W1ABC', ['operating.dxcc.adif' => 12, 'home.dxcc.adif' => 291]);
        expect_lookup('W1ABC/VP2E', ['operating.dxcc.adif' => 12, 'home.dxcc.adif' => 291]);
        expect_lookup('M/DL1ABC', ['operating.dxcc.adif' => 223, 'home.dxcc.adif' => 230]);
    },

    'ambiguous slash notation says so' => function (): void {
        $result = lookup('OE2FOX/DL1ABC');
        assert_same('ambiguous', $result['status']);
        assert_same(['ambiguous_slash_notation'], $result['notes']);
        assert_same(null, $result['operating']);
        assert_same(['OE2FOX', 'DL1ABC'], array_column($result['alternatives'], 'location_prefix'));

        // KH6ABC/4 would turn Hawaii into Midway Island; we don't guess.
        expect_lookup('KH6ABC/4', ['status' => 'ambiguous', 'notes' => ['area_digit_changes_entity'], 'operating' => null]);
    },

    'unmatched queries are reported as such' => function (): void {
        expect_lookup('Q1ABC', ['status' => 'unmatched', 'operating' => null]);
        expect_lookup('Q', ['status' => 'unmatched']);
        expect_lookup('P/OE2FOX', ['status' => 'unmatched', 'home.region.name' => 'Salzburg']);
    },

    'results cite their sources and the dataset version' => function (): void {
        $result = lookup('OE2FOX');
        assert_same(['countries', 'cty', 'regions-at'], array_column($result['sources'], 'id'));
        assert_true(str_starts_with($result['dataset']['version'], '20261130-'), 'dataset version starts with the cty release');
        assert_same(['countries', 'cty'], array_column(lookup('DL1ABC')['sources'], 'id'));
    },

    'capped candidate lists still detect a second entity' => function (): void {
        // No real prefix has this many variants today, so build a small dataset that does:
        // 70 exact OE calls with different ITU zones, and one OE call listed under Germany.
        $exact = implode(' ', array_map(static fn (int $i): string => sprintf('=OE1A%s[%d]', chr(65 + intdiv($i, 26)) . chr(65 + $i % 26), $i + 1), range(0, 69)));
        $csv = "OE,Austria,206,EU,15,28,47.33,-13.33,-1.0,OE $exact;\n"
            . "DL,Fed. Rep. of Germany,230,EU,14,28,51.00,-10.00,-1.0,DL =OE9ZZZ;\n"
            . "VE,Canada,1,NA,5,9,44.35,78.75,5.0,VE =VER20261130;\n";
        $path = temp_dir() . '/synthetic.sqlite';
        $countries = (new \CallAtlas\Import\CountryMap())->load(PROJECT_DIR . '/data/countries.csv');
        (new \CallAtlas\Import\DatabaseBuilder())->build($path, ['content' => $csv, 'url' => 'file:synthetic', 'retrieved' => '2026-12-03'], $countries, 'x', []);
        $resolver = new Resolver(\CallAtlas\Dataset::open($path));

        $oe1 = $resolver->resolve(\CallAtlas\Query::parse('OE1'));
        assert_same('matched', $oe1['status'], 'only Austria under OE1');
        assert_same(null, $oe1['operating']['itu_zone']);

        $oe = $resolver->resolve(\CallAtlas\Query::parse('OE'));
        assert_same('ambiguous', $oe['status'], 'OE9ZZZ is German even though it is past the cap');
        assert_same(true, $oe['alternatives_truncated']);
    },

    'known examples in data/golden.json pass' => function (): void {
        assert_same([], KnownExamples::check(PROJECT_DIR . '/data/golden.json', new Resolver(real_dataset())));
    },
];
