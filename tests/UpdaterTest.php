<?php

declare(strict_types=1);

use CallAtlas\Api;
use CallAtlas\DatasetStore;
use CallAtlas\DatasetUnavailable;
use CallAtlas\Import\ImportError;
use CallAtlas\Import\Updater;

/** A copy of data/ that a test may modify. */
function data_copy(): string
{
    $dir = temp_dir() . '/data';
    mkdir("$dir/cty", 0700, true);
    mkdir("$dir/regions", 0700, true);
    foreach (['countries.csv', 'golden.json', 'cty/cty.csv', 'regions/at.json', 'regions/ca.json'] as $file) {
        copy(PROJECT_DIR . "/data/$file", "$dir/$file");
    }
    return $dir;
}

/** @return array{Updater, DatasetStore, string} updater with one real dataset already active */
function active_updater(?string $dataDir = null): array
{
    $state = real_state_dir();
    $updater = new Updater(test_config($state), $dataDir ?? PROJECT_DIR . '/data', quiet_log());
    return [$updater, new DatasetStore("$state/db"), $state];
}

/** The real cty.csv without some lines that no known example depends on. */
function cty_without_entities(int $count): string
{
    $keep = ['OE', 'DL', 'K', 'KH6', 'VK9X', 'VE', 'CY0'];
    $lines = file(PROJECT_DIR . '/data/cty/cty.csv', FILE_IGNORE_NEW_LINES);
    $removed = 0;
    foreach ($lines as $i => $line) {
        $prefix = explode(',', $line)[0];
        if ($removed < $count && !str_starts_with($prefix, '*') && !in_array($prefix, $keep, true)) {
            unset($lines[$i]);
            $removed++;
        }
    }
    return implode("\n", $lines) . "\n";
}

/** Runs $failingUpdate and checks that the active dataset and lookups are untouched. */
function assert_update_fails_safely(callable $failingUpdate, DatasetStore $store, string $state, ?string $message = null): void
{
    $before = $store->currentName();
    assert_throws(ImportError::class, $failingUpdate, $message);
    assert_same($before, $store->currentName(), 'active dataset unchanged');
    assert_same([], glob("$state/db/*.building"), 'no half-built files left behind');
    $response = request(new Api(test_config($state)), 'GET', '/api/v1/lookup?q=OE2FOX');
    assert_same(200, $response->status, 'lookups keep working');
}

return [
    'a corrupt download is rejected and lookups keep working' => function (): void {
        [$updater, $store, $state] = active_updater();
        $file = temp_dir() . '/cty.csv';
        file_put_contents($file, "<html>Service unavailable</html>\n");
        assert_update_fails_safely(fn () => $updater->buildFromFile($file), $store, $state, 'expected 10 fields');
    },

    'an empty or oversized file is rejected' => function (): void {
        [$updater, $store, $state] = active_updater();
        $empty = temp_dir() . '/empty.csv';
        touch($empty);
        assert_update_fails_safely(fn () => $updater->buildFromFile($empty), $store, $state);
        $large = temp_dir() . '/large.csv';
        file_put_contents($large, str_repeat('A', Updater::MAX_DOWNLOAD_BYTES + 1));
        assert_update_fails_safely(fn () => $updater->buildFromFile($large), $store, $state, 'larger than expected');
    },

    'a dataset failing the known lookups is not activated' => function (): void {
        $data = data_copy();
        unlink("$data/regions/at.json");
        [$updater, $store, $state] = active_updater($data);
        assert_update_fails_safely(fn () => $updater->buildFromFile(null), $store, $state, 'Known lookups failed');
    },

    'a large drop in coverage is rejected unless explicitly allowed' => function (): void {
        [$updater, $store, $state] = active_updater();
        $file = temp_dir() . '/cty.csv';
        file_put_contents($file, cty_without_entities(30));
        assert_update_fails_safely(fn () => $updater->buildFromFile($file), $store, $state, 'DXCC entities: 340 → 310');

        $before = $store->currentName();
        $updater->buildFromFile($file, allowCoverageDrop: true);
        assert_true($store->currentName() !== $before, 'allowed drop activates the new dataset');
    },

    'a small drop within the threshold is accepted' => function (): void {
        [$updater, $store] = active_updater();
        $file = temp_dir() . '/cty.csv';
        file_put_contents($file, cty_without_entities(5));
        $before = $store->currentName();
        $updater->buildFromFile($file);
        assert_true($store->currentName() !== $before, 'new dataset is active');
    },

    'rollback returns to the previous dataset' => function (): void {
        [$updater, $store, $state] = active_updater();
        $first = $store->currentName();
        $file = temp_dir() . '/cty.csv';
        file_put_contents($file, cty_without_entities(3));
        $updater->buildFromFile($file);
        $second = $store->currentName();
        assert_true($first !== $second, 'second build is active');

        assert_same($first, $updater->rollback());
        assert_same($first, $store->currentName());
        assert_same(200, request(new Api(test_config($state)), 'GET', '/api/v1/lookup?q=OE2')->status);
        assert_throws(DatasetUnavailable::class, fn () => $updater->rollback(), 'no earlier dataset');
        assert_same($first, $store->currentName(), 'a failed rollback changes nothing');
    },

    'old datasets are pruned but rollback targets are kept' => function (): void {
        $state = real_state_dir();
        $updater = new Updater(test_config($state, ['keep_datasets' => 2]), PROJECT_DIR . '/data', quiet_log());
        $store = new DatasetStore("$state/db");
        for ($i = 1; $i <= 3; $i++) {
            $file = temp_dir() . '/cty.csv';
            file_put_contents($file, cty_without_entities($i));
            $updater->buildFromFile($file);
        }
        assert_same(2, count($store->files()));
        assert_true(in_array($store->currentName(), $store->files(), true), 'current dataset kept');
        $updater->rollback();
        assert_true(is_file($store->currentPath()), 'rollback target still exists');
    },

    'only one update runs at a time' => function (): void {
        [$updater, $store, $state] = active_updater();
        $lock = fopen("$state/db/.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            assert_update_fails_safely(fn () => $updater->buildFromFile(null), $store, $state, 'Another update is running');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    },

    'a tampered pointer file is not followed' => function (): void {
        $state = real_state_dir();
        $store = new DatasetStore("$state/db");
        foreach (['../../etc/passwd', 'callatlas-x.sqlite', "callatlas-a.sqlite\n../x", ''] as $pointer) {
            file_put_contents("$state/db/CURRENT", $pointer);
            assert_throws(DatasetUnavailable::class, fn () => $store->currentPath());
        }
        assert_same(503, request(new Api(test_config($state)), 'GET', '/api/v1/lookup?q=OE')->status);
    },

    'a corrupt active database gives 503, not 500' => function (): void {
        $state = real_state_dir();
        $store = new DatasetStore("$state/db");
        file_put_contents($store->currentPath(), 'garbage');
        assert_same(503, request(new Api(test_config($state)), 'GET', '/api/v1/lookup?q=OE')->status);
    },

    'unchanged inputs give the same version and no new dataset' => function (): void {
        [$updater, $store] = active_updater();
        $before = $store->files();
        $version = $updater->buildFromFile(null);
        assert_same(real_dataset()->version, $version);
        assert_same($before, $store->files());
    },
];
