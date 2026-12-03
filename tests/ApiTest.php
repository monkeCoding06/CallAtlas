<?php

declare(strict_types=1);

use CallAtlas\Api;
use CallAtlas\RateLimiter;
use CallAtlas\Response;

const LIMITS = ['client_requests' => 10, 'client_window' => 60, 'network_requests' => 100, 'global_requests' => 100, 'global_window' => 60, 'max_tracked_clients' => 10];

/** API over the real dataset with generous limits unless a test overrides them. */
function real_api(array $overrides = [], ?Closure $clock = null): Api
{
    $limits = ['rate_limit' => ['client_requests' => 1000, 'global_requests' => 100000]];
    return new Api(test_config(real_state_dir(), array_replace_recursive($limits, $overrides)), $clock);
}

function assert_json_error(Response $response, int $status, string $code): void
{
    assert_same($status, $response->status, "status for $code");
    assert_same('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
    $body = body($response);
    assert_same(['error'], array_keys($body));
    assert_same($code, $body['error']['code']);
    assert_same('no-store', $response->headers['Cache-Control'] ?? null);
    // A Windows path would show up JSON-escaped as a double backslash.
    foreach (['.php', 'SQL', 'sqlite', 'Stack', '\\\\', '/var/', 'C:'] as $leak) {
        assert_true(!str_contains($response->body, $leak), "error body must not contain '$leak': {$response->body}");
    }
}

return [
    'lookup returns JSON with cache, CORS and security headers' => function (): void {
        $response = request(real_api(), 'GET', '/api/v1/lookup?q=oe2fox');
        assert_same(200, $response->status);
        assert_same('application/json; charset=utf-8', $response->headers['Content-Type']);
        assert_same('*', $response->headers['Access-Control-Allow-Origin']);
        assert_true(!isset($response->headers['Access-Control-Allow-Credentials']), 'never allow credentials');
        assert_same('nosniff', $response->headers['X-Content-Type-Options']);
        assert_same('public, max-age=3600', $response->headers['Cache-Control']);
        $body = body($response);
        assert_same('W/"' . $body['dataset']['version'] . '.1"', $response->headers['ETag']);
        assert_same($body['dataset']['version'], $response->headers['X-Dataset-Version']);
        assert_same('Austria · Salzburg', $body['operating']['label']);
        assert_true(str_contains($response->body, '"utc_offset":1.0'), 'floats keep their fraction');
    },

    'the same query gives byte-identical responses' => function (): void {
        $api = real_api();
        assert_same(request($api, 'GET', '/api/v1/lookup?q=OE2FOX')->body, request($api, 'GET', '/api/v1/lookup?q=%20oe2fox%20')->body);
    },

    'If-None-Match with the current ETag returns 304 without a body' => function (): void {
        $api = real_api();
        $etag = request($api, 'GET', '/api/v1/lookup?q=OE2')->headers['ETag'];
        foreach ([$etag, substr($etag, 2), "\"other\", $etag", '*'] as $header) {
            $response = request($api, 'GET', '/api/v1/lookup?q=OE2', ['HTTP_IF_NONE_MATCH' => $header]);
            assert_same(304, $response->status, $header);
            assert_same('', $response->body);
            assert_same($etag, $response->headers['ETag']);
        }
        assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE2', ['HTTP_IF_NONE_MATCH' => '"stale.1"'])->status);
    },

    'unmatched lookups return 404 with the lookup schema' => function (): void {
        $response = request(real_api(), 'GET', '/api/v1/lookup?q=Q1ABC');
        assert_same(404, $response->status);
        assert_same('unmatched', body($response)['status']);
        assert_same('public, max-age=3600', $response->headers['Cache-Control']);
    },

    'ambiguous lookups return 200 with bounded alternatives' => function (): void {
        $body = body(request(real_api(), 'GET', '/api/v1/lookup?q=K'));
        assert_same('ambiguous', $body['status']);
        assert_same(5, count($body['alternatives']));
    },

    'malformed requests are rejected before any lookup' => function (): void {
        $cases = [
            '/api/v1/lookup' => 'missing_query',
            '/api/v1/lookup?q=' => 'missing_query',
            '/api/v1/lookup?q=OE&q=DL' => 'duplicate_parameter',
            '/api/v1/lookup?q[]=OE' => 'invalid_parameter',
            '/api/v1/lookup?q%5B%5D=OE' => 'invalid_parameter',
            '/api/v1/lookup?q=OE&debug=1' => 'unknown_parameter',
            '/api/v1/lookup?q=' . str_repeat('A', 33) => 'query_too_long',
            '/api/v1/lookup?q=' . str_repeat('A', 300) => 'query_too_long',
            '/api/v1/lookup?q=OE%002' => 'control_character',
            '/api/v1/lookup?q=OE2%0AFOX' => 'control_character',
            '/api/v1/lookup?q=%C3%96E2' => 'unsupported_character',
            '/api/v1/lookup?q=%FF' => 'unsupported_character',
            "/api/v1/lookup?q=OE'--" => 'unsupported_character',
            '/api/v1/lookup?q=OE//P' => 'unsupported_syntax',
            '/api/v1/dataset?q=OE' => 'unknown_parameter',
        ];
        foreach ($cases as $uri => $code) {
            assert_json_error(request(real_api(), 'GET', $uri), 400, $code);
        }
    },

    'plus and spaces around q are trimmed' => function (): void {
        assert_same('OE2', body(request(real_api(), 'GET', '/api/v1/lookup?q=+oe2+'))['query']['normalized']);
    },

    'HEAD, OPTIONS and other methods' => function (): void {
        $api = real_api();
        $head = request($api, 'HEAD', '/api/v1/lookup?q=OE');
        assert_same(200, $head->status);
        assert_true(isset($head->headers['ETag']), 'HEAD has the same headers');

        $options = request($api, 'OPTIONS', '/api/v1/lookup?q=OE');
        assert_same(204, $options->status);
        assert_same('GET, HEAD', $options->headers['Access-Control-Allow-Methods']);

        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $response = request($api, $method, '/api/v1/lookup?q=OE');
            assert_json_error($response, 405, 'method_not_allowed');
            assert_same('GET, HEAD, OPTIONS', $response->headers['Allow']);
        }
    },

    'unknown paths, including import and admin paths, return 404' => function (): void {
        foreach (['/', '/api/v1/lookup/', '/api/v1/update', '/api/v1/import', '/admin', '/index.php', '/data/cty/cty.csv', '/../src/Api.php'] as $path) {
            assert_json_error(request(real_api(), 'GET', $path), 404, 'not_found');
        }
    },

    'dataset endpoint lists sources and separates worldwide from regional coverage' => function (): void {
        $body = body(request(real_api(), 'GET', '/api/v1/dataset'));
        assert_same(['countries', 'cty', 'regions-at', 'regions-ca'], array_column($body['sources'], 'id'));
        assert_same(340, $body['coverage']['worldwide']['dxcc_entities']);
        assert_same(['at', 'ca'], array_column($body['coverage']['regional'], 'ruleset'));
    },

    'health check reports the dataset version' => function (): void {
        $response = request(real_api(), 'GET', '/healthz');
        assert_same(200, $response->status);
        assert_same('ok', body($response)['status']);
        assert_same('no-store', $response->headers['Cache-Control']);
    },

    'without a dataset the API answers 503 and leaks no paths' => function (): void {
        $api = new Api(test_config());
        $response = request($api, 'GET', '/api/v1/lookup?q=OE');
        assert_json_error($response, 503, 'dataset_unavailable');
        assert_same('30', $response->headers['Retry-After']);
        assert_json_error(request($api, 'GET', '/healthz'), 503, 'dataset_unavailable');
    },

    'per-client limit returns 429 with Retry-After' => function (): void {
        $now = 1_700_000_010;
        $api = real_api(['rate_limit' => ['client_requests' => 3, 'client_window' => 60]], function () use (&$now): int {
            return $now;
        });
        for ($i = 0; $i < 3; $i++) {
            assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE')->status);
        }
        $limited = request($api, 'GET', '/api/v1/lookup?q=OE');
        assert_json_error($limited, 429, 'rate_limited');
        assert_same('30', $limited->headers['Retry-After'], 'seconds until the 60 s window ends');
        // Malformed requests count too, so they can't be used to probe for free.
        assert_same(429, request($api, 'GET', '/api/v1/lookup?q=%00')->status);
        assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE', [], '192.0.2.99')->status, 'other clients are unaffected');
        $now += 60;
        assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE')->status, 'a new window starts fresh');
    },

    'forwarding headers cannot change the client address' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 1]], fn (): int => 1_700_000_000);
        assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE')->status);
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_CLIENT_IP'] as $header) {
            assert_same(429, request($api, 'GET', '/api/v1/lookup?q=OE', [$header => '203.0.113.7'])->status, $header);
        }
    },

    'OPTIONS and rejected methods count toward the limit' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 2]], fn (): int => 1_700_000_000);
        assert_same(204, request($api, 'OPTIONS', '/api/v1/lookup?q=OE')->status);
        assert_same(405, request($api, 'POST', '/api/v1/lookup?q=OE')->status);
        assert_json_error(request($api, 'OPTIONS', '/api/v1/lookup?q=OE'), 429, 'rate_limited');
        assert_json_error(request($api, 'POST', '/api/v1/lookup?q=OE'), 429, 'rate_limited');
    },

    'IPv6 clients are limited per /64' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 2]], fn (): int => 1_700_000_000);
        assert_same(200, request($api, 'GET', '/healthz', [], '2001:db8:1:2::1')->status);
        assert_same(200, request($api, 'GET', '/healthz', [], '2001:db8:1:2::ffff')->status);
        assert_same(429, request($api, 'GET', '/healthz', [], '2001:db8:1:2:abcd::9')->status);
        assert_same(200, request($api, 'GET', '/healthz', [], '2001:db8:1:3::1')->status);
    },

    'a network rotating addresses is limited as a whole and cannot lock out others' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 100, 'network_requests' => 3, 'global_requests' => 5]], fn (): int => 1_700_000_000);
        for ($i = 1; $i <= 3; $i++) {
            assert_same(200, request($api, 'GET', '/healthz', [], "2001:db8:1:$i::1")->status);
        }
        assert_same(429, request($api, 'GET', '/healthz', [], '2001:db8:1:ffff::1')->status, 'another /64 in the same /48');
        assert_same(200, request($api, 'GET', '/healthz', [], '2001:db8:2::1')->status, 'another /48 still has global budget');

        assert_same(200, request($api, 'GET', '/healthz', [], '198.51.100.1')->status);
        assert_same(429, request($api, 'GET', '/healthz', [], '::ffff:198.51.100.1')->status, 'IPv4-mapped is the same client');
    },

    'a refused network stores no new rows' => function (): void {
        $limiter = RateLimiter::open(temp_dir(), ['network_requests' => 2] + LIMITS);
        for ($i = 1; $i <= 50; $i++) {
            $limiter->hit("2001:db8:1:$i::1", 1_700_000_000);
        }
        assert_same(4, $limiter->trackedRows(), 'two clients, their network and the global counter');
    },

    'global limit protects the server from many clients' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 100, 'global_requests' => 5, 'global_window' => 10]], fn (): int => 1_700_000_003);
        for ($i = 1; $i <= 5; $i++) {
            assert_same(200, request($api, 'GET', '/healthz', [], "198.51.100.$i")->status);
        }
        $limited = request($api, 'GET', '/healthz', [], '198.51.100.200');
        assert_same(429, $limited->status);
        assert_same('7', $limited->headers['Retry-After']);
    },

    'one client over its limit does not use up the global budget' => function (): void {
        $api = real_api(['rate_limit' => ['client_requests' => 2, 'global_requests' => 5]], fn (): int => 1_700_000_000);
        for ($i = 0; $i < 20; $i++) {
            request($api, 'GET', '/healthz', [], '198.51.100.1');
        }
        assert_same(200, request($api, 'GET', '/healthz', [], '198.51.100.2')->status);
    },

    'limiter storage is bounded and expires old clients' => function (): void {
        $dir = temp_dir();
        $limits = ['client_requests' => 10, 'client_window' => 60, 'network_requests' => 100000, 'global_requests' => 100000, 'global_window' => 60, 'max_tracked_clients' => 4];
        $limiter = RateLimiter::open($dir, $limits);
        $now = 1_700_000_000;
        foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $ip) {
            assert_same(null, $limiter->hit($ip, $now));
        }
        assert_same(40, $limiter->hit('192.0.2.5', $now), 'table full: new clients wait for the next window');
        assert_same(null, $limiter->hit('192.0.2.1', $now), 'known clients keep working');
        assert_same(5, $limiter->trackedRows(), 'three clients, their network and the global counter');
        assert_same(null, $limiter->hit('192.0.2.5', $now + 60));
        assert_same(3, $limiter->trackedRows(), 'previous window rows were deleted');
    },

    'limiter rows hold no raw addresses' => function (): void {
        $dir = temp_dir();
        RateLimiter::open($dir, LIMITS)
            ->hit('203.0.113.77', 1_700_000_000);
        $raw = file_get_contents("$dir/limiter.sqlite") . (file_exists("$dir/limiter.sqlite-journal") ? file_get_contents("$dir/limiter.sqlite-journal") : '');
        assert_true(!str_contains($raw, '203.0.113.77'), 'address must not be stored');
    },

    'an empty or corrupt counter file is replaced instead of disabling the limiter' => function (): void {
        foreach (['empty' => '', 'garbage' => str_repeat('not a database ', 100)] as $case => $content) {
            $dir = temp_dir();
            file_put_contents("$dir/limiter.sqlite", $content);
            $limiter = RateLimiter::open($dir, ['client_requests' => 1] + LIMITS);
            assert_same(null, $limiter->hit('192.0.2.1', 1_700_000_000), $case);
            assert_same(40, $limiter->hit('192.0.2.1', 1_700_000_000), "$case: limits apply again");
        }
    },

    'a malformed key file is replaced instead of disabling the limiter' => function (): void {
        $dir = temp_dir();
        file_put_contents("$dir/secret", 'truncated');
        assert_same(null, RateLimiter::open($dir, LIMITS)->hit('192.0.2.1', 1_700_000_000));
        assert_same(64, strlen((string) file_get_contents("$dir/secret")));
    },

    'a broken limiter fails open instead of blocking lookups' => function (): void {
        $state = real_state_dir();
        remove_tree("$state/ratelimit");
        file_put_contents("$state/ratelimit", 'not a directory');
        $api = new Api(test_config($state));
        $previous = ini_set('error_log', temp_dir() . '/php-error.log');
        try {
            assert_same(200, request($api, 'GET', '/api/v1/lookup?q=OE')->status);
        } finally {
            ini_set('error_log', (string) $previous);
        }
    },
];
