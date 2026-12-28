<?php
/** Issue #56. Execute generated and user-edited Laratesto tests on the locked planner fixture. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{findTool, run, sandbox};

require_once __DIR__ . '/lib/laravel-generation.php';

const PLANNER = HOST . '/tests/fixtures/php-laravel/planner';
const SCENARIOS = HOST . '/tests/fixtures/orchestration/project/lekalo/scenarios';
const GENERATED = 'src/generated/php-laravel/scenario-tests';
const RECORDS = '.lekalo/import/scenario-runs';
const CUSTODY = '.lekalo/import/toolchain/php-laravel.json';
const HAPPY = 'planner.scenario.focus_happy';
const SCAFFOLDED = 'planner.scenario.focus_scaffolded';
const TEST_FILE = 'tests/lekalo/scenario-tests/planner/' . SCAFFOLDED . '.test.php';
const PORT = 'tests/Support/PlannerPort.php';

function copyFixture(string $from, string $to): void
{
    if (!is_dir($to)) {
        requireCase(mkdir($to, 0700, true), 'mkdir', $to);
    }
    foreach (scandir($from) as $name) {
        if ($name === '.' || $name === '..') {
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

function planner(string $php, callable $test): void
{
    sandbox([], function (string $root) use ($php, $test) {
        $project = new Project(realpath($root), $php);
        copyFixture(PLANNER, $project->root);
        copyFixture(SCENARIOS, "$project->root/lekalo/scenarios");
        $project->write(IR_PATH, file_get_contents(MINIMAL_IR));
        $test($project);
    });
}

/** Three support files, a generated test and its map. */
function generateScenario(Project $project, string $id): array
{
    [$dry, $apply] = $project->generate("lekalo/scenarios/$id.json", "$id.json");
    requireCase(preg_match('/^plan-[0-9a-f]{64}$/D', $dry->evidence->plan_id) === 1, 'plan-id', $id);
    requireCase(count($dry->writes) === 5 && canonical($apply->writes) === canonical($dry->writes), 'writes', $id);
    foreach ($dry->writes as $entry) {
        requireCase(str_starts_with($entry->path, GENERATED . '/'), 'scenario-scope', $entry->path);
        requireCase(digest($project->read($entry->path)) === $entry->sha256, 'write-digest', $entry->path);
    }
    return [$dry->evidence->plan_id, canonical($dry->writes)];
}

function editScaffold(Project $project): void
{
    $doc = document(SCENARIOS . '/' . HAPPY . '.json');
    $doc->scenarioId = SCAFFOLDED;
    $doc->bindings = [[
        'backend' => 'native', 'runner' => 'laratesto', 'runnerVersion' => 'bundled-toolchain',
        'capabilities' => [], 'capabilityDigest' => 'sha256:' . str_repeat('0', 64),
        'mode' => 'scaffolded', 'test' => SCAFFOLDED,
    ]];
    $input = 'lekalo/scenarios/' . SCAFFOLDED . '.json';
    $project->write($input, prettyJson($doc));
    [$dry] = $project->generate($input, 'scaffolded');
    requireCase(in_array(TEST_FILE, array_column($dry->writes, 'path'), true), 'missing-scaffold');
    $original = $project->read(TEST_FILE);
    $edited = preg_replace('/<\?php/', "<?php\n\n// user-owned scaffold — edits persist", $original, 1);
    requireCase($edited !== $original, 'scaffold-edit');
    $project->write(TEST_FILE, $edited);
    $regen = $project->call(request('generate', 'regen-scaffolded', $input) + ['dry_run' => true]);
    $paths = array_column($regen->writes, 'path');
    requireCase(!in_array(TEST_FILE, $paths, true), 'scaffold-replanned');
    requireCase(in_array(substr(TEST_FILE, 0, -4) . '.map.json', $paths, true), 'missing-scaffold-map');
    requireCase($project->read(TEST_FILE) === $edited, 'scaffold-overwritten');
}

function testo(Project $project, bool $expectSuccess = true): string
{
    // An ANSI color prefix can join the first digit of the skip count on CI.
    $command = [$project->php, 'vendor/bin/testo', 'run', '--config', 'testo.php', '--suite=Laravel', '--no-ansi'];
    [$exit, $out, $err] = run($command, $project->root, seconds: 300, maxOutputBytes: 64 * 1024 * 1024);
    requireCase($expectSuccess ? $exit === 0 : $exit > 0, 'testo-exit', [$exit, substr($out . $err, 0, 4000)]);
    return $out . $err;
}

function checkRecord(Project $project, string $id): void
{
    $bytes = $project->read(RECORDS . "/$id.json");
    $record = json_decode($bytes, false, 512, JSON_THROW_ON_ERROR);
    requireCase($record->schema_version === 'lekalo/scenario-run/v0.4.0'
        && $record->identity === 'dev.lekalo.scenario-run@0.4.0'
        && $record->scenario->id === $id && $record->runner->id === 'laratesto', 'scenario-run', $id);
    $mode = $id === SCAFFOLDED ? 'scaffolded' : 'generated';
    requireCase($record->binding_mode === $mode, 'binding-mode', $id);
    $test = $id === SCAFFOLDED ? TEST_FILE : GENERATED . "/planner/$id.test.php";
    requireCase($record->test->fingerprint === digest($project->read($test)), 'test-fingerprint', $id);
    $expected = $id === 'planner.scenario.focus_concurrent' ? 'unsupported' : 'pass';
    requireCase(is_array($record->assertions) && $record->assertions !== [], 'missing-assertions', $id);
    foreach ($record->assertions as $row) {
        requireCase($row->outcome === $expected, 'assertion-outcome', [$id, $row]);
    }
    requireCase(preg_match('~[/\\\\](Users|Temp)[/\\\\]|tmpdir~', $bytes) === 0
        && !str_contains($bytes, $project->root), 'host-path', $id);
}

function keysOf(object $doc): array
{
    $keys = array_keys((array) $doc);
    sort($keys);
    return $keys;
}

function checkToolchain(Project $project): void
{
    $record = document("$project->root/" . CUSTODY);
    requireCase(keysOf($record) === ['adapter', 'identity', 'runner', 'schema_version', 'toolchain']
        && $record->schema_version === 'lekalo/scenario-toolchain/v0.1.0'
        && $record->identity === 'dev.lekalo.scenario-toolchain@0.1.0'
        && $record->adapter->id === 'lekalo-target-php-laravel'
        && $record->runner->id === 'laratesto', 'toolchain');
    $observed = $record->toolchain;
    [$exit, $version] = run([$project->php, '-r', 'echo PHP_VERSION;'], HOST);
    requireCase($exit === 0 && $observed->php === trim($version), 'php-version', $observed->php);
    $lock = PLANNER . '/composer.lock';
    requireCase($observed->composer_lock === digest(file_get_contents($lock)), 'composer-lock');
    $locked = array_column(document($lock)->packages, 'version', 'name');
    requireCase(keysOf($observed->packages) === ['ichinya/laratesto', 'laravel/framework', 'testo/testo'], 'packages');
    foreach ($observed->packages as $package => $version) {
        requireCase($version === $locked[$package], 'package-version', $package);
    }
}

function positive(Suite $suite, Project $project): void
{
    $ids = array_map(fn($path) => basename($path, '.json'), glob(SCENARIOS . '/*.json'));
    $suite->step('the planner fixture materializes with the port declaration and the IR evidence', function () use ($project, $ids) {
        foreach (['lekalo/php-test-port.json', PORT, IR_PATH] as $path) {
            requireCase(is_file("$project->root/$path"), 'fixture', $path);
        }
        requireCase(count($ids) === 6, 'scenario-inventory', $ids);
    });
    $plans = [];
    $suite->step('the bundled adapter generates every scenario (dry-run then apply)', function () use ($project, $ids, &$plans) {
        foreach ($ids as $id) {
            $plans[$id] = generateScenario($project, $id);
        }
    });
    $suite->step('a second generation round plans byte-identical writes', function () use ($project, $plans) {
        foreach ($plans as $id => $plan) {
            requireCase(generateScenario($project, $id) === $plan, 'scenario-plan-drift', $id);
        }
    });
    $suite->step('a scaffolded scenario emits once and survives user custody', fn() => editScaffold($project));
    $suite->step('the generated tests execute under the pinned Testo suite', function () use ($project) {
        $output = testo($project);
        requireCase(preg_match('/\b1 skipped\b/', $output) === 1, 'concurrency-skip', substr($output, -800));
    });
    $suite->step('run records satisfy the closed evidence contract', function () use ($project, $ids) {
        foreach ([...$ids, SCAFFOLDED] as $id) {
            checkRecord($project, $id);
        }
    });
    $suite->step('the toolchain custody record carries the exact observed versions', fn() => checkToolchain($project));
    $suite->step('reruns are clean: the second suite run reproduces identical records', function () use ($project, $ids) {
        $files = array_map(fn($id) => RECORDS . "/$id.json", [...$ids, SCAFFOLDED]);
        $files[] = CUSTODY;
        $before = [];
        foreach ($files as $path) {
            $before[$path] = $project->read($path);
        }
        // Exercise both overwrite and fresh publication. Stale records must never satisfy the latter.
        foreach (['overwrite', 'fresh'] as $mode) {
            if ($mode === 'fresh') {
                foreach ($files as $path) {
                    $project->remove($path);
                }
            }
            testo($project);
            foreach ($before as $path => $bytes) {
                requireCase(is_file("$project->root/$path"), 'missing-record', [$mode, $path]);
                requireCase($project->read($path) === $bytes, 'record-drift', [$mode, $path]);
            }
        }
    });
}

function missingEvent(Project $project): void
{
    generateScenario($project, HAPPY);
    $source = $project->read(PORT);
    $original = 'return array_map(static fn (array $e): array => [...$e], $this->emissionLog);';
    $edited = str_replace($original, 'return [];', $source, $count);
    requireCase($count === 1, 'port-mutation');
    $project->write(PORT, $edited);
    testo($project, false);
    $record = document("$project->root/" . RECORDS . '/' . HAPPY . '.json');
    requireCase(array_filter($record->assertions, fn($row) => $row->step_id === 'emitted' && $row->outcome === 'fail') !== [],
        'unrecorded-failure', $record->assertions);
}

function brokenBootstrap(Project $project): void
{
    generateScenario($project, HAPPY);
    testo($project);
    checkRecord($project, HAPPY);
    $record = RECORDS . '/' . HAPPY . '.json';
    $project->remove($record);
    $file = 'app/application.php';
    $edited = str_replace("<?php\n", "<?php\nthrow new \\RuntimeException('boot-broken');\n", $project->read($file), $count);
    requireCase($count === 1, 'bootstrap-mutation');
    $project->write($file, $edited);
    testo($project, false);
    requireCase(!file_exists("$project->root/$record"), 'unexpected-bootstrap-record');
}

gate(function () {
    requireCase(is_file(PLANNER . '/vendor/autoload.php'), 'missing-vendor',
        'Run composer install --no-interaction --prefer-dist --no-scripts in ' . PLANNER . ' before verification.');
    $php = findTool('PHP_BINARY', 'php') ?? PHP_BINARY;
    $suite = new Suite();
    planner($php, fn($project) => positive($suite, $project));
    $suite->step('negative control: a lying port turns the happy scenario into a recorded assertion failure',
        fn() => planner($php, missingEvent(...)));
    $suite->step('negative control: a broken fixture bootstrap is infrastructure, not an assertion failure',
        fn() => planner($php, brokenBootstrap(...)));
    return ['ok' => true, 'gate' => 'php-laravel-scenario-tests', 'scenarios' => 6];
});
