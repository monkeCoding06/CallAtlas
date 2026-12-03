<?php

declare(strict_types=1);

namespace CallAtlas;

/** Settings from the INI file named by CALLATLAS_CONFIG (see deploy/callatlas.ini). */
final class Config
{
    private const DEFAULTS = [
        'state_dir' => null,
        'cache_max_age' => 3600,
        'keep_datasets' => 5,
        'max_coverage_drop_percent' => 5,
        'rate_limit' => [
            'enabled' => true,
            'client_requests' => 300,
            'client_window' => 300,
            'network_requests' => 3000,
            'global_requests' => 30000,
            'global_window' => 60,
            'max_tracked_clients' => 50000,
        ],
    ];

    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function load(string $path): self
    {
        $parsed = @parse_ini_file($path, true, INI_SCANNER_TYPED);
        if ($parsed === false) {
            throw new \RuntimeException("Cannot read configuration file $path.");
        }
        return self::fromArray($parsed);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $merged = array_replace_recursive(self::DEFAULTS, $values);
        if (!is_string($merged['state_dir']) || $merged['state_dir'] === '') {
            throw new \RuntimeException('Configuration: state_dir is required.');
        }
        foreach (['cache_max_age', 'keep_datasets', 'max_coverage_drop_percent'] as $key) {
            self::requirePositiveInt($merged[$key], $key);
        }
        foreach (['client_requests', 'client_window', 'network_requests', 'global_requests', 'global_window', 'max_tracked_clients'] as $key) {
            self::requirePositiveInt($merged['rate_limit'][$key], "rate_limit.$key");
        }
        if (!is_bool($merged['rate_limit']['enabled'])) {
            throw new \RuntimeException('Configuration: rate_limit.enabled must be true or false.');
        }
        return new self($merged);
    }

    public function stateDir(): string
    {
        return rtrim($this->values['state_dir'], '/\\');
    }

    public function datasetDir(): string
    {
        return $this->stateDir() . '/db';
    }

    public function rateLimitDir(): string
    {
        return $this->stateDir() . '/ratelimit';
    }

    public function cacheMaxAge(): int
    {
        return $this->values['cache_max_age'];
    }

    public function keepDatasets(): int
    {
        return $this->values['keep_datasets'];
    }

    public function maxCoverageDropPercent(): int
    {
        return $this->values['max_coverage_drop_percent'];
    }

    /** @return array{enabled: bool, client_requests: int, client_window: int, network_requests: int, global_requests: int, global_window: int, max_tracked_clients: int} */
    public function rateLimit(): array
    {
        return $this->values['rate_limit'];
    }

    private static function requirePositiveInt(mixed $value, string $key): void
    {
        if (!is_int($value) || $value < 1) {
            throw new \RuntimeException("Configuration: $key must be a positive integer.");
        }
    }
}
