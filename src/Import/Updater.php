<?php

declare(strict_types=1);

namespace CallAtlas\Import;

use CallAtlas\Config;
use CallAtlas\Coverage;
use CallAtlas\Dataset;
use CallAtlas\DatasetStore;
use CallAtlas\Resolver;

/**
 * Builds, validates and activates datasets. A new database is built next to
 * the active one and only becomes active after every check passed; any
 * failure deletes the candidate and leaves the running API untouched.
 */
final class Updater
{
    /** The only network source the updater will contact. */
    public const CTY_URL = 'https://www.country-files.com/cty/cty.csv';

    /** cty.csv is about 110 kB; anything near this size is not the file we expect. */
    public const MAX_DOWNLOAD_BYTES = 2 * 1024 * 1024;

    private const CONNECT_TIMEOUT = 10;
    private const TOTAL_TIMEOUT = 60;

    /** Sanity floor independent of the previous dataset; the current list has 340 DXCC entities. */
    private const MIN_DXCC_ENTITIES = 300;

    private readonly DatasetStore $store;

    /** @param \Closure(string): void $log */
    public function __construct(
        private readonly Config $config,
        private readonly string $dataDir,
        private readonly \Closure $log,
    ) {
        $this->store = new DatasetStore($config->datasetDir());
    }

    /** Downloads cty.csv from the approved source, then builds and activates it. */
    public function update(bool $allowCoverageDrop = false): string
    {
        return $this->withLock(function () use ($allowCoverageDrop): string {
            ($this->log)('Downloading ' . self::CTY_URL);
            $content = $this->download(self::CTY_URL);
            $sourceDir = $this->config->stateDir() . '/sources';
            if (!is_dir($sourceDir) && !@mkdir($sourceDir, 0750, true)) {
                throw new ImportError("Cannot create $sourceDir.");
            }
            $copy = $sourceDir . '/cty-' . gmdate('Ymd\THis') . '-' . substr(hash('sha256', $content), 0, 12) . '.csv';
            if (@file_put_contents($copy, $content) !== strlen($content)) {
                throw new ImportError("Cannot store the downloaded file in $sourceDir.");
            }
            return $this->buildAndActivate($content, self::CTY_URL, $allowCoverageDrop);
        });
    }

    /** Builds from a local cty.csv, by default the copy bundled in data/cty/. */
    public function buildFromFile(?string $ctyPath, bool $allowCoverageDrop = false): string
    {
        return $this->withLock(function () use ($ctyPath, $allowCoverageDrop): string {
            $path = $ctyPath ?? $this->dataDir . '/cty/cty.csv';
            $size = @filesize($path);
            if ($size === false || $size > self::MAX_DOWNLOAD_BYTES) {
                throw new ImportError("Cannot read $path or it is larger than expected.");
            }
            $content = (string) file_get_contents($path);
            $url = $ctyPath === null ? self::CTY_URL : 'file:' . basename($path);
            return $this->buildAndActivate($content, $url, $allowCoverageDrop);
        });
    }

    public function rollback(): string
    {
        return $this->withLock(function (): string {
            $name = $this->store->rollback();
            Dataset::open($this->store->currentPath());
            return $name;
        });
    }

    private function buildAndActivate(string $content, string $url, bool $allowCoverageDrop): string
    {
        $countriesFile = $this->dataDir . '/countries.csv';
        $countries = (new CountryMap())->load($countriesFile);
        $rulesets = (new RegionRules())->loadDirectory($this->dataDir . '/regions');

        $data = (new CtyCsvParser())->parse($content);
        $candidate = $this->store->newFilePath($data->version);
        $temporary = $candidate . '.building';
        try {
            $version = (new DatabaseBuilder())->build(
                $temporary,
                ['content' => $content, 'url' => $url, 'retrieved' => gmdate('Y-m-d')],
                $countries,
                (string) hash_file('sha256', $countriesFile),
                $rulesets,
            );
            if ($version === $this->activeVersion()) {
                @unlink($temporary);
                ($this->log)("Dataset $version is already active, nothing to do");
                return $version;
            }
            ($this->log)("Built dataset $version, validating");
            $this->validate($temporary, $allowCoverageDrop);
            if (!rename($temporary, $candidate)) {
                throw new ImportError('Cannot move the new dataset into place.');
            }
        } catch (\Throwable $e) {
            @unlink($temporary);
            throw $e;
        }

        $this->store->activate($candidate);
        ($this->log)('Activated ' . basename($candidate));
        foreach ($this->store->prune($this->config->keepDatasets()) as $deleted) {
            ($this->log)("Removed old dataset $deleted");
        }
        return $version;
    }

    private function validate(string $path, bool $allowCoverageDrop): void
    {
        $dataset = Dataset::open($path);
        $db = $dataset->pdo();
        if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new ImportError('The new database failed the SQLite integrity check.');
        }
        if ($db->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new ImportError('The new database has dangling references.');
        }

        $coverage = Coverage::of($dataset);
        if ($coverage['worldwide']['dxcc_entities'] < self::MIN_DXCC_ENTITIES) {
            throw new ImportError("Only {$coverage['worldwide']['dxcc_entities']} DXCC entities; expected at least " . self::MIN_DXCC_ENTITIES . '.');
        }

        $failures = KnownExamples::check($this->dataDir . '/golden.json', new Resolver($dataset));
        if ($failures !== []) {
            throw new ImportError("Known lookups failed:\n  " . implode("\n  ", $failures));
        }

        $previous = $this->activeCoverage();
        if ($previous === null) {
            return;
        }
        $drops = $this->coverageDrops($previous, $coverage);
        if ($drops === []) {
            return;
        }
        if (!$allowCoverageDrop) {
            throw new ImportError("Coverage dropped compared to the active dataset:\n  " . implode("\n  ", $drops) . "\nCheck the source, then rerun with --allow-coverage-drop if the drop is expected.");
        }
        ($this->log)("Accepting coverage drop:\n  " . implode("\n  ", $drops));
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return list<string>
     */
    private function coverageDrops(array $old, array $new): array
    {
        $limit = $this->config->maxCoverageDropPercent();
        // Exact-callsign exceptions come and go with DXpeditions, so they get more slack.
        $checks = [
            'DXCC entities' => [$old['worldwide']['dxcc_entities'], $new['worldwide']['dxcc_entities'], $limit],
            'prefixes' => [$old['worldwide']['prefixes'], $new['worldwide']['prefixes'], $limit],
            'exact callsigns' => [$old['worldwide']['exact_callsigns'], $new['worldwide']['exact_callsigns'], $limit * 4],
            'entities with a country' => [$old['worldwide']['dxcc_entities_with_country'], $new['worldwide']['dxcc_entities_with_country'], $limit],
            'entities with regions' => [$old['dxcc_entities_with_regions'], $new['dxcc_entities_with_regions'], 0],
        ];
        $drops = [];
        foreach ($checks as $what => [$before, $after, $percent]) {
            if ($after < $before && ($before - $after) * 100 > $before * $percent) {
                $drops[] = "$what: $before → $after (more than $percent% fewer)";
            }
        }
        return $drops;
    }

    private function activeVersion(): ?string
    {
        try {
            return Dataset::open($this->store->currentPath())->version;
        } catch (\CallAtlas\DatasetUnavailable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function activeCoverage(): ?array
    {
        try {
            return Coverage::of(Dataset::open($this->store->currentPath()));
        } catch (\CallAtlas\DatasetUnavailable) {
            return null;
        }
    }

    private function download(string $url): string
    {
        $handle = curl_init($url);
        $body = '';
        $tooLarge = false;
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT,
            CURLOPT_MAXFILESIZE_LARGE => self::MAX_DOWNLOAD_BYTES,
            CURLOPT_USERAGENT => 'callatlas-updater/1',
            CURLOPT_HTTPHEADER => ['Accept: text/csv, text/plain;q=0.9, */*;q=0.1'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_DOWNLOAD_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        if ($tooLarge) {
            throw new ImportError('Download aborted: larger than ' . self::MAX_DOWNLOAD_BYTES . ' bytes.');
        }
        if ($ok === false) {
            throw new ImportError("Download failed: $error");
        }
        if ($status !== 200) {
            throw new ImportError("Download failed: HTTP $status.");
        }
        return $body;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function withLock(\Closure $work): mixed
    {
        $directory = $this->config->datasetDir();
        if (!is_dir($directory) && !@mkdir($directory, 0755, true)) {
            throw new ImportError("Cannot create $directory.");
        }
        $lock = fopen($directory . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ImportError('Another update is running.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
