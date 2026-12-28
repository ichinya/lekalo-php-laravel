<?php
/** Issue #57. Compare the Rust planner, published PHP artifacts and PostgreSQL execution. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\run;

require_once __DIR__ . '/lib/laravel-generation.php';
require_once __DIR__ . '/lib/laravel-postgres.php';

const MIGRATIONS = HOST . '/tests/fixtures/laravel-migrations';
const INPUT = '.lekalo/ir/planner.migration-input.json';
const LEDGER = '.lekalo/generated/php-laravel/php-laravel/migrations/ledger.json';
const GOLDENS = [
    'additive' => 'additive',
    'destructive' => 'destructive-confirmed',
    'backfill' => 'backfill-confirmed',
    'rename' => 'rename-confirmed',
    'column-rename' => 'column-rename-confirmed',
];

function golden(string $name): string
{
    return file_get_contents(MIGRATIONS . '/golden/' . GOLDENS[$name] . '.json');
}

function storage(string $name, bool $history = false, ?string $confirm = null, ?string $refusal = null): object
{
    $cli = getenv('LEKALO_BIN') ?: HOST . '/target/debug/lekalo' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    $inputs = realpath(MIGRATIONS . '/inputs');
    $args = [$cli, 'storage', 'laravel-plan', "$inputs/base.json", "$inputs/candidate-$name.json",
        '--profile', "$inputs/profile-base.json", '--json'];
    if ($history) {
        array_push($args, '--history', "$inputs/$name-history.json");
    }
    if ($confirm !== null) {
        array_push($args, '--confirm', $confirm);
    }
    [$exit, $out, $err] = run($args, MIGRATIONS);
    if ($refusal === null) {
        requireCase($exit === 0 && trim($out) === trim(golden($name)), 'golden', [$name, $exit, substr($err, 0, 500)]);
    }
    $result = json_decode(trim($out) === '' ? $err : $out, false, 512, JSON_THROW_ON_ERROR);
    if ($refusal !== null) {
        requireCase($exit > 0 && $result->diagnostics[0]->data->detail === $refusal, 'storage-refusal', [$name, $result]);
    }
    return $result;
}

function pipeline(): void
{
    $id = fn($name) => json_decode(golden($name), false, 512, JSON_THROW_ON_ERROR)->planId;
    storage('additive');
    storage('destructive', confirm: $id('destructive'));
    storage('backfill', confirm: $id('backfill'));
    storage('column-rename', true, $id('column-rename'));

    $blocked = storage('destructive', refusal: 'destructive-or-backfill-steps');
    requireCase($blocked->status === 'denied' && $blocked->diagnostics[0]->data->planId === $id('destructive'), 'blocked-plan');
    storage('destructive', false, 'sha256:' . str_repeat('0', 64), 'plan-id-mismatch');
    storage('rename', false, $id('rename'), 'plan-id-mismatch');
    $rename = storage('rename', true, $id('rename'));
    $kinds = array_column($rename->operations, 'kind');
    requireCase(in_array('rename_table', $kinds, true) && !array_intersect(['drop_table', 'create_table'], $kinds), 'rename-table');

    $column = storage('column-rename', true, $id('column-rename'));
    $ops = array_column($column->operations, null, 'kind');
    $swap = $ops['rename_column'] ?? null;
    requireCase($swap !== null && $swap->statement === 'ALTER TABLE "task" RENAME COLUMN "title" TO "summary";'
        && $swap->inverse === 'ALTER TABLE "task" RENAME COLUMN "summary" TO "title";'
        && $swap->rollback === 'reversible' && !isset($ops['drop_column']) && !isset($ops['add_column']), 'rename-column');
    storage('column-rename', refusal: 'backfill-literal');
}

/** Keep the file-based adapter transport exercised independently from the stdin suites. */
function migrationCall(Project $project, string $id, ?string $plan = null, bool $blocked = false): ?object
{
    $clean = $id === '2';
    $request = ['protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'operation' => $clean ? 'plan-clean' : 'generate', 'request_id' => 'req-' . str_repeat($id, 64), 'project_root' => '.'];
    if (!$clean) {
        $request += ['target' => 'php-laravel', 'profile' => 'default', 'ir_path' => INPUT, 'dry_run' => $plan === null];
    }
    if ($plan !== null) {
        $request['plan_id'] = $plan;
    }
    $project->write('request.json', json_encode($request, JSON_FLAGS));
    [$exit, $out, $err] = run([getenv('PHP_BINARY') ?: 'php', '-n', DIRECTORY . '/adapter.php',
        '--lekalo-request-file', "$project->root/request.json"], $project->root);
    if ($blocked) {
        requireCase($exit > 0 && trim($out) === '' && json_decode($err, false, 512, JSON_THROW_ON_ERROR)->diagnostic === 'input-gated'
            && !file_exists("$project->root/.lekalo/generated"), 'blocked-writes', [$exit, $out, $err]);
        return null;
    }
    requireCase($exit === 0, 'adapter-exit', [$exit, $err]);
    $reply = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
    requireCase($reply->status === 'ok', 'adapter-refusal', $reply);
    return $reply;
}

function migrationPath(object $plan): string
{
    $paths = array_filter(array_column($plan->writes, 'path'), fn($name) => str_ends_with($name, '.php'));
    requireCase(count($paths) === 1, 'migration-count', $paths);
    return reset($paths);
}

function publish(Project $project, string $id): object
{
    $dry = migrationCall($project, $id);
    $apply = migrationCall($project, $id, $dry->evidence->plan_id);
    requireCase(canonical($dry->writes) === canonical($apply->writes), 'apply-echo');
    return $apply;
}

function ledger(Project $project): void
{
    $first = migrationCall($project, '0');
    $writes = array_column($first->writes, null, 'path');
    $path = migrationPath($first);
    requireCase(count($first->writes) === 2 && isset($writes[LEDGER]), 'planned-artifacts');
    $again = migrationCall($project, '0');
    requireCase(canonical($first->writes) === canonical($again->writes)
        && $first->evidence->plan_id === $again->evidence->plan_id, 'determinism');
    migrationCall($project, '0', $first->evidence->plan_id);
    foreach ($writes as $file => $entry) {
        requireCase(digest($project->read($file)) === $entry->sha256, 'artifact-hash', $file);
    }
    $source = $project->read($path);
    requireCase(str_contains($source, "DB::statement('CREATE EXTENSION") && str_contains($source, 'public function down(): void'), 'migration-surface');
    $published = document("$project->root/" . LEDGER)->migrations;
    requireCase(count($published) === 1 && $published[0]->digest === $writes[$path]->sha256
        && $published[0]->planId === document("$project->root/" . INPUT)->planId, 'ledger-entry');

    $project->write(INPUT, golden('destructive'));
    $second = migrationCall($project, '3');
    requireCase(array_column($second->writes, 'action', 'path')[LEDGER] === 'replace', 'ledger-append');
    migrationCall($project, '3', $second->evidence->plan_id);
    $appended = document("$project->root/" . LEDGER)->migrations;
    requireCase(count($appended) === 2 && $appended[0]->ordinal < $appended[1]->ordinal
        && canonical($appended[0]) === canonical($published[0]), 'ledger-prefix');

    $project->write(INPUT, golden('additive'));
    $before = $project->read(LEDGER);
    publish($project, '4');
    requireCase($before === $project->read(LEDGER) && $source === $project->read($path), 'ledger-regenerated');
}

function syntax(Project $project, string $name): void
{
    $path = migrationPath(publish($project, '5'));
    [$exit, $out, $err] = run([getenv('PHP_BINARY') ?: 'php', '-l', "$project->root/$path"], HOST);
    requireCase($exit === 0, 'php-lint', [$name, $out, $err]);
    if (in_array($name, ['backfill', 'column-rename'], true)) {
        requireCase(str_contains($project->read($path),
            "throw new \\RuntimeException('lekalo: rollback is not safe for this migration');"), 'unsafe-rollback', $name);
    }
}

function artifacts(Project $project): void
{
    ledger($project);
    foreach (GOLDENS as $name => $file) {
        project([INPUT => golden($name)], fn($p) => syntax($p, $name));
    }
    $blocked = json_decode(golden('additive'), false, 512, JSON_THROW_ON_ERROR);
    $blocked->effectiveStatus = 'blocked';
    project([INPUT => canonical($blocked)], fn($p) => migrationCall($p, '1', blocked: true));
    foreach (migrationCall($project, '2')->writes as $write) {
        requireCase($write->action !== 'delete' || !str_contains($write->path, '/migrations/'), 'clean-published', $write);
    }
}

gate(function (): array {
    pipeline();
    project([INPUT => golden('additive')], artifacts(...));
    $executed = postgresChecks();
    return ['ok' => true, 'gate' => 'php-laravel-migrations', 'pipelineChecks' => 7, 'adapterChecks' => 12,
        'postgresExecuted' => $executed, 'postgresSkipped' => !$executed];
});
