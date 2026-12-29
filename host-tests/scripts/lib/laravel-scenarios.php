<?php
/** Fixture, generators and real Laratesto runner shared by the scenario and parity gates. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{run, sandbox};

require_once __DIR__ . '/laravel-generation.php';

const SCENARIOS = HOST . '/tests/fixtures/orchestration/project/lekalo/scenarios';
const GENERATED = 'src/generated/php-laravel/scenario-tests';
const RECORDS = '.lekalo/import/scenario-runs';
const HAPPY = 'planner.scenario.focus_happy';
const PORT = 'tests/Support/PlannerPort.php';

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

function testo(Project $project, bool $expectSuccess = true): string
{
    // An ANSI color prefix can join the first digit of the skip count on CI.
    $command = [$project->php, 'vendor/bin/testo', 'run', '--config', 'testo.php', '--suite=Laravel', '--no-ansi'];
    [$exit, $out, $err] = run($command, $project->root, seconds: 300, maxOutputBytes: 64 * 1024 * 1024);
    requireCase($expectSuccess ? $exit === 0 : $exit > 0, 'testo-exit', [$exit, substr($out . $err, 0, 4000)]);
    return $out . $err;
}

function liePhpPort(Project $project): void
{
    $source = $project->read(PORT);
    $original = 'return array_map(static fn (array $e): array => [...$e], $this->emissionLog);';
    $edited = str_replace($original, 'return [];', $source, $count);
    requireCase($count === 1, 'port-mutation');
    $project->write(PORT, $edited);
}
