<?php

declare(strict_types=1);

use CallAtlas\Api;
use CallAtlas\Config;
use CallAtlas\Dataset;
use CallAtlas\DatasetStore;
use CallAtlas\Import\Updater;
use CallAtlas\Query;
use CallAtlas\Resolver;
use CallAtlas\Response;

const PROJECT_DIR = __DIR__ . '/..';
const FIXTURES = __DIR__ . '/fixtures';

final class AssertionFailed extends RuntimeException
{
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($message === '' ? '' : "$message: ") . 'expected ' . export($expected) . ', got ' . export($actual));
    }
}

function assert_true(bool $condition, string $message): void
{
    if (!$condition) {
        throw new AssertionFailed($message);
    }
}

/**
 * @template T of Throwable
 * @param class-string<T> $class
 * @return T
 */
function assert_throws(string $class, callable $code, ?string $messageContains = null): Throwable
{
    try {
        $code();
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            throw new AssertionFailed("expected $class, got " . $e::class . ': ' . $e->getMessage());
        }
        if ($messageContains !== null && !str_contains($e->getMessage(), $messageContains)) {
            throw new AssertionFailed("expected message containing '$messageContains', got '" . $e->getMessage() . "'");
        }
        return $e;
    }
    throw new AssertionFailed("expected $class, nothing was thrown");
}

function export(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: var_export($value, true);
}

function temp_dir(): string
{
    global $tempDirs;
    $dir = sys_get_temp_dir() . '/callatlas-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $tempDirs[] = $dir;
    return $dir;
}

function cleanup_temp_dirs(): void
{
    global $tempDirs;
    foreach ($tempDirs ?? [] as $dir) {
        remove_tree($dir);
    }
}

function remove_tree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                remove_tree("$path/$entry");
            }
        }
        @rmdir($path);
    } elseif (file_exists($path)) {
        @unlink($path);
    }
}

/** @param array<string, mixed> $overrides */
function test_config(?string $stateDir = null, array $overrides = []): Config
{
    $stateDir ??= temp_dir();
    @mkdir($stateDir . '/db', 0700, true);
    @mkdir($stateDir . '/ratelimit', 0700, true);
    return Config::fromArray(array_replace_recursive(['state_dir' => $stateDir], $overrides));
}

function quiet_log(): Closure
{
    return static function (string $message): void {
    };
}

/** State directory with the real bundled dataset built once per test run; copied per caller. */
function real_state_dir(): string
{
    static $template = null;
    if ($template === null) {
        $template = temp_dir();
        (new Updater(test_config($template), PROJECT_DIR . '/data', quiet_log()))->buildFromFile(null);
    }
    $copy = temp_dir();
    foreach (['db', 'ratelimit'] as $sub) {
        mkdir("$copy/$sub", 0700, true);
    }
    foreach (glob("$template/db/*") as $file) {
        copy($file, "$copy/db/" . basename($file));
    }
    foreach (['CURRENT', 'HISTORY'] as $pointer) {
        copy("$template/db/$pointer", "$copy/db/$pointer");
    }
    return $copy;
}

function real_dataset(): Dataset
{
    static $dataset = null;
    return $dataset ??= Dataset::open((new DatasetStore(real_state_dir() . '/db'))->currentPath());
}

/** @return array<string, mixed> */
function lookup(string $q): array
{
    return (new Resolver(real_dataset()))->resolve(Query::parse($q));
}

/** @param array<string, string> $headers extra $_SERVER entries such as HTTP_IF_NONE_MATCH */
function request(Api $api, string $method, string $uri, array $headers = [], string $remoteAddress = '192.0.2.10'): Response
{
    $queryString = (string) parse_url('http://localhost' . $uri, PHP_URL_QUERY);
    return $api->handle([
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'QUERY_STRING' => $queryString,
        'REMOTE_ADDR' => $remoteAddress,
    ] + $headers);
}

/** @return array<string, mixed> */
function body(Response $response): array
{
    return json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
}

/** Path into a nested array, e.g. "operating.region.name". */
function at(array $data, string $path): mixed
{
    return \CallAtlas\Import\KnownExamples::valueAt($data, $path);
}
