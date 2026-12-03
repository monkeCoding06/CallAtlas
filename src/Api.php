<?php

declare(strict_types=1);

namespace CallAtlas;

/**
 * The HTTP API. handle() takes the $_SERVER array and returns a Response, so
 * tests can drive it without a web server.
 */
final class Api
{
    /** Bumped when the response format changes, so cached responses are revalidated. */
    private const RESPONSE_REVISION = '1';

    private const MAX_QUERY_STRING = 256;

    private const ROUTES = [
        '/api/v1/lookup' => 'lookup',
        '/api/v1/dataset' => 'dataset',
        '/healthz' => 'health',
    ];

    private const COMMON_HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        'Referrer-Policy' => 'no-referrer',
        // Public, read-only data: any origin may read it, but never with cookies or credentials.
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Expose-Headers' => 'ETag, Retry-After, X-Dataset-Version',
    ];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    public function __construct(private readonly Config $config, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @param array<string, mixed> $server */
    public function handle(array $server): Response
    {
        try {
            return $this->route($server);
        } catch (InvalidQuery $e) {
            return $this->error(400, $e->errorCode, $e->getMessage());
        } catch (DatasetUnavailable $e) {
            error_log('callatlas: dataset unavailable: ' . $e->getMessage());
            return $this->error(503, 'dataset_unavailable', 'The lookup data is temporarily unavailable.', ['Retry-After' => '30']);
        } catch (\Throwable $e) {
            error_log('callatlas: ' . $e::class . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            return $this->error(500, 'internal_error', 'Something went wrong on our side.');
        }
    }

    /** @param array<string, mixed> $server */
    private function route(array $server): Response
    {
        $method = (string) ($server['REQUEST_METHOD'] ?? 'GET');
        $path = strtok((string) ($server['REQUEST_URI'] ?? '/'), '?');
        $endpoint = self::ROUTES[$path] ?? null;
        if ($endpoint === null) {
            return $this->error(404, 'not_found', 'Unknown endpoint. See /api/v1/lookup?q=OE2FOX.');
        }

        // Before the method checks: Caddy forwards every method on these paths, and an
        // unlimited OPTIONS or POST flood would still tie up all FPM workers.
        $retryAfter = $this->checkRateLimit((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($retryAfter !== null) {
            return $this->error(429, 'rate_limited', 'Too many requests. Retry after the time given in Retry-After.', ['Retry-After' => (string) max(1, $retryAfter)]);
        }

        if ($method === 'OPTIONS') {
            return new Response(204, [
                'Allow' => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, HEAD',
                'Access-Control-Allow-Headers' => 'If-None-Match',
                'Access-Control-Max-Age' => '86400',
            ], '');
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return $this->error(405, 'method_not_allowed', 'Only GET and HEAD are supported.', ['Allow' => 'GET, HEAD, OPTIONS']);
        }

        $parameters = $this->parseQueryString((string) ($server['QUERY_STRING'] ?? ''), $endpoint === 'lookup' ? ['q'] : []);
        return match ($endpoint) {
            'lookup' => $this->lookup($parameters, $server),
            'dataset' => $this->dataset($server),
            'health' => $this->health(),
        };
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, mixed> $server
     */
    private function lookup(array $parameters, array $server): Response
    {
        if (!isset($parameters['q'])) {
            throw new InvalidQuery('missing_query', 'Pass a callsign or prefix in the q parameter.');
        }
        // Validate before touching the database.
        $query = Query::parse($parameters['q']);
        $dataset = $this->openDataset();
        $etag = $this->etag($dataset);
        if ($this->notModified($server, $etag)) {
            return $this->notModifiedResponse($etag, $dataset);
        }
        $result = (new Resolver($dataset))->resolve($query);
        $status = $result['status'] === 'unmatched' ? 404 : 200;
        return $this->json($status, $result, $this->cacheHeaders($etag, $dataset));
    }

    /** @param array<string, mixed> $server */
    private function dataset(array $server): Response
    {
        $dataset = $this->openDataset();
        $etag = $this->etag($dataset);
        if ($this->notModified($server, $etag)) {
            return $this->notModifiedResponse($etag, $dataset);
        }
        $meta = $dataset->meta();
        $body = [
            'dataset' => [
                'version' => $dataset->version,
                'cty_version' => $meta['cty_version'] ?? null,
                'built_at' => $meta['built_at'] ?? null,
            ],
            'sources' => $dataset->sources(array_column($dataset->pdo()->query('SELECT id FROM source')->fetchAll(), 'id')),
            'coverage' => Coverage::of($dataset),
        ];
        return $this->json(200, $body, $this->cacheHeaders($etag, $dataset));
    }

    private function health(): Response
    {
        $dataset = $this->openDataset();
        return $this->json(200, ['status' => 'ok', 'dataset_version' => $dataset->version], ['Cache-Control' => 'no-store']);
    }

    private function openDataset(): Dataset
    {
        return Dataset::open((new DatasetStore($this->config->datasetDir()))->currentPath());
    }

    /**
     * REMOTE_ADDR is the only address used. Behind Caddy it is the TCP peer
     * Caddy saw; X-Forwarded-For and similar headers are client-controlled and ignored.
     */
    private function checkRateLimit(string $clientAddress): ?int
    {
        $limits = $this->config->rateLimit();
        if (!$limits['enabled']) {
            return null;
        }
        try {
            return RateLimiter::open($this->config->rateLimitDir(), $limits)->hit($clientAddress, ($this->clock)());
        } catch (\Throwable $e) {
            // A broken limiter must not take lookups down with it; the FPM worker cap still bounds load.
            error_log('callatlas: rate limiter failed, request allowed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Parses the raw query string instead of $_GET, because PHP silently keeps
     * only the last of repeated parameters and turns q[]=... into arrays.
     *
     * @param list<string> $allowed
     * @return array<string, string>
     */
    private function parseQueryString(string $queryString, array $allowed): array
    {
        if (strlen($queryString) > self::MAX_QUERY_STRING) {
            throw new InvalidQuery('query_too_long', 'The query string is too long.');
        }
        $parameters = [];
        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (str_contains($name, '[')) {
                throw new InvalidQuery('invalid_parameter', 'Array parameters are not supported.');
            }
            if (!in_array($name, $allowed, true)) {
                throw new InvalidQuery('unknown_parameter', 'Unknown query parameter.');
            }
            if (isset($parameters[$name])) {
                throw new InvalidQuery('duplicate_parameter', "The $name parameter may only be given once.");
            }
            $parameters[$name] = urldecode($value);
        }
        return $parameters;
    }

    /** Weak, because Caddy compresses responses and the same tag then covers several byte representations. */
    private function etag(Dataset $dataset): string
    {
        return 'W/"' . $dataset->version . '.' . self::RESPONSE_REVISION . '"';
    }

    /** @param array<string, mixed> $server */
    private function notModified(array $server, string $etag): bool
    {
        $header = (string) ($server['HTTP_IF_NONE_MATCH'] ?? '');
        if ($header === '') {
            return false;
        }
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            // If-None-Match uses weak comparison, so the strong form of the tag matches as well.
            if ($candidate === '*' || $candidate === $etag || 'W/' . $candidate === $etag) {
                return true;
            }
        }
        return false;
    }

    private function notModifiedResponse(string $etag, Dataset $dataset): Response
    {
        $headers = self::COMMON_HEADERS + $this->cacheHeaders($etag, $dataset);
        unset($headers['Content-Type']);
        return new Response(304, $headers, '');
    }

    /** @return array<string, string> */
    private function cacheHeaders(string $etag, Dataset $dataset): array
    {
        return [
            'Cache-Control' => 'public, max-age=' . $this->config->cacheMaxAge(),
            'ETag' => $etag,
            'X-Dataset-Version' => $dataset->version,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function json(int $status, array $body, array $headers = []): Response
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        return new Response($status, $headers + self::COMMON_HEADERS, $json . "\n");
    }

    /** @param array<string, string> $headers */
    private function error(int $status, string $code, string $message, array $headers = []): Response
    {
        return $this->json($status, ['error' => ['code' => $code, 'message' => $message]], $headers + ['Cache-Control' => 'no-store']);
    }
}
