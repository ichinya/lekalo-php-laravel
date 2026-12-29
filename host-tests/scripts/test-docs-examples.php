<?php
/** Replay the documented Laravel pilot in a disposable, independently indexed checkout. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{run, sandbox};

require_once __DIR__ . '/lib/laravel-docs.php';

const TYPESCRIPT = 'tests/external/lekalo-typescript';
const ADAPTER = TYPESCRIPT . '/adapters/node-typescript';
const PLANNER = 'tests/fixtures/php-laravel/planner';
const INPUTS = [
    'scripts', 'adapters', 'external-tools.lock.json', TYPESCRIPT, 'tests/external/lekalo-php',
    'tests/external/lekalo-php-laravel', 'contracts', 'tests/fixtures', 'docs', 'README.md',
    'Cargo.toml', 'Cargo.lock', 'crates', '.gitattributes',
];

function replayEnvironment(): array
{
    $env = getenv();
    // Keep clean filters, but never lend the source checkout's index to the copy.
    foreach (array_keys($env) as $key) {
        if (in_array(strtoupper($key), ['GIT_DIR', 'GIT_COMMON_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE',
            'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES'], true)) {
            unset($env[$key]);
        }
    }
    return $env;
}

function fixtureGit(string $cwd, array $args, array $env, string $stage): string
{
    [$exit, $stdout] = run(['git', ...$args], $cwd, seconds: 120, env: $env, maxOutputBytes: 32 * 1024 * 1024);
    if ($exit !== 0) {
        fwrite(STDERR, json_encode(['gate' => 'fixture-git', 'stage' => $stage, 'exit' => $exit,
            'signal' => null, 'code' => null], JSON_FLAGS) . "\n");
        throw new GateFailure('fixture-git', $stage);
    }
    return $stdout;
}

function trackedSources(array $env): array
{
    $files = fixtureGit(HOST, ['ls-files', '-z'], $env, 'replay-inventory');
    if (is_dir(HOST . '/.ci/candidate')) {
        $files .= fixtureGit(HOST . '/.ci/candidate', ['ls-files', '-z', '--', 'host-tests/'], $env, 'candidate-inventory');
    }
    $tracked = [];
    foreach (explode("\0", $files) as $file) {
        $path = preg_replace('#^host-tests/#', '', $file);
        while ($path !== '' && $path !== '.' && !isset($tracked[$path])) {
            $tracked[$path] = true;
            $path = dirname($path);
        }
    }
    return $tracked;
}

function copyFile(string $from, string $to): void
{
    requireCase(copy($from, $to), 'copy-file');
    if (PHP_OS_FAMILY !== 'Windows' && is_executable($from)) {
        requireCase(chmod($to, 0755), 'copy-executable');
    }
}

// Use the same filter when copying and comparing. Tracked fixtures inside
// normally ignored directories are still inputs, including their ancestors.
function visit(string $base, string $path, ?string $dest, ?array $tracked, array &$hashes, bool $ignored = false): void
{
    $source = "$base/$path";
    if (is_file($source)) {
        if ($tracked !== null) {
            $hashes[$path] = hash_file('sha256', $source);
            requireCase($hashes[$path] !== false, 'hash-input');
        }
        if ($dest !== null) {
            copyFile($source, "$dest/$path");
        }
        return;
    }
    requireCase(is_dir($source) && ($base === HOST && in_array($path, INPUTS, true) || !is_link($source)), 'invalid-directory', $path);
    if ($dest !== null && !is_dir("$dest/$path")) {
        requireCase(mkdir("$dest/$path", 0700, true), 'copy-directory');
    }
    $names = scandir($source);
    requireCase($names !== false, 'read-directory');
    foreach ($names as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $skip = $ignored || in_array($name, ['.git', 'target', 'node_modules', 'vendor', '.lekalo', '.repowise'], true);
        $child = "$path/$name";
        if ($tracked === null || !$skip || isset($tracked[$child])) {
            visit($base, $child, $dest, $tracked, $hashes, $skip);
        }
    }
}

function inventory(string $base, array $tracked, ?string $dest = null): array
{
    $hashes = [];
    foreach (INPUTS as $path) {
        visit($base, $path, $dest, $tracked, $hashes);
    }
    return $hashes;
}

function checkDependencies(): void
{
    $vendor = HOST . '/' . PLANNER . '/vendor';
    requireCase(is_file("$vendor/autoload.php"), 'planner-vendor-missing');
    $lock = document(HOST . '/' . PLANNER . '/composer.lock');
    $installed = array_column(document("$vendor/composer/installed.json")->packages, 'version', 'name');
    foreach ([...$lock->packages, ...$lock->{'packages-dev'}] as $package) {
        requireCase(($installed[$package->name] ?? null) === $package->version, 'composer-pin', $package->name);
    }

    $adapter = HOST . '/' . ADAPTER;
    $pins = document("$adapter/compiler-resources.json");
    $os = match (PHP_OS_FAMILY) { 'Windows' => 'win32', 'Darwin' => 'darwin', default => strtolower(PHP_OS_FAMILY) };
    $arch = match (strtolower(php_uname('m'))) { 'x86_64', 'amd64' => 'x64', 'arm64', 'aarch64' => 'arm64', default => '' };
    $native = array_column($pins->resources, 'package', 'platform')["$os-$arch"] ?? null;
    requireCase($native !== null, 'unsupported-compiler-platform');
    foreach (['typescript', $native] as $name) {
        $file = "$adapter/node_modules/$name/package.json";
        requireCase(is_file($file) && document($file)->version === $pins->typescript, 'authoring-compiler-pin', $name);
    }

    // The Vue example uses a different compiler from the authoring adapter.
    $paths = [__DIR__ . '/node_modules', HOST . '/node_modules', ...explode(PATH_SEPARATOR, (string) getenv('NODE_PATH'))];
    $screen = document(HOST . '/tests/fixtures/php-laravel/routes/ui/package.json');
    $pins = ['typescript' => '5.9.3', '@vue/compiler-sfc' => '3.4.38', 'vue' => '3.4.38', 'vue-tsc' => '3.1.8'];
    requireCase(canonical($screen->devDependencies) === canonical((object) $pins), 'planner-screen-pins');
    foreach (['ajv' => '8.20.0'] + $pins as $name => $version) {
        $found = null;
        foreach ($paths as $path) {
            if ($path !== '' && is_file("$path/$name/package.json")) {
                $found = document("$path/$name/package.json")->version;
                break;
            }
        }
        requireCase($found === $version, 'planner-dependency-pin', $name);
    }
}

function verifyPilot(string $output): void
{
    $start = strrpos("\n" . $output, "\n{");
    requireCase($start !== false, 'missing-pilot-report');
    $value = json_decode(substr($output, $start), false, 512, JSON_THROW_ON_ERROR);
    requireCase($value->ok === true && $value->gate === 'pilot-laravel-vue', 'invalid-pilot-report');
    $expected = ['model-neutrality', 'observed-baseline', 'php-laravel-operations',
        'php-laravel-routes', 'php-laravel-ui', 'mago'];
    if ($value->legs === 10) {
        $expected[] = 'mago-real';
    }
    array_push($expected, 'php-laravel-native-gates', 'php-laravel-scenario-tests', 'php-laravel-parity');
    requireCase($value->legs === count($expected) && is_array($value->results)
        && count($value->results) === count($expected), 'pilot-leg-count');
    foreach ($expected as $index => $leg) {
        $result = $value->results[$index];
        requireCase($result->leg === $leg && $result->ok === true, 'pilot-leg', $leg);
    }
}

function replayPlanner(string $root): void
{
    $bin = getenv('LEKALO_BIN') ?: HOST . '/target/debug/lekalo' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    requireCase(is_file($bin), 'binary-missing');
    checkDependencies();
    $env = replayEnvironment();
    $tracked = trackedSources($env);
    $copy = "$root/repository";
    $temp = "$root/tmp";
    requireCase(mkdir($temp, 0700) && mkdir($copy, 0700), 'prepare-copy');
    $env['TEMP'] = $env['TMP'] = $env['TMPDIR'] = $temp;
    $before = inventory(HOST, $tracked, $copy);
    $unused = [];
    visit(HOST, ADAPTER . '/node_modules', $copy, null, $unused);
    requireCase(mkdir("$copy/target/debug", 0700, true), 'prepare-cli');
    $env['LEKALO_BIN'] = $env['LEKALO_DEBUG_BIN'] = "$copy/target/debug/" . basename($bin);
    copyFile($bin, $env['LEKALO_BIN']);
    fixtureGit($copy, ['init', '--quiet'], $env, 'replay-init');
    fixtureGit($copy, ['-c', 'core.autocrlf=false', 'add', '--force', '--', '.gitattributes', 'tests/fixtures'], $env, 'replay-add');
    visit(HOST, PLANNER . '/vendor', $copy, null, $unused);
    requireCase(inventory($copy, $tracked) === $before, 'copy-drift');

    // Only the literal, validated planner command can reach this runner.
    [$exit, $stdout, $stderr] = run([PHP_BINARY, PILOT_SCRIPT], $copy, seconds: 900, env: $env, maxOutputBytes: 32 * 1024 * 1024);
    if ($exit !== 0) {
        preg_match_all('/^FAIL - ([a-z-]+) /m', $stdout, $failed);
        $gitFailures = [];
        foreach (explode("\n", $stderr) as $line) {
            $failure = json_decode($line);
            if (($failure->gate ?? null) === 'fixture-git') {
                $gitFailures[] = $failure;
            }
        }
        fwrite(STDERR, json_encode(['gate' => 'docs-examples-child', 'program' => 'php', 'exit' => $exit,
            'signal' => null, 'code' => null, 'failedLegs' => $failed[1], 'gitFailures' => $gitFailures], JSON_FLAGS) . "\n");
        throw new GateFailure('pilot-failed', $exit);
    }
    verifyPilot($stdout);
    requireCase(inventory($copy, $tracked) === $before, 'unexpected-fixture-write');
    requireCase(inventory(HOST, $tracked) === $before, 'source-preservation');
}

gate(function () use ($argv): array {
    $args = array_slice($argv, 1);
    requireCase(in_array($args, [[], ['--static'], ['--lane', 'planner']], true), 'unknown-docs-arguments');
    $registry = document(HOST . '/tests/fixtures/docs/examples.json');
    $controls = verifyRecipes($registry);
    $result = ['ok' => true, 'gate' => 'docs-examples'];
    if ($args === ['--static']) {
        return $result + ['mode' => 'static', 'examples' => count($registry->examples),
            'setup' => count($registry->setup), 'controls' => $controls];
    }
    require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';
    if (!$args) {
        [$exit, $out, $err] = run(['cargo', 'run', '--quiet', '--locked', '--manifest-path',
            'scripts/contracts/Cargo.toml', '--bin', 'docs-maintenance', '--', 'examples', '--lane', 'portable'],
            HOST, seconds: 900, maxOutputBytes: 32 * 1024 * 1024);
        echo $out;
        fwrite(STDERR, $err);
        exit($exit);
    }
    sandbox([], replayPlanner(...));
    echo 'ok - docs ', PILOT_ID, "\n";
    return $result + ['lane' => 'planner', 'examples' => 1, 'commands' => 1,
        'controls' => $controls, 'sourcePreserved' => true];
});
