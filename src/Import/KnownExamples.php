<?php

declare(strict_types=1);

namespace CallAtlas\Import;

use CallAtlas\Query;
use CallAtlas\Resolver;

/** Runs the lookups in data/golden.json against a dataset. */
final class KnownExamples
{
    /** @return list<string> one message per failed expectation; empty when all pass */
    public static function check(string $goldenFile, Resolver $resolver): array
    {
        $json = @file_get_contents($goldenFile);
        if ($json === false) {
            throw new ImportError("Cannot read $goldenFile.");
        }
        $golden = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $failures = [];
        foreach ($golden['examples'] as $example) {
            $result = $resolver->resolve(Query::parse($example['q']));
            foreach ($example['expect'] as $path => $expected) {
                $actual = self::valueAt($result, $path);
                if ($actual !== $expected) {
                    $failures[] = sprintf('%s: %s is %s, expected %s', $example['q'], $path, json_encode($actual, JSON_UNESCAPED_UNICODE), json_encode($expected, JSON_UNESCAPED_UNICODE));
                }
            }
        }
        return $failures;
    }

    /** Looks up "a.b.c" in nested arrays; a missing key yields the string "<missing>". */
    public static function valueAt(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return '<missing>';
            }
            $data = $data[$key];
        }
        return $data;
    }
}
