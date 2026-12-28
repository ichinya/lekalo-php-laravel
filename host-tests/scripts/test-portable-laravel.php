<?php
/** Exercise the real PHP package and an independent facts provider through the public CLI. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use function Lekalo\Tests\Host\{run, sandbox};

require_once __DIR__ . '/lib/laravel-json.php';
require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

function writeFile(string $path, string $text): void
{
    requireCase(file_put_contents($path, $text) === strlen($text), 'write', $path);
}

function writeJson(string $path, array|object $data): void
{
    writeFile($path, json_encode($data, JSON_FLAGS | JSON_PRETTY_PRINT));
}

function workspace(string $root, array $declarations): void
{
    writeJson("$root/lekalo.workspace.yaml", ['schema' => 'lekalo/workspace/v1'] + $declarations);
}

function packagePath(string $package): string
{
    $path = realpath(HOST . "/tests/external/$package");
    requireCase($path !== false, 'missing-package', $package);
    return 'path:' . $path;
}

function cli(string $tmp): callable
{
    $bin = getenv('LEKALO_BIN') ?: realpath(HOST) . '/target/debug/lekalo';
    $env = getenv();
    $env['LEKALO_PACKAGE_HOME'] = "$tmp/cache";
    unset($env['LEKALO_PROJECT'], $env['LEKALO_SERVICES']);
    return function (string $cwd, array $args, int $expected = 0) use ($bin, $env): object {
        [$exit, $stdout, $stderr] = run([$bin, '--json', ...$args], $cwd, env: $env);
        requireCase($exit === $expected, 'cli-exit', [$cwd, $args, $exit, $stderr, $stdout]);
        return json_decode($stdout ?: $stderr, false, 512, JSON_THROW_ON_ERROR);
    };
}

function checkHealth(object $result, string $case): void
{
    requireCase(($result->diagnostics[0]->data->rule ?? null) === 'health-route', $case, $result);
}

function checkDetail(object $result, string $expected): void
{
    foreach ($result->diagnostics as $diagnostic) {
        $detail = $diagnostic->data->detail ?? '';
        if ($detail === $expected || str_starts_with($detail, "$expected/")) {
            return;
        }
    }
    throw new GateFailure($expected, $result);
}

function checkRoutes(string $tmp): void
{
    $run = cli($tmp);
    $parent = "$tmp/pushhard";
    $api = "$parent/api";
    $web = "$parent/web";
    $rules = [packagePath('lekalo-php-laravel')];
    $zen = ['command' => [PHP_BINARY, "$tmp/zen.php"]];
    foreach ([$api => packagePath('lekalo-php'), $web => $zen] as $root => $runtime) {
        requireCase(mkdir("$root/src", 0700, true), 'mkdir', $root);
        writeJson("$root/lekalo.yaml", ['schema' => 'lekalo/runtime-config/v1',
            'components' => ['app' => ['path' => 'src', 'runtime' => $runtime, 'rules' => $rules]]]);
    }
    $source = "$web/src/http.zen";
    $route = fn(string $path) => "R::get('$path', function () { return 'ok'; });";
    $php = fn(string ...$lines) => writeFile("$api/src/web.php",
        "<?php\nuse Illuminate\\Support\\Facades\\Route as R;\n" . implode("\n", $lines) . "\n");
    $health = $route('/health');
    $orders = $route('/orders');
    $php($health, $orders);
    writeFile($source, "GET /health\n");
    $pin = fn($root) => $run($root, ['runtime', 'lock'])->lock->components->app->rules[0]->digest;
    $digest = $pin($api);
    requireCase(is_string($digest) && $digest === $pin($web), 'different-rule-pins');
    $validate = ['validate', '--strict'];
    $run($api, $validate);
    $run($web, $validate);
    writeFile($source, "GET /v2/health\n");
    checkHealth($run($web, $validate, 1), 'missing-route');
    foreach (['POST', 'post /orders', 'POST orders'] as $malformed) {
        writeFile($source, "GET /health\n$malformed\n");
        checkHealth($run($web, $validate, 1), $malformed);
    }
    writeFile($source, "GET /health\n");

    workspace($api, ['exports' => ['routes' => ['kind' => 'runtime-fact', 'component' => 'app',
        'package' => 'lekalo-php-laravel', 'rule' => 'health-route']]]);
    $bundle = $run($api, ['workspace', 'export', 'routes']);
    writeJson("$web/routes.json", $bundle);
    workspace($web, ['imports' => ['routes' => ['from' => 'api', 'export' => 'routes',
        'bundle' => 'routes.json', 'digest' => $bundle->digest]]]);
    workspace($parent, ['children' => ['api' => 'api', 'web' => 'web']]);
    $expected = [(object) ['consumer' => 'web', 'import' => 'routes', 'producer' => 'api',
        'export' => 'routes', 'digest' => $bundle->digest]];
    requireCase(canonical($run($parent, $validate)->dependencies) === canonical($expected), 'dependency');

    // Reordering preserves the contract. Renaming a route affects the attached consumer.
    $php($orders, $health, '// internal implementation changed');
    $run($parent, $validate);
    $php($health, $route('/v2/orders'));
    $run($api, $validate);
    requireCase(rename($api, "$tmp/separate-api-checkout"), 'detach-api');
    $run($web, $validate);
    requireCase(rename("$tmp/separate-api-checkout", $api), 'reattach-api');
    checkDetail($run($parent, $validate, 1), 'workspace-contract-changed/web/routes/api');
    requireCase(canonical(document("$web/routes.json")) === canonical($bundle), 'consumer-bundle-changed');

    $php('// ' . $health, $orders);
    checkHealth($run($api, ['runtime', 'check'], 1), 'commented-route');
    $failure = $run($parent, $validate, 1);
    checkDetail($failure, 'workspace-child-invalid/api');
    checkDetail($failure, 'workspace-export-unavailable/web/routes/api');
    $php("R::prefix('internal')->group(function () { $health });");
    checkHealth($run($api, ['runtime', 'check'], 1), 'prefixed-route');
    $php("R::prefix(\$prefix)->group(function () { $health });");
    checkDetail($run($api, ['runtime', 'check'], 1), 'runtime-incomplete');
    $bundle->contract->fact = (object) ['routes' => []];
    writeJson("$web/routes.json", $bundle);
    checkDetail($run($web, $validate, 1), 'workspace-pin-mismatch');
}

function checkModuleApi(string $tmp): void
{
    $run = cli($tmp);
    $root = "$tmp/project";
    $args = ['validate', '--module-api', 'module-api.json'];
    $baseline = canonical($run($root, $args));
    requireCase(mkdir("$root/src"), 'mkdir', $root);
    writeJson("$root/lekalo.yaml", ['schema' => 'lekalo/runtime-config/v1',
        'components' => ['app' => ['path' => 'src', 'runtime' => packagePath('lekalo-php')]]]);
    $run($root, ['runtime', 'lock']);
    requireCase(canonical($run($root, $args)) === $baseline, 'module-runtime');
    workspace($root, ['exports' => ['tasks' => ['kind' => 'module-api', 'api' => 'module-api.json', 'module' => 'tasks']]]);
    requireCase(canonical($run($root, $args)) === $baseline, 'module-export');

    $lock = $run($root, ['module', 'api', 'lock', '--api', 'module-api.json', '--module', 'tasks',
        '--consumer', 'planner'])->moduleApiLock;
    writeJson("$root/consumer.json", $lock);
    $locked = [...$args, '--module-api-lock', 'consumer.json'];
    $run($root, $locked);
    $lock->digest = 'sha256:' . str_repeat('a', 64);
    writeJson("$root/consumer.json", $lock);
    $run($root, $locked, 3);
    $published = $run($root, ['workspace', 'export', 'tasks']);
    $standalone = $run($root, ['module', 'api', 'export', 'tasks', '--api', 'module-api.json']);
    requireCase(is_string($published->digest) && $published->digest === $standalone->modulePublicContract->digest,
        'public-digest');
}

gate(function (): array {
    $base = getenv('BB_THREAD_STORAGE') ?: null;
    $zen = file_get_contents(HOST . '/tests/fixtures/php-laravel/zen.php');
    sandbox(['zen.php' => $zen], checkRoutes(...), $base);
    $fixture = HOST . '/tests/fixtures/module-api/reference/tasks';
    $files = [];
    $entries = new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($entries) as $entry) {
        $files['project/' . substr($entry->getPathname(), strlen($fixture) + 1)] = file_get_contents($entry->getPathname());
    }
    sandbox($files, checkModuleApi(...), $base);
    return ['ok' => true, 'gate' => 'portable-laravel', 'routes' => true, 'moduleApi' => true];
});
