<?php
/** Issue #58. Execute generated codecs, parse every PHP file and check the pinned Mago diagnostics. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use function Lekalo\Tests\Host\{findTool, run};

require_once __DIR__ . '/lib/laravel-generation.php';

const PHP_PACKAGE = HOST . '/tests/external/lekalo-php';

function vectors(Project $project, string $corpus, int $minimum): void
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project->root)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    requireCase($files !== [], 'no-generated-files', $corpus);
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        [$exit, $out, $err] = run([$project->php, '-n', '-l', $file], HOST, seconds: 30);
        requireCase($exit === 0, 'parse', [$file, $out, $err]);
    }
    [$exit, $out, $err] = run([$project->php, TYPE_FIXTURES . '/roundtrip-harness.php',
        $project->root, $corpus, PHP_PACKAGE . '/src'], HOST, maxOutputBytes: 32 * 1024 * 1024);
    requireCase($exit === 0, 'harness', [$corpus, substr($err, 0, 4000), substr($out, -1000)]);
    $rows = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
    requireCase(is_array($rows) && count($rows) >= $minimum, 'missing-vectors', $corpus);
    $seen = [];
    foreach ($rows as $row) {
        requireCase($row->ok === true && str_starts_with($row->name, "$corpus.")
            && !isset($seen[$row->name]), 'invalid-vector', $row);
        $seen[$row->name] = true;
    }
}

function edgeCases(Project $project): void
{
    $project->generate('lekalo/types/edge.types.json', 'rt-edge');
    vectors($project, 'edge', 16);
    $amount = $project->read(TYPES . '/edge/amount.php');
    requireCase(preg_match('~^\h*// Description: .+$~m', $amount, $line) === 1
        && !str_contains($line[0], '?>'), 'unsafe-description');

    $map = document("$project->root/" . TYPES . '/types.map.json');
    $reading = array_column($map->types, null, 'semanticId')['edge.reading'];
    $fields = array_column($reading->fields, null, 'name');
    $wrapper = $fields['threshold']->type->wrapper;
    $label = $fields['label']->type->wrapper;
    requireCase($fields['floor']->type->wrapper === $wrapper && str_ends_with($wrapper, 'OptionalNullableAmount')
        && $label !== $wrapper && str_ends_with($label, 'OptionalEnabled'), 'optional-wrappers');
}

function magoIssues(Project $workspace, string $binary, string $operation): array
{
    $args = [$binary, '--workspace', '.', $operation];
    if ($operation === 'lint') {
        array_push($args, '--only', 'strict-types');
    }
    [$exit, $out, $err] = run([...$args, '--reporting-format', 'json', '--reporting-target', 'stdout'],
        $workspace->root, seconds: 300, maxOutputBytes: 64 * 1024 * 1024);
    // Mago 1.0.0 writes no JSON on clean output. Exit 1 can also mean infrastructure failure.
    if ($exit === 0 && trim($out) === '') {
        return [];
    }
    requireCase(in_array($exit, [0, 1], true) && trim($out) !== '', 'mago-run', [$exit, $err]);
    $report = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
    requireCase(is_array($report->issues) && ($exit === 0 || $report->issues !== []), 'mago-report', $err);
    return $report->issues;
}

function primarySpan(object $issue): object
{
    foreach ($issue->annotations as $annotation) {
        if ($annotation->kind === 'Primary') {
            return $annotation->span;
        }
    }
    throw new GateFailure('mago-location', $issue);
}

/** Match the exact published bytes and locations. A changed or additional finding fails the check. */
function checkAnalysis(Project $workspace, array $issues): void
{
    $goldens = TYPE_FIXTURES . '/goldens';
    $hashes = document("$goldens/digests.product-0.9.0.json")->files;
    $expected = document("$goldens/mago-1.0.0.product-0.9.0.json")->findings;
    $actual = [];
    foreach ($issues as $issue) {
        $span = primarySpan($issue);
        $name = str_replace('\\', '/', $span->file_id->name);
        $relative = substr($name, strlen('types/'));
        requireCase(str_starts_with($name, 'types/') && isset($hashes->$relative)
            && digest($workspace->read($name)) === $hashes->$relative, 'mago-source', $name);
        $actual[] = [$relative, $span->start->offset, $issue->level, $issue->code];
    }
    sort($actual);
    requireCase($actual === $expected, 'mago-analysis-drift', $actual);
}

function mago(Project $planner, bool $required): void
{
    $version = document(PHP_PACKAGE . '/mago-toolchain.lock.json')->tool->version;
    $binary = findTool('LEKALO_MAGO', 'mago', $version);
    if ($binary === null) {
        requireCase(!$required, 'mago-missing', 'Set LEKALO_MAGO to the pinned binary');
        echo json_encode(['ok' => true, 'step' => 'mago-lane', 'skipped' => true, 'reason' => 'mago-unavailable',
            'detail' => 'a platform skip never counts as Mago acceptance'], JSON_FLAGS), "\n";
        return;
    }
    $config = file_get_contents(PHP_PACKAGE . '/host-tests/tests/fixtures/mago/toolchain/mago.toml');
    $config = str_replace('paths = ["src"]', 'paths = ["types"]', $config, $changes);
    requireCase($changes === 1 && $version === '1.0.0', 'mago-config');
    project(['mago.toml' => $config], function (Project $work) use ($planner, $binary, $version) {
        copyFixture("$planner->root/" . TYPES, "$work->root/types");
        $lint = magoIssues($work, $binary, 'lint');
        requireCase($lint === [], 'mago-lint', $lint);
        $analysis = magoIssues($work, $binary, 'analyze');
        checkAnalysis($work, $analysis);
        $work->write('types/violating_control.php',
            "<?php\nnamespace Lekalo\\Generated\\Types;\nclass violating_control {\n    public \$untyped;\n}\n");
        $negative = magoIssues($work, $binary, 'lint');
        requireCase(count($negative) === 1 && $negative[0]->code === 'strict-types'
            && str_replace('\\', '/', primarySpan($negative[0])->file_id->name) === 'types/violating_control.php',
            'mago-negative-control', $negative);
        echo json_encode(['ok' => true, 'step' => 'mago-lane', 'tool' => 'mago', 'version' => $version,
            'lintIssues' => 0, 'analyzeIssues' => count($analysis), 'baseline' => '0.9.0',
            'levels' => array_count_values(array_column($analysis, 'level')), 'negativeCaught' => true], JSON_FLAGS), "\n";
    });
}

gate(function () use ($argv) {
    $suite = new Suite();
    project(typeFiles(), function (Project $planner) use ($suite, $argv) {
        $suite->step('planner corpus: every executed wire vector holds', function () use ($planner) {
            $planner->generate(TYPE_INPUT, 'rt-planner');
            vectors($planner, 'planner', 30);
        });
        $edge = typeFiles('edge', TYPE_FIXTURES . '/inputs/ir/edge.ir.json', 'lekalo/types/edge.types.json',
            '.lekalo/cache/ir/edge.json');
        $suite->step('edge corpus: every executed wire vector holds', fn() => project($edge, edgeCases(...)));
        $suite->step('mago lane over the exact generated files',
            fn() => mago($planner, in_array('--require-mago', $argv, true)));
    });
    return $suite->result('php-laravel-type-roundtrip');
});
