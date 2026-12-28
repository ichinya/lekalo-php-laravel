<?php
/** Issue #61. Plan Composer gates with all process-launch functions disabled in the driver. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\{findTool, run, sandbox};

require_once __DIR__ . '/lib/laravel-native-plan.php';

const POLICY = HOST . '/tests/external/lekalo-php-laravel/composer-gates-policy.json';
const OVERLAY = HOST . '/tests/fixtures/php-laravel/native-gates';
const REQUEST = 'lekalo-native-request.json';
const DISABLED = 'disable_functions=proc_open,exec,shell_exec,system,passthru,popen,proc_close,proc_get_status,proc_terminate,pcntl_exec';

function step(string $label): void
{
    echo json_encode(['ok' => true, 'step' => $label], JSON_FLAGS), "\n";
}

function overlay(string $php, callable $work): mixed
{
    return sandbox([], function (string $sandbox) use ($php, $work) {
        $root = realpath($sandbox);
        copyFixture(PLANNER, $root, skipVendor: true);
        copyFixture(OVERLAY, $root);
        return $work(new Project($root, $php));
    });
}

function driver(Project $project, string $operation, string $file = '', string ...$extra): object
{
    $command = [$project->php, '-n', '-d', DISABLED, __DIR__ . '/lib/laravel-native-driver.php',
        $operation, $project->root, $file, ...$extra];
    [$exit, $out, $err] = run($command, HOST, maxOutputBytes: 64 * 1024 * 1024);
    requireCase($exit === 0, 'driver-failed', [$operation, $exit, substr($err, 0, 500)]);
    return json_decode(trim($out), false, 512, JSON_THROW_ON_ERROR);
}

function plan(Project $project, bool $changed = true, bool $wrongPolicy = false): object
{
    $manifest = digest($project->read('composer.json'));
    $policy = document(POLICY)->policy_digest;
    $files = $changed ? [['path' => 'app/application.php', 'change' => 'modified']] : [];
    $request = ['protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'operation' => 'plan-native', 'request_id' => 'req-' . str_repeat('1', 64), 'project_root' => '.',
        'native_request' => [
            'changes' => ['files' => $files, 'symbols' => []],
            'scan_ref' => ['digest' => $manifest],
            'execution_policy_ref' => ['digest' => $wrongPolicy ? 'sha256:' . str_repeat('f', 64) : $policy],
            'input_manifest_digest' => $manifest, 'tool_catalog_digest' => $policy, 'capability_snapshot_digest' => $manifest,
        ],
    ];
    $project->write(REQUEST, json_encode($request, JSON_FLAGS));
    return driver($project, 'plan', "$project->root/" . REQUEST);
}

function checkGates(object $plan, array $mandatory): array
{
    $commands = array_column($plan->commands, null, 'gate_id');
    requireCase(!array_diff($mandatory, array_keys($commands)), 'gate-coverage', array_keys($commands));
    requireCase(!isset($commands['scenario-tests']) && !isset($commands['legacy-tests']), 'double-run');
    $counts = array_count_values(array_merge(...array_column($plan->commands, 'covers_suite_ids')));
    foreach (['laravel', 'legacy-suite'] as $suite) {
        requireCase(($counts[$suite] ?? 0) === 1, 'suite-coverage', [$suite, $counts]);
    }
    return $commands;
}

function targeted(Project $project, NativePlan $validator): object
{
    $outcome = plan($project);
    requireCase($outcome->envelope->status === 'ok' && $outcome->plan?->kind === 'native-plan', 'planner-envelope', $outcome->envelope);
    $plan = $outcome->plan;
    $summary = $outcome->envelope->result->native_plan;
    requireCase($summary->digest === $plan->plan_digest, 'summary-digest');
    $commands = checkGates($plan, ['application-boot', 'testo-full', 'mago-format', 'mago-lint']);
    requireCase($plan->selection->mode === 'targeted' && !array_diff(['planner', 'legacy'], $plan->selection->modules),
        'module-join', $plan->selection);
    requireCase(!$commands['mago-format']->required && $commands['mago-lint']->required && $commands['application-boot']->required,
        'required-flags');
    step('targeted planner change keeps the mandatory cross-module gate and runs both suites exactly once');
    $validator->check($plan);
    requireCase($summary->commands === count($plan->commands) && $summary->packages === count($plan->workspace->packages),
        'summary-shape');
    step('the v0.4.0 planner fields, package references and plan digest agree');
    return $plan;
}

function refusals(string $php): void
{
    overlay($php, function (Project $project) {
        $manifest = document("$project->root/composer.json");
        $manifest->description = 'tampered (issue #61 canary)';
        $project->write('composer.json', prettyJson($manifest, 4));
        $stale = plan($project);
        requireCase($stale->envelope->status === 'error' && $stale->envelope->error->message === 'manifest-digest-drift'
            && $stale->plan === null, 'stale-manifest', $stale->envelope);
    });
    step('stale manifest custody refuses with the bounded drift token and zero spawns (launch-disabled interpreter)');
    $wrong = overlay($php, fn($p) => plan($p, wrongPolicy: true));
    requireCase($wrong->envelope->status === 'error' && $wrong->envelope->error->code === 'execution-policy-mismatch'
        && $wrong->plan === null, 'policy-mismatch', $wrong->envelope);
    $absent = overlay($php, function (Project $project) {
        $project->remove('.lekalo/import/native-selection.json');
        return plan($project);
    });
    requireCase($absent->envelope->status === 'error' && $absent->envelope->error->code === 'selection-manifest-absent'
        && $absent->plan === null, 'selection-absent', $absent->envelope);
    step('wrong policy custody and an absent selection document refuse before any planning');
    $probes = overlay($php, fn($p) => driver($p, 'policy-probes', POLICY));
    requireCase($probes->ok === true, 'policy-probes', $probes->failures);
    step('confirmation custody drift and argv mismatch are verified, never copied');
    $empty = overlay($php, fn($p) => plan($p, false));
    requireCase($empty->envelope->status === 'ok' && $empty->plan->commands === []
        && $empty->plan->run_eligibility->state === 'blocked'
        && $empty->plan->selection->mandatory_gate_ids === [], 'empty-selection', $empty);
    step('an empty selection answers a blocked plan with no claimed coverage');
}

function rustReceipt(string $php, object $plan): void
{
    $binary = getenv('LEKALO_BIN') ?: HOST . '/target/debug/lekalo' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    $path = realpath($binary);
    if ($path === false || !is_file($path)) {
        echo json_encode(['ok' => true, 'step' => 'rust-core-leg', 'skipped' => true, 'reason' => 'lekalo-binary-not-built',
            'evidence' => 'set LEKALO_BIN or build the workspace to run the Rust acceptance leg'], JSON_FLAGS), "\n";
        return;
    }
    $binary = realpath(dirname($binary)) . '/' . basename($binary);
    overlay($php, function (Project $project) use ($binary, $plan) {
        $project->write('plans/plan.json', prettyJson($plan));
        [$exit, $out, $err] = run([$binary, '--json', 'native', 'run', 'plans/plan.json'], $project->root);
        requireCase($exit === 0, 'rust-native-run', substr($err, 0, 400));
        $receipt = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
        requireCase($receipt->kind === 'native-run-result' && $receipt->outcome === 'unsupported'
            && $receipt->verdict === 'blocked', 'rust-receipt', $receipt);
    });
    step('the Rust core validates the plan and answers the honest plan-only refusal');
}

gate(function (): array {
    $php = findTool('LEKALO_PHP', 'php');
    requireCase($php !== null, 'php-missing');
    $decoder = overlay($php, fn($p) => driver($p, 'decoder'));
    requireCase($decoder->ok === true, 'decoder-probes', $decoder->failures);
    step('hostile composer decoder refusals hold (interpolation, dispatch, install, network, cycles)');
    $validator = new NativePlan();
    $plan = overlay($php, function (Project $project) use ($validator, $php) {
        $plan = targeted($project, $validator);
        refusals($php);
        $full = driver($project, 'fallback', POLICY, "$project->root/" . REQUEST);
        requireCase($full->ok === true, 'fallback-refused', $full);
        checkGates($full->plan, ['application-boot', 'mago-analyze', 'mago-lint', 'testo-full', 'migration-static']);
        requireCase($full->plan->selection->mode === 'release-full'
            && $full->plan->selection->fallback_rule_ref === 'sha256:' . str_repeat('7', 64), 'fallback-rule');
        $validator->check($full->plan);
        step('the explicit release-full fallback enumerates the full confirmed inventory with its rule digest recorded');
        return $plan;
    });
    rustReceipt($php, $plan);
    echo json_encode(['ok' => true, 'step' => 'runtime-qualification-leg', 'skipped' => true,
        'reason' => 'pending-runtime-qualification',
        'evidence' => 'execution is proven by the Rust runner battery; confined PHP runtime provisioning stays operator/CI custody',
    ], JSON_FLAGS), "\n";
    return ['ok' => true, 'gate' => 'php-laravel-native-gates', 'planDigest' => $plan->plan_digest, 'commands' => count($plan->commands)];
});
