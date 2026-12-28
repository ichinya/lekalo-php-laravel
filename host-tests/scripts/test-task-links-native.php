<?php
/** Issue #52. Qualify the live Rust/SQLite and maintained Laravel workers. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use function Lekalo\Tests\Host\{run, sandbox};

require_once __DIR__ . '/lib/laravel-json.php';
require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

const FIXTURE = 'tests/fixtures/task-external-links';
const LEGS = [
    'accepted_before_ack_survives_restart_as_unknown',
    'attempt_bound_survives_restart',
    'interrupted_transaction_recovers_durable_state',
    'synchronized_identity_race_binds_one_task',
];
const GUARANTEES = ['unique-index', 'compare-and-swap', 'local-transaction', 'durable-outbox'];

function syntheticFixtures(): void
{
    $root = HOST . '/' . FIXTURE;
    foreach (['github-issues', 'mock-secondary'] as $provider) {
        $path = "$root/providers/$provider/contract.json";
        requireCase(is_file($path), 'fixture-missing', $provider);
        requireCase(document($path)->evidence->origin === 'synthetic', 'provider-origin', $provider);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if ($file->getExtension() !== 'json' || str_contains("/$relative", '/invalid/')) {
            continue;
        }
        $text = file_get_contents($file->getPathname());
        requireCase(!preg_match('/"origin"\s*:\s*"native"/', $text) || str_contains($text, 'runtime-boundary'),
            'unprovisioned-native-claim', $relative);
    }
}

function qualify(string $database): void
{
    $receiptPath = "$database.qualified.json";
    // Otherwise the runner can reuse the receipt ID from an earlier invocation on this path.
    $runId = getenv('LEKALO_TASKLINKS_NATIVE_RUN_ID') ?: 'run-' . bin2hex(random_bytes(16));
    requireCase(strlen($runId) <= 128, 'native-run-id');
    [$exit, $stdout, $err] = run(['cargo', 'test', '--locked', '-p', 'lekalo-core', '--test', 'core_cwd_suite',
        '--', '--ignored', '--test-threads=1', '--format', 'pretty', '--color', 'never', 'task_links::native_leg::'],
        HOST, seconds: 600, env: array_replace(getenv(), [
            'LEKALO_TASKLINKS_NATIVE_DB' => $database, 'LEKALO_TASKLINKS_NATIVE_RUN_ID' => $runId,
        ]),
        maxOutputBytes: 4 * 1024 * 1024);
    requireCase($exit === 0, 'native-battery-failed', substr($stdout . $err, -1000));
    // The interrupted child can print its own banner inside its parent's line.
    foreach (LEGS as $leg) {
        requireCase(str_contains($stdout, "test task_links::native_leg::native_leg_$leg ..."), 'missing-native-leg', $leg);
    }
    requireCase(preg_match('/test result: ok\. 4 passed; 0 failed/', $stdout) === 1,
        'native-battery-empty', substr($stdout, -400));
    requireCase(is_file($receiptPath), 'native-receipt-missing');
    $receipt = document($receiptPath);
    requireCase($receipt->schemaVersion === 'lekalo/task-links-native-receipt/v0.8.0'
        && $receipt->identity === 'dev.lekalo.task-links-native-receipt@0.8.0'
        && $receipt->executionBoundary === 'same-process-recovery-real-sqlite-process-kill'
        && $receipt->runner === 'cargo-test-lekalo-core-native_leg'
        && $receipt->targetImplementation === 'lekalo-core-bundled-sqlite'
        && $receipt->targetProfile === 'cargo-test'
        && $receipt->runId === $runId,
        'native-receipt');
    $legs = array_map(fn($entry) => is_string($entry) ? $entry : $entry->leg, $receipt->legs);
    sort($legs, SORT_STRING);
    requireCase($legs === LEGS, 'native-receipt-legs', $legs);
    requireCase(is_file($database) && file_get_contents($database, false, null, 0, 16) === "SQLite format 3\0",
        'native-db-header');
    // Read back diagnostics from this run only. The CLI must still execute the actual worker.
    $db = new PDO("sqlite:$database", options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    $rows = $db->query('SELECT leg, execution_boundary, runner, run_id, target_implementation, target_profile
        FROM qualification ORDER BY leg')->fetchAll(PDO::FETCH_ASSOC);
    requireCase(array_column($rows, 'leg') === LEGS, 'native-qualification-legs');
    foreach ($rows as $row) {
        requireCase($row['execution_boundary'] === $receipt->executionBoundary && $row['runner'] === $receipt->runner
            && $row['run_id'] === $receipt->runId && $row['target_implementation'] === $receipt->targetImplementation
            && $row['target_profile'] === $receipt->targetProfile, 'native-qualification-row', $row['leg']);
    }
}

function portability(string $from, string $to, array $args): object
{
    $cli = getenv('LEKALO_BIN') ?: HOST . '/target/debug/lekalo' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    $root = FIXTURE;
    [$exit, $stdout, $err] = run([$cli, '--no-cache', '--json', 'task-links', 'portability',
        "$root/contracts/integration.json", '--project', "$root/project", '--from-profile', "$root/profiles/$from.json",
        '--to-profile', "$root/profiles/$to.json", '--profile', 'permissive', ...$args], HOST, seconds: 180);
    requireCase($exit === 0, 'native-portability', [$to, substr($err, 0, 500)]);
    return json_decode($stdout, false, 512, JSON_THROW_ON_ERROR)->taskLinks;
}

function verifyGuarantees(object $report, ?object $native, string $profile): void
{
    $byFact = array_column($report->targetGuarantees, null, 'fact');
    $supported = $native !== null && $profile === 'laravel';
    foreach (GUARANTEES as $fact) {
        $row = $byFact[$fact] ?? null;
        requireCase($row?->provided === ($supported ? 'supported' : 'unknown'), 'native-target-binding', $fact);
        if ($supported) {
            requireCase($row->evidenceSource === 'native-evidence' && $row->pin === $native->resultDigest
                && $native->profileDigest === $report->toProfile->digest, 'native-result-binding', $fact);
        } elseif ($profile === 'rust-core' && $fact !== 'compare-and-swap') {
            requireCase($row->evidenceSource === 'attachment-declaration', 'native-file-origin-promotion', $fact);
        }
    }
    $refs = $supported ? ['tasklinks.execution.native.ev' . substr($native->resultDigest, 7, 16)] : [];
    requireCase($report->evidenceCoverage->nativeEvidenceIds === $refs, 'native-evidence-coverage', $profile);
}

function maintained(): void
{
    $mock = document(HOST . '/' . FIXTURE . '/evidence/mock-run.json');
    sandbox(['declared-run.json' => rtrim(prettyJson($mock), "\n")], function ($dir) {
        foreach (['rust-core', 'node'] as $profile) {
            $report = portability('rust-core', $profile, ['--evidence', "$dir/declared-run.json"]);
            verifyGuarantees($report, null, $profile);
        }
    }, HOST . '/target');
    foreach (['laravel', 'node'] as $profile) {
        $report = portability('node', $profile, ['--execute-mock', '--execute-native']);
        $native = array_column($report->executionProvenance, null, 'origin')['native'] ?? null;
        requireCase($native?->profileId === 'php-laravel-maintained'
            && preg_match('/^sha256:[0-9a-f]{64}$/D', $native->resultDigest) === 1
            && str_contains($native->implementation, 'laravel-13.33.0-pdo-sqlite'), 'native-execution-provenance');
        foreach (['process-interruption-rollback', 'process-restart-full-context', 'synchronized-competing-workers',
            'acceptance-before-ack-no-resend', 'durable-attempt-bound'] as $obligation) {
            requireCase(in_array($obligation, $native->assertions, true), 'native-assertion-missing', $obligation);
        }
        verifyGuarantees($report, $native, $profile);
    }
}

gate(function () {
    syntheticFixtures();
    $provisioned = getenv('LEKALO_TASKLINKS_NATIVE') === '1';
    if ($provisioned) {
        $db = getenv('LEKALO_TASKLINKS_NATIVE_DB');
        requireCase(is_string($db) && $db !== '', 'native-db-unprovisioned');
        if (!str_starts_with($db, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~', $db)) {
            $db = realpath(HOST) . '/' . $db;
        }
        qualify($db);
        maintained();
    }
    return ['ok' => true, 'gate' => 'task-links-native',
        'nativeLeg' => $provisioned ? 'maintained-port-process-battery-executed' : 'pending-provisioning',
        'note' => $provisioned
            ? 'Rust SQLite and maintained Laravel 13.33.0/PDO SQLite executed: synchronized identity/lease/version races, ungraceful transaction and ack-window termination, full-context restart, durable retries; only the actual maintained profile earns native rows'
            : 'mock evidence never satisfies the durable/race assertions; native coverage stays unclaimed until the qualified environment runs this gate with LEKALO_TASKLINKS_NATIVE=1'];
});
