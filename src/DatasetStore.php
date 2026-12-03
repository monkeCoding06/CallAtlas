<?php

declare(strict_types=1);

namespace CallAtlas;

/**
 * The directory holding built databases. CURRENT names the active file and
 * HISTORY lists activations in order, which is what rollback walks back through.
 * Both are replaced with rename(), so readers never see a half-written pointer.
 */
final class DatasetStore
{
    private const FILE_PATTERN = '/^callatlas-[0-9A-Za-z.-]{1,80}\.sqlite$/';

    public function __construct(public readonly string $directory)
    {
    }

    /** Absolute path of the active database. */
    public function currentPath(): string
    {
        $name = @file_get_contents($this->directory . '/CURRENT');
        if ($name === false) {
            throw new DatasetUnavailable('No active dataset. Run "cli/callatlas build" first.');
        }
        $name = trim($name);
        if (preg_match(self::FILE_PATTERN, $name) !== 1 || !is_file($this->directory . '/' . $name)) {
            throw new DatasetUnavailable('The active dataset pointer is invalid.');
        }
        return $this->directory . '/' . $name;
    }

    public function currentName(): ?string
    {
        try {
            return basename($this->currentPath());
        } catch (DatasetUnavailable) {
            return null;
        }
    }

    /** Path for a new database file; the caller builds it there and then activates it. */
    public function newFilePath(string $datasetVersion): string
    {
        $name = 'callatlas-' . $datasetVersion . '-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        if (preg_match(self::FILE_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('Dataset version contains unsupported characters.');
        }
        return $this->directory . '/' . $name;
    }

    public function activate(string $path): void
    {
        $name = basename($path);
        if (preg_match(self::FILE_PATTERN, $name) !== 1 || !is_file($this->directory . '/' . $name)) {
            throw new \InvalidArgumentException("$name is not a dataset in {$this->directory}.");
        }
        $history = $this->history();
        $history[] = $name;
        $this->writeAtomically('HISTORY', implode("\n", $history) . "\n");
        $this->writeAtomically('CURRENT', $name . "\n");
    }

    /**
     * Switches back to the dataset that was active before the current one.
     *
     * @return string name of the dataset that is now active
     */
    public function rollback(): string
    {
        $history = $this->history();
        $current = $this->currentName();
        if ($current !== null && end($history) === $current) {
            array_pop($history);
        }
        while ($history !== []) {
            $previous = end($history);
            if (preg_match(self::FILE_PATTERN, $previous) === 1 && is_file($this->directory . '/' . $previous)) {
                $this->writeAtomically('HISTORY', implode("\n", $history) . "\n");
                $this->writeAtomically('CURRENT', $previous . "\n");
                return $previous;
            }
            array_pop($history);
        }
        throw new DatasetUnavailable('There is no earlier dataset to roll back to.');
    }

    /** @return list<string> activated dataset file names, oldest first */
    public function history(): array
    {
        $content = @file_get_contents($this->directory . '/HISTORY');
        if ($content === false) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode("\n", $content)), static fn (string $line): bool => $line !== ''));
    }

    /** @return list<string> database files on disk, sorted by name */
    public function files(): array
    {
        $names = array_map('basename', glob($this->directory . '/callatlas-*.sqlite') ?: []);
        $names = array_values(array_filter($names, static fn (string $name): bool => preg_match(self::FILE_PATTERN, $name) === 1));
        sort($names);
        return $names;
    }

    /**
     * Deletes databases that are neither active nor among the $keep most
     * recently activated ones, so rollback always has somewhere to go.
     *
     * @return list<string> deleted file names
     */
    public function prune(int $keep): array
    {
        $history = $this->history();
        $kept = array_slice(array_values(array_unique(array_reverse($history))), 0, $keep);
        $current = $this->currentName();
        if ($current !== null) {
            $kept[] = $current;
        }
        $deleted = [];
        foreach ($this->files() as $name) {
            if (!in_array($name, $kept, true) && @unlink($this->directory . '/' . $name)) {
                $deleted[] = $name;
            }
        }
        if ($deleted !== []) {
            $remaining = array_values(array_diff($history, $deleted));
            $this->writeAtomically('HISTORY', $remaining === [] ? '' : implode("\n", $remaining) . "\n");
        }
        return $deleted;
    }

    private function writeAtomically(string $file, string $content): void
    {
        $temporary = $this->directory . '/.' . $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $this->directory . '/' . $file)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot write {$this->directory}/$file.");
        }
    }
}
