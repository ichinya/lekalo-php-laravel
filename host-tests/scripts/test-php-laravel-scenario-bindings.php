<?php
/** Issue #56. Scaffold ownership and checked native scenario bindings. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-generation.php';

const SCENARIO_ID = 'planner.scenario.focus_happy';
const SCAFFOLDED = 'lekalo/scenarios/planner.scenario.scaffolded.json';
const CHECKED = 'lekalo/scenarios/planner.scenario.checked.json';
const SUPPORT = 'src/generated/php-laravel/scenario-tests';
const SCAFFOLD = 'tests/lekalo/scenario-tests';
const TEST_FILE = SCAFFOLD . '/planner/' . SCENARIO_ID . '.test.php';
const MARKER = SCAFFOLD . '/planner/' . SCENARIO_ID . '.test.map.json';
const INDEX = '.lekalo/import/observed/index.json';

function scenario(Project $project, string $input, ?string $evidence = null, bool $native = true): void
{
    $doc = document(HOST . '/tests/fixtures/orchestration/project/lekalo/scenarios/' . SCENARIO_ID . '.json');
    $binding = ['backend' => $native ? 'native' : 'fixture', 'runner' => 'laratesto'];
    if ($native) {
        $binding += ['runnerVersion' => 'bundled-toolchain', 'capabilities' => [],
            'capabilityDigest' => 'sha256:' . str_repeat('0', 64)];
    }
    $binding += ['capabilities' => [], 'mode' => $input === SCAFFOLDED ? 'scaffolded' : 'checked', 'test' => SCENARIO_ID];
    if ($evidence !== null) {
        $binding['evidenceDigest'] = $evidence;
    }
    $doc->bindings = [$binding];
    $project->write($input, prettyJson($doc));
}

function checkWrites(object $plan, array $extra = []): void
{
    $expected = [SUPPORT . '/port.php', SUPPORT . '/scenario-reporter.php', SUPPORT . '/scenario-test-kit.php', ...$extra];
    $paths = array_column($plan->writes, 'path');
    sort($expected);
    sort($paths);
    requireCase(count($plan->writes) === count($expected) && $expected === $paths, 'scenario-write-paths', $paths);
}

function scaffolded(Suite $suite, Project $project): void
{
    $suite->step('a scaffolded binding emits once into the user-owned scaffold scope', function () use ($project) {
        scenario($project, SCAFFOLDED);
        [$dry] = $project->generate(SCAFFOLDED, 'scaffold-first');
        checkWrites($dry, [MARKER, TEST_FILE]);
        $source = $project->read(TEST_FILE);
        requireCase(str_contains($source, '// lekalo:' . SCENARIO_ID), 'missing-claim');
        requireCase(str_contains($source, 'dirname(__DIR__, 4)'), 'support-directory');
    });

    $suite->step('regeneration never rewrites the user-owned scaffolded test', function () use ($project) {
        $edited = "// user edit — the scaffold is mine now\n" . $project->read(TEST_FILE);
        $project->write(TEST_FILE, $edited);
        [$dry] = $project->generate(SCAFFOLDED, 'scaffold-regen');
        requireCase(!in_array(TEST_FILE, array_column($dry->writes, 'path'), true), 'overwrite-test', $dry->writes);
        $findings = $project->findings('verify', SCAFFOLDED, 'verify-scaffold-edited');
        foreach ($findings as $finding) {
            requireCase($finding->path !== TEST_FILE || $finding->code !== 'scenario.drift', 'user-edit-drift', $finding);
        }
        requireCase($project->read(TEST_FILE) === $edited, 'lost-edit');
    });

    $suite->step('a removed scaffolded test is a finding, never a silent recreate', function () use ($project) {
        $project->remove(TEST_FILE);
        [$dry] = $project->generate(SCAFFOLDED, 'scaffold-removed');
        requireCase(!in_array(TEST_FILE, array_column($dry->writes, 'path'), true), 'recreated-test', $dry->writes);
        $findings = $project->findings('verify', SCAFFOLDED, 'verify-scaffold-gone');
        requireCase((bool) array_filter($findings, fn($f) => $f->path === TEST_FILE && $f->code === 'scenario.scaffold-missing'),
            'missing-scaffold-finding', $findings);
    });

    $suite->step('the clean wire can only ever delete inside the generated home', function () use ($project) {
        $plan = $project->call(request('plan-clean', 'plan-clean-scaffold'));
        foreach ($plan->writes as $entry) {
            requireCase($entry->action === 'delete' && str_starts_with($entry->path, '.lekalo/generated/')
                && !str_starts_with($entry->path, SCAFFOLD . '/') && !str_starts_with($entry->path, SUPPORT . '/'),
                'unsafe-delete', $entry);
        }
        $project->call(request('clean', 'clean-scaffold') + ['plan_id' => $plan->evidence->plan_id]);
        requireCase(is_file("$project->root/" . MARKER), 'marker-deleted');
    });
}

function checked(Suite $suite, Project $project): void
{
    $suite->step('a checked binding emits no test file — only the shared support', function () use ($project) {
        scenario($project, CHECKED);
        [$dry] = $project->generate(CHECKED, 'checked-first');
        checkWrites($dry);
    });

    $claim = '#lekalo:' . SCENARIO_ID;
    $fingerprint = 'sha256:' . str_repeat('a', 64);
    $scanned = ['id' => 'tests/feature/focus_checked_test.php' . $claim, 'symbol' => 'Tests\Feature\FocusCheckedTest',
        'path' => 'tests/feature/focus_checked_test.php', 'fingerprint' => $fingerprint, 'state' => 'scanned'];
    $ambiguous = [
        ['id' => 'tests/a_test.php' . $claim, 'symbol' => 'A', 'fingerprint' => null],
        ['id' => 'tests/b_test.php' . $claim, 'symbol' => 'B', 'fingerprint' => null],
    ];
    $stale = ['id' => 'tests/focus_checked_test.php' . $claim, 'symbol' => 'FocusCheckedTest', 'fingerprint' => $fingerprint];

    // An absent index and an empty index have different meanings. Preserve this order.
    $cases = [
        'an absent observed index is legal silence for the checked join' => ['no-index', null, null],
        'an empty index reports the checked binding missing' => ['empty-index', [], ['missing', 'no-scanned-test']],
        'a scanned claim joins the checked binding with no finding' => ['claimed', [$scanned], null],
        'two claims of the same id are ambiguous' => ['ambiguous', $ambiguous, ['ambiguous', 'claimed-by-2-tests']],
        'a stale evidence digest is a mismatch finding' => ['stale', [$stale], ['mismatch', 'stale-evidence-digest']],
        'a non-native checked binding never joins the observed index' => ['fake', [], null],
    ];
    foreach ($cases as $name => [$seed, $claims, $expected]) {
        $suite->step($name, function () use ($project, $seed, $claims, $expected) {
            if ($seed === 'stale') {
                scenario($project, CHECKED, 'sha256:' . str_repeat('f', 64));
            } elseif ($seed === 'fake') {
                scenario($project, CHECKED, native: false);
            }
            if ($claims !== null) {
                $project->write(INDEX, prettyJson(['schema_version' => 'lekalo/observed-index/v0.2.16', 'test_bindings' => $claims]));
            }
            $findings = $project->findings('verify', CHECKED, "verify-checked-$seed");
            $issues = array_filter($findings, fn($f) => str_starts_with($f->code, 'scenario.binding-'));
            if ($expected === null) {
                requireCase($issues === [], 'unexpected-binding-finding', $issues);
            } else {
                [$code, $detail] = $expected;
                requireCase((bool) array_filter($issues, fn($f) => $f->code === "scenario.binding-$code" && $f->detail === $detail),
                    $detail, $findings);
            }
        });
    }
}

gate(function (): array {
    $suite = new Suite();
    $files = [
        'lekalo/php-test-port.json' => file_get_contents(HOST . '/tests/fixtures/php-laravel/planner/lekalo/php-test-port.json'),
        IR_PATH => file_get_contents(MINIMAL_IR),
    ];
    project($files, fn($p) => scaffolded($suite, $p));
    project($files, fn($p) => checked($suite, $p));
    return $suite->result('php-laravel-scenario-bindings');
});
