<?php
/** Real one-shot exchanges with the shipped PHP/Laravel adapter. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use Throwable;
use function Lekalo\Tests\Host\{run, sandbox};

require_once __DIR__ . '/laravel-manifest.php';
require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

const PLANNER = HOST . '/tests/fixtures/php-laravel/planner';
const IR_PATH = '.lekalo/cache/ir/planner.json';
const MINIMAL_IR = HOST . '/tests/fixtures/adapter-conformance/inputs/ir-minimal.json';
const TYPE_FIXTURES = HOST . '/tests/fixtures/php-laravel/types';
const TYPE_INPUT = 'lekalo/types/planner.types.json';
const TYPES = '.lekalo/generated/php-laravel/types';

final class Suite
{
    private int $passed = 0;

    public function step(string $name, callable $test): void
    {
        try {
            $test();
        } catch (Throwable $error) {
            fwrite(STDERR, "not ok - $name\n");
            throw $error;
        }
        ++$this->passed;
        echo "ok - $name\n";
    }

    public function result(?string $suite = null): array
    {
        return $suite === null
            ? ['ok' => true, 'passed' => $this->passed]
            : ['ok' => true, 'suite' => $suite, 'checks' => $this->passed];
    }
}

function request(string $operation, string $seed, ?string $input = null, bool $targeted = true): array
{
    $request = ['protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'project_root' => '.', 'operation' => $operation];
    if ($input !== null) {
        $request['ir_path'] = $input;
    }
    if ($targeted) {
        $request += ['target' => 'php-laravel', 'profile' => 'default'];
    }
    return $request + ['request_id' => 'req-' . hash('sha256', $seed)];
}

function typeFiles(
    string $fixture = 'planner',
    string $ir = MINIMAL_IR,
    string $input = TYPE_INPUT,
    string $destination = IR_PATH,
): array {
    $bytes = file_get_contents($ir);
    $doc = document(TYPE_FIXTURES . "/inputs/$fixture.types.json");
    $doc->irDigest = digest($bytes);
    return [$destination => $bytes, $input => canonical($doc) . "\n"];
}

function copyFixture(string $from, string $to, bool $skipVendor = false): void
{
    if (!is_dir($to)) {
        requireCase(mkdir($to, 0700, true), 'mkdir', $to);
    }
    foreach (scandir($from) as $name) {
        if ($name === '.' || $name === '..' || ($skipVendor && $name === 'vendor')) {
            continue;
        }
        $file = "$from/$name";
        requireCase(!is_link($file), 'fixture-link', $file);
        if (is_dir($file)) {
            copyFixture($file, "$to/$name");
        } else {
            requireCase(copy($file, "$to/$name"), 'copy-fixture', $file);
        }
    }
}

function project(array $files, callable $test): mixed
{
    return sandbox($files, fn(string $root) => $test(new Project($root)));
}

final class Project
{
    public readonly string $php;

    public function __construct(public readonly string $root, ?string $php = null)
    {
        $this->php = $php ?? (getenv('LEKALO_PHP') ?: 'php');
    }

    public function write(string $path, string $bytes): void
    {
        $file = "$this->root/$path";
        if (!is_dir(dirname($file))) {
            requireCase(mkdir(dirname($file), 0700, true), 'mkdir', $path);
        }
        requireCase(file_put_contents($file, $bytes) === strlen($bytes), 'write', $path);
    }

    public function read(string $path): string
    {
        return file_get_contents("$this->root/$path");
    }

    public function remove(string $path): void
    {
        requireCase(unlink("$this->root/$path"), 'unlink', $path);
    }

    private function exchange(array $request): array
    {
        return run([$this->php, DIRECTORY . '/adapter.php'],
            $this->root, json_encode($request, JSON_FLAGS), maxOutputBytes: 64 * 1024 * 1024);
    }

    /** Protocol errors carry an envelope. Input refusals use stderr and no envelope. */
    public function call(array $request, ?string $errorCode = null): object
    {
        [$exit, $stdout, $stderr] = $this->exchange($request);
        requireCase($exit === 0, 'adapter-exit', [$exit, substr($stderr, 0, 2000)]);
        $lines = preg_grep('/^\s*\{/', explode("\n", $stdout));
        requireCase($lines !== [], 'missing-envelope', $request);
        $reply = json_decode(end($lines), false, 512, JSON_THROW_ON_ERROR);
        if ($errorCode === null) {
            requireCase($reply->status === 'ok', 'adapter-status', $reply);
        } else {
            requireCase($reply->status === 'error' && $reply->error->code === $errorCode, $errorCode, $reply);
            requireCase(!property_exists($reply, 'writes') && !property_exists($reply->evidence, 'plan_id'),
                'veto-with-plan', $reply);
        }
        return $reply;
    }

    public function refuse(array $request, string $expected): void
    {
        [$exit, $stdout, $stderr] = $this->exchange($request);
        requireCase($exit !== 0 && trim($stdout) === '', 'expected-refusal', $expected);
        $error = json_decode(trim($stderr), false, 512, JSON_THROW_ON_ERROR);
        requireCase($error->diagnostic === $expected, $expected, $error);
    }

    /** Apply exactly the plan returned by this dry run. */
    public function generate(string $path, string $seed): array
    {
        $dry = $this->call(request('generate', "dry-$seed", $path) + ['dry_run' => true]);
        $apply = $this->call(request('generate', "apply-$seed", $path)
            + ['dry_run' => false, 'plan_id' => $dry->evidence->plan_id]);
        return [$dry, $apply];
    }

    public function findings(string $operation, string $path, string $seed): array
    {
        return $this->call(request($operation, $seed, $path))->result->findings;
    }
}

function loadClassmap(Project $project, string $family): void
{
    // Load the generated classes in isolation, without Composer or a project autoloader.
    $loader = <<<'CODE'
    $map = require 'classmap.php';
    foreach ($map as $relative) {
        require $relative;
    }
    $loaded = array_filter(array_keys($map), fn($class) =>
        class_exists($class) || interface_exists($class) || enum_exists($class));
    echo count($loaded) . '/' . count($map);
    exit($map !== [] && count($loaded) === count($map) ? 0 : 1);
    CODE;
    [$exit, $stdout, $stderr] = run([$project->php, '-n', '-r', $loader],
        "$project->root/$family", '', 60);
    requireCase($exit === 0 && preg_match('~^\d+/\d+$~D', $stdout) === 1, 'load-classmap', [$stdout, $stderr]);
}
