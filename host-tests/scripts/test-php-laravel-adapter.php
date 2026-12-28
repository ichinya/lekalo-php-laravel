<?php
/** Issue #54. Run the package suites, reproduce the adapter and check its strict profile. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{findTool, run};

require_once __DIR__ . '/lib/laravel-manifest.php';
require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

function report(array $fields): void
{
    echo json_encode(['ok' => true] + $fields, JSON_FLAGS), "\n";
}

function conformance(string $php, string $artifact): void
{
    $cli = getenv('LEKALO_BIN') ? [getenv('LEKALO_BIN')]
        : [getenv('CARGO') ?: 'cargo', 'run', '--locked', '-p', 'lekalo-cli', '--'];
    [$exit, $stdout, $stderr] = run([
        ...$cli, 'adapter', 'test', '--profile', 'strict', '--report', 'json',
        '--timeout-ms', '30000', '--', $php, $artifact,
    ], HOST, '', 600);
    $response = json_decode($stdout);
    $result = $response->report ?? null;
    // Some platforms cannot execute a copied PHP interpreter in confinement.
    if (($response->status ?? null) === 'unavailable' && ($result->verdict ?? null) === 'process') {
        report(['gate' => 'conformance', 'skipped' => true,
            'reason' => 'confined-php-runtime-unavailable-on-this-platform',
            'detail' => "the sandbox copies the interpreter plus the script; this platform's PHP build needs runtime siblings the copy cannot include"]);
        return;
    }
    requireCase($exit === 0, 'conformance-failed', "exit=$exit " . substr($stderr, 0, 400));
    requireCase(json_last_error() === JSON_ERROR_NONE, 'conformance-unparseable', substr($stdout, 0, 200));
    requireCase(($response->status ?? null) === 'valid' && ($result->verdict ?? null) === 'pass',
        'conformance-verdict', $response->status ?? null);
    requireCase(($result->badge->issued ?? null) === true, 'badge-missing', $result->badge ?? null);
    report(['gate' => 'conformance', 'profile' => 'strict', 'verdict' => $result->verdict, 'badge' => $result->badge]);
}

function checkGrants(string $digest, int $size): void
{
    if (!is_file(MANIFEST)) {
        report(['gate' => 'manifest-golden', 'skipped' => 'manifest-not-yet-committed']);
        return;
    }
    $manifest = document(MANIFEST);
    $entry = null;
    foreach ($manifest->integrity->files as $file) {
        if ($file->path === 'adapter.php') {
            $entry = $file;
            break;
        }
    }
    requireCase($entry !== null, 'manifest-entry', 'adapter.php is not in integrity.files');
    requireCase($entry->digest === $digest, 'manifest-digest', "manifest=$entry->digest actual=$digest");
    requireCase($entry->bytes === $size, 'manifest-length', "$entry->bytes vs $size");
    foreach (['readScopes', 'writeScopes'] as $scope) {
        $claims = $manifest->capabilities->$scope;
        $grants = $manifest->permissions->filesystem->$scope;
        sort($claims, SORT_STRING);
        sort($grants, SORT_STRING);
        requireCase($claims === $grants, 'manifest-scope-grants', $scope);
    }
    report(['gate' => 'manifest-golden', 'adapter' => $manifest->adapter->id]);
}

gate(function (): array {
    $php = findTool('LEKALO_PHP', 'php');
    requireCase($php !== null, 'php-missing', 'Install PHP >= 8.3 or set LEKALO_PHP');
    $root = realpath(DIRECTORY);
    $env = getenv();
    $env['LEKALO_PHP_SRC'] = realpath(HOST . '/tests/external/lekalo-php/src');
    foreach ([
        '../../tests/external/lekalo-php/tests/protocol.php',
        'tests/process.php',
        '../../tests/external/lekalo-php/tests/analyzer.php',
        '../../tests/external/lekalo-php/tests/composition.php',
        '../../tests/external/lekalo-php-laravel/tests/laravel.php',
    ] as $suite) {
        [$exit, $stdout, $stderr] = run([$php, '-n', "$root/$suite"], $root, env: $env);
        requireCase($exit === 0, 'php-suite-failed', "$suite: " . substr($stderr, 0, 400));
        $lines = explode("\n", trim($stdout));
        $summary = json_decode(end($lines), true);
        requireCase(is_array($summary), 'php-suite-unparseable', $suite);
        requireCase(($summary['failures'] ?? null) === 0, 'php-suite-failures', [$suite, $summary]);
        report($summary + ['suite' => $suite]);
    }

    [$exit, $stdout, $stderr] = run([$php, '-n', "$root/build.php", '--check'], $root);
    requireCase($exit === 0, 'build-check', $stderr ?: $stdout);
    $build = json_decode($stdout, false, 512, JSON_THROW_ON_ERROR);
    $artifact = "$root/adapter.php";
    $bytes = file_get_contents($artifact);
    $digest = digest($bytes);
    requireCase($build->digest === $digest, 'artifact-digest', 'Committed bytes differ from the build digest');
    report(['gate' => 'packaging', 'digest' => $digest]);
    if (getenv('LEKALO_SKIP_CONFORMANCE') !== '1') {
        conformance($php, $artifact);
    }
    checkGrants($digest, strlen($bytes));
    return ['ok' => true, 'gate' => 'php-laravel-adapter'];
});
