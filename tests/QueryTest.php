<?php

declare(strict_types=1);

use CallAtlas\InvalidQuery;
use CallAtlas\Query;

return [
    'normalizes case and surrounding whitespace, keeps slashes' => function (): void {
        $cases = [
            'oe2' => 'OE2',
            "  oe2fox \t" => 'OE2FOX',
            "dl/oe2fox/p\r\n" => 'DL/OE2FOX/P',
            'Vp2e/w1Abc' => 'VP2E/W1ABC',
        ];
        foreach ($cases as $input => $normalized) {
            assert_same($normalized, Query::parse($input)->normalized, json_encode($input));
        }
    },

    'classifies prefixes, callsigns and compound calls' => function (): void {
        $cases = [
            ['OE', 'prefix', ['OE'], [], null],
            ['OE2', 'prefix', ['OE2'], [], null],
            ['9A', 'prefix', ['9A'], [], null],
            ['KH6', 'prefix', ['KH6'], [], null],
            ['OE2FOX', 'callsign', ['OE2FOX'], [], null],
            ['9A1A', 'callsign', ['9A1A'], [], null],
            ['2E0ABC', 'callsign', ['2E0ABC'], [], null],
            ['OE2FOX/P', 'callsign', ['OE2FOX'], ['P'], null],
            ['OE2FOX/P/QRP', 'callsign', ['OE2FOX'], ['P', 'QRP'], null],
            ['W1ABC/4', 'callsign', ['W1ABC'], [], '4'],
            ['OE2FOX/3/P', 'callsign', ['OE2FOX'], ['P'], '3'],
            ['W1ABC/MM', 'callsign', ['W1ABC'], ['MM'], null],
            ['DL/OE2FOX/P', 'compound', ['DL', 'OE2FOX'], ['P'], null],
            ['W1ABC/KH6', 'compound', ['W1ABC', 'KH6'], [], null],
            ['OE2FOX/DL1ABC', 'compound', ['OE2FOX', 'DL1ABC'], [], null],
            ['M/DL1ABC', 'compound', ['M', 'DL1ABC'], [], null],
        ];
        foreach ($cases as [$input, $kind, $parts, $modifiers, $digit]) {
            $query = Query::parse($input);
            assert_same($kind, $query->kind, "$input kind");
            assert_same($parts, $query->parts, "$input parts");
            assert_same($modifiers, $query->modifiers, "$input modifiers");
            assert_same($digit, $query->areaDigit, "$input area digit");
        }
    },

    'rejects malformed input with a specific error code' => function (): void {
        $cases = [
            '' => 'missing_query',
            '   ' => 'missing_query',
            str_repeat('A', 33) => 'query_too_long',
            str_repeat(' ', 70) . 'OE' => 'query_too_long',
            "OE\x002" => 'control_character',
            "OE\t2" => 'control_character',
            "OE2\nFOX" => 'control_character',
            "OE\x7F" => 'control_character',
            'ÖE2' => 'unsupported_character',
            'OE 2' => 'unsupported_character',
            'OE-2' => 'unsupported_character',
            'OE2;DROP' => 'unsupported_character',
            '%4F%45' => 'unsupported_character',
            '/OE2FOX' => 'unsupported_syntax',
            'OE2FOX/' => 'unsupported_syntax',
            'OE//P' => 'unsupported_syntax',
            'DL/OE2FOX/W1ABC' => 'unsupported_syntax',
            'OE2FOX/P/P' => 'unsupported_syntax',
            'OE2FOX/1/2' => 'unsupported_syntax',
            'OE/P' => 'unsupported_syntax',
            'DL/OE' => 'unsupported_syntax',
            'DL/OE2FOX/3' => 'unsupported_syntax',
        ];
        foreach ($cases as $input => $code) {
            $e = assert_throws(InvalidQuery::class, fn () => Query::parse((string) $input));
            assert_same($code, $e->errorCode, json_encode($input));
        }
    },

    'accepts exactly the maximum length' => function (): void {
        assert_same(Query::MAX_LENGTH, strlen(Query::parse(str_repeat('A', Query::MAX_LENGTH))->normalized));
    },

    'replaces the call area digit for a digit suffix' => function (): void {
        assert_same('W4ABC', Query::withAreaDigit('W1ABC', '4'));
        assert_same('OE3FOX', Query::withAreaDigit('OE2FOX', '3'));
        assert_same('T89AB', Query::withAreaDigit('T88AB', '9'));
        assert_same('OE2FOX', Query::withAreaDigit('OE2FOX', null));
    },

    'knows which suffixes move the station' => function (): void {
        assert_true(Query::parse('OE2FOX/P')->stationMayHaveMoved(), '/P may move');
        assert_true(Query::parse('OE2FOX/M')->stationMayHaveMoved(), '/M may move');
        assert_true(!Query::parse('OE2FOX/QRP')->stationMayHaveMoved(), '/QRP does not move');
        assert_same('maritime_mobile', Query::parse('OE2FOX/MM')->noEntityMode());
        assert_same('aeronautical_mobile', Query::parse('OE2FOX/AM')->noEntityMode());
        assert_same(null, Query::parse('OE2FOX/P')->noEntityMode());
    },
];
