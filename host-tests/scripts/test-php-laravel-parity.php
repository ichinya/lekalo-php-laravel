<?php
/** Compare real node:test and Laratesto records against the same staged scenario IR. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{findTool, run};

require_once __DIR__ . '/lib/laravel-scenarios.php';

function expectedRows(object $scenario, bool $mutated): array
{
    $unsupported = $scenario->scenarioId === 'planner.scenario.focus_concurrent';
    $rows = $unsupported
        ? [['step_id' => null, 'observes' => null, 'kind' => 'scenario', 'outcome' => 'unsupported']]
        : [];
    requireCase(is_array($scenario->then) && $scenario->then !== [], 'missing-steps', $scenario->scenarioId);
    foreach ($scenario->then as $step) {
        $rows[] = [
            'step_id' => $step->stepId, 'observes' => $step->observes, 'kind' => $step->assertion->kind,
            'outcome' => $unsupported ? 'unsupported' : ($mutated && $step->stepId === 'emitted' ? 'fail' : 'pass'),
        ];
    }
    return $rows;
}

function semanticRecord(object $record, object $scenario, string $runner, bool $mutated): array
{
    $binding = $record->scenario;
    $label = [$runner, $scenario->scenarioId];
    requireCase($record->schema_version === 'lekalo/scenario-run/v0.4.0'
        && $record->identity === 'dev.lekalo.scenario-run@0.4.0'
        && $record->runner->id === $runner && $record->binding_mode === 'generated'
        && $binding->id === $scenario->scenarioId && $binding->version === $scenario->scenarioVersion
        && $binding->ir_digest === $scenario->irRef->digest
        && is_array($binding->symbols) && is_array($binding->operations), 'scenario-binding', $label);
    requireCase(is_array($record->assertions) && $record->assertions !== [], 'missing-assertions', $label);
    $rows = [];
    foreach ($record->assertions as $row) {
        requireCase(property_exists($row, 'step_id') && property_exists($row, 'observes'), 'missing-step', $label);
        $rows[] = [
            'step_id' => $row->step_id, 'observes' => $row->observes,
            'kind' => $row->kind, 'outcome' => $row->outcome,
        ];
    }
    requireCase($rows === expectedRows($scenario, $mutated), 'unexpected-assertions', [$label, $rows]);
    return ['symbols' => $binding->symbols, 'operations' => $binding->operations, 'assertions' => $rows];
}

function compareRecords(object $node, object $php, object $scenario, bool $mutated = false): array
{
    $left = semanticRecord($node, $scenario, 'node:test', $mutated);
    $right = semanticRecord($php, $scenario, 'laratesto', $mutated);
    requireCase($left === $right, 'backend-divergence', [$scenario->scenarioId, $left, $right]);
    $rows = fn($record) => $mutated
        ? array_values(array_filter($record['assertions'], fn($row) => $row['outcome'] === 'fail'))
        : $record['assertions'];
    if ($mutated) {
        requireCase(array_column($rows($left), 'step_id') === ['emitted'], 'unrecorded-failure');
    }
    return ['equal' => true, 'node' => $rows($left), 'php' => $rows($right)];
}

function comparisonEvidence(array $corpus, array $rows, array $mutation): array
{
    return [
        'schema_version' => 'lekalo/scenario-comparison/v0.1.0',
        'identity' => 'dev.lekalo.scenario-comparison@0.1.0',
        'role' => 'observed-baseline-equivalence-evidence',
        'corpus' => ['scenario_count' => count($corpus), 'scenarios' => $corpus],
        'ir_evidence' => [
            'path' => 'tests/fixtures/adapter-conformance/inputs/ir-minimal.json',
            'digest' => digest(file_get_contents(MINIMAL_IR)),
        ],
        'backends' => [
            ['backend' => 'node-typescript', 'runner' => 'node:test', 'binding_mode' => 'generated'],
            ['backend' => 'php-laravel', 'runner' => 'laratesto', 'binding_mode' => 'generated'],
        ],
        'scenarios' => $rows,
        'mutation' => [
            'kind' => 'shared-lying-port',
            'note' => 'one recorded assertion failure per backend at the same semantic step',
            'focus_happy' => $mutation,
        ],
    ];
}

gate(function () use ($argv) {
    requireCase(count($argv) === 1 || (count($argv) === 3 && $argv[1] === '--emit-evidence' && $argv[2] !== ''),
        'usage', 'php scripts/test-php-laravel-parity.php [--emit-evidence FILE]');
    requireCase(is_file(PLANNER . '/vendor/autoload.php'), 'missing-vendor', PLANNER);
    $corpus = $scenarios = [];
    foreach (glob(SCENARIOS . '/*.json') as $path) {
        $id = basename($path, '.json');
        $scenarios[$id] = document($path);
        requireCase($scenarios[$id]->scenarioId === $id, 'scenario-id', $id);
        $corpus[] = ['id' => $id, 'digest' => digest(file_get_contents($path))];
    }
    requireCase(count($corpus) === 6, 'scenario-inventory', $corpus);
    [$exit, $out, $err] = run(['node', 'tests/external/lekalo-typescript/scripts/run-planner-scenarios.mjs'],
        HOST, seconds: 420, maxOutputBytes: 64 * 1024 * 1024);
    requireCase($exit === 0, 'node-suite', [$exit, substr($err, 0, 4000)]);
    $node = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
    requireCase(count($node->baseline) === count($scenarios), 'node-inventory');
    $php = findTool('PHP_BINARY', 'php') ?? PHP_BINARY;
    $rows = [];
    planner($php, function (Project $project) use ($scenarios, $node, &$rows, &$mutation) {
        foreach (['lekalo/php-test-port.json', PORT, IR_PATH] as $path) {
            requireCase(is_file("$project->root/$path"), 'fixture', $path);
        }
        foreach ($scenarios as $id => $scenario) {
            generateScenario($project, $id);
        }
        testo($project);
        $read = fn($id) => document("$project->root/" . RECORDS . "/$id.json");
        foreach (array_keys($scenarios) as $index => $id) {
            $rows[$id] = compareRecords($node->baseline[$index], $read($id), $scenarios[$id]);
        }
        // A failed bootstrap must never supply an old successful record.
        $project->remove(RECORDS . '/' . HAPPY . '.json');
        liePhpPort($project);
        testo($project, false);
        $mutation = compareRecords($node->mutation, $read(HAPPY), $scenarios[HAPPY], true);
    });
    $result = ['ok' => true, 'gate' => 'php-laravel-parity', 'scenarios' => count($rows)];
    if (isset($argv[2])) {
        $bytes = prettyJson(comparisonEvidence($corpus, $rows, $mutation));
        requireCase(file_put_contents($argv[2], $bytes) === strlen($bytes), 'write-evidence', $argv[2]);
        $result['evidence'] = $argv[2];
    }
    return $result;
});
