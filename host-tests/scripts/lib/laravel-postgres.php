<?php
/** PostgreSQL execution for the Laravel migration suite. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use RuntimeException;
use function Lekalo\Tests\Host\run;

final class Postgres
{
    private const IMAGE = 'postgres:16-alpine@sha256:0cefaabd882e42bcb2a2f3dc56d3ce4770560ba62fd7f197f1a2e008fd5731ab';
    private ?string $container = null;
    private array $connection = [];
    private string $database = 'lekalo';
    private array $schemas = [];

    public function connect(): bool
    {
        $host = getenv('LEKALO_MIGRATIONS_PGHOST');
        if ($host !== false && $host !== '') {
            $this->database = getenv('LEKALO_MIGRATIONS_PGDATABASE') ?: 'lekalo';
            $this->connection = ['-h', $host, '-p', getenv('LEKALO_MIGRATIONS_PGPORT') ?: '5432',
                '-U', getenv('LEKALO_MIGRATIONS_PGUSER') ?: 'postgres'];
            $probe = ['pg_isready', ...$this->connection, '-d', $this->database];
        } else {
            try {
                // The pinned Alpine image needs a Linux daemon, including on Windows hosts.
                [$exit, $out] = run(['docker', 'info', '--format', '{{.OSType}}'], HOST, seconds: 30);
            } catch (RuntimeException) {
                return false;
            }
            if ($exit !== 0 || trim($out) !== 'linux') {
                return false;
            }
            $name = 'lekalo-issue57-' . bin2hex(random_bytes(10));
            [$exit, , $error] = run(['docker', 'run', '--rm', '-d', '--network', 'none', '--name', $name,
                '-e', 'POSTGRES_HOST_AUTH_METHOD=trust', '-e', 'POSTGRES_DB=lekalo', self::IMAGE], HOST, seconds: 240);
            requireCase($exit === 0, 'db:docker-start', $error);
            $this->container = $name;
            $this->connection = ['-U', 'postgres'];
            $probe = ['docker', 'exec', $name, 'pg_isready', '-h', '127.0.0.1', ...$this->connection];
        }
        for ($i = 0; $i < 120; ++$i) {
            [$exit, $out] = run($probe, HOST, seconds: 15);
            if ($exit === 0 && ($this->container === null || str_contains($out, 'accepting connections'))) {
                return true;
            }
            requireCase(in_array($exit, [1, 2], true), 'db:probe', $exit);
            usleep(500000);
        }
        throw new GateFailure('db:service-execution', 'PostgreSQL never became ready');
    }

    public function sql(string $sql, ?string $schema = null, ?string $database = null, bool $expectDuplicate = false): string
    {
        $env = getenv();
        unset($env['PGOPTIONS']);
        $prefix = [];
        if ($this->container === null) {
            $env['PGPASSWORD'] = getenv('LEKALO_MIGRATIONS_PGPASSWORD') ?: '';
            if ($schema !== null) {
                $env['PGOPTIONS'] = "-c search_path=$schema";
            }
        } else {
            $prefix = ['docker', 'exec'];
            if ($schema !== null) {
                array_push($prefix, '-e', "PGOPTIONS=-c search_path=$schema");
            }
            $prefix[] = $this->container;
        }
        $command = [...$prefix, 'psql', '-X', ...$this->connection, '-d', $database ?? $this->database,
            '-t', '-v', 'ON_ERROR_STOP=1', '-v', 'VERBOSITY=verbose', '-c', $sql];
        [$exit, $out, $err] = run($command, HOST, seconds: 60, env: $env);
        if ($expectDuplicate) {
            requireCase($exit > 0 && str_contains($err, '23505') && str_contains($err, 'uq_task_one_focus_per_user'),
                'db:one-focus-second-row-refused', [$exit, $err]);
        } else {
            requireCase($exit === 0, 'db:service-execution', [$exit, $err]);
        }
        return trim($out);
    }

    public function schema(string $name, callable $work): void
    {
        // A pre-existing schema is never reused or dropped, even on a shared service.
        $schema = 't_' . str_replace('-', '_', $name) . '_' . bin2hex(random_bytes(8));
        $this->sql("CREATE SCHEMA $schema;");
        $this->schemas[] = $schema;
        $query = fn(string $sql, bool $duplicate = false) => $this->sql($sql, $schema, expectDuplicate: $duplicate);
        foreach (document(HOST . '/tests/fixtures/storage-engine/derived/postgres-ddl.json')->statements as $entry) {
            $query($entry->statement);
        }
        $work($query, $schema);
    }

    public function close(): void
    {
        if ($this->container !== null) {
            [$exit, , $err] = run(['docker', 'rm', '-f', $this->container], HOST, seconds: 60);
            requireCase($exit === 0, 'db:docker-cleanup', $err);
        } elseif ($this->schemas !== []) {
            $this->sql('DROP SCHEMA ' . implode(', ', array_reverse($this->schemas)) . ' CASCADE;');
        }
    }
}

function transition(string $name, callable $sql, string $schema): void
{
    if ($name === 'rename' || $name === 'column-rename') {
        $sql("INSERT INTO task (id, title, status, minutes, row_etag, tenant_id, created_at, updated_at) "
            . "VALUES (gen_random_uuid(), 'sentinel', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), now(), now());");
    }
    if ($name === 'rename') {
        $sql('INSERT INTO focus_session (id, minutes, started_at, focus_task_id) '
            . 'SELECT gen_random_uuid(), 25, now(), id FROM task LIMIT 1;');
    }
    $operations = json_decode(golden($name), false, 512, JSON_THROW_ON_ERROR)->operations;
    usort($operations, fn($a, $b) => $a->ordinal <=> $b->ordinal);
    foreach ($operations as $operation) {
        $sql($operation->statement);
    }
    if ($name === 'rename') {
        requireCase($sql('SELECT count(*) FROM session;') === '1', 'db:rename-preserves-rows');
    }
    if ($name === 'column-rename') {
        $sql("INSERT INTO task (id, summary, status, minutes, row_etag, tenant_id, created_at, updated_at) "
            . "VALUES (gen_random_uuid(), 'renamed', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), now(), now());");
        requireCase($sql("SELECT count(*) FROM information_schema.columns WHERE table_schema = '$schema' "
            . "AND table_name = 'task' AND column_name = 'summary' AND is_nullable = 'NO';") === '1', 'db:column-rename-applied');
        requireCase($sql("SELECT count(*) FROM task WHERE summary = 'sentinel';") === '1', 'db:column-rename-preserves-rows');
    }
}

function reversible(): string
{
    $input = json_decode(golden('additive'), false, 512, JSON_THROW_ON_ERROR);
    $input->gated = $input->backfillGated = false;
    $input->effectiveStatus = 'ready';
    $input->operations = [
        (object) ['kind' => 'add_index', 'ordinal' => 1, 'risk' => 'none', 'rollback' => 'reversible',
            'statement' => 'CREATE INDEX "idx_task_note" ON "task" ("note");', 'inverse' => 'DROP INDEX "idx_task_note";'],
        (object) ['kind' => 'set_column_null', 'ordinal' => 2, 'risk' => 'none', 'rollback' => 'reversible',
            'statement' => 'ALTER TABLE "task" ALTER COLUMN "title" DROP NOT NULL;',
            'inverse' => 'ALTER TABLE "task" ALTER COLUMN "title" SET NOT NULL;'],
        (object) ['kind' => 'rename_column', 'ordinal' => 3, 'risk' => 'destructive', 'rollback' => 'reversible',
            'statement' => 'ALTER TABLE "task" RENAME COLUMN "note" TO "description";',
            'inverse' => 'ALTER TABLE "task" RENAME COLUMN "description" TO "note";'],
    ];
    return canonical($input);
}

function statements(string $body): array
{
    $pattern = <<<'PATTERN'
    ~DB::statement\('((?:[^'\\]|\\.)*)'\);~
    PATTERN;
    preg_match_all($pattern, $body, $matches);
    return array_map(fn($sql) => str_replace(["\\'", "\\\\"], ["'", "\\"], $sql), $matches[1]);
}

function rollback(callable $sql, string $schema): void
{
    $input = reversible();
    $emitted = project([INPUT => $input], fn($p) => $p->read(migrationPath(publish($p, '6'))));
    $parts = explode('public function down(): void', $emitted);
    requireCase(count($parts) === 2 && !str_contains($parts[1], 'RuntimeException'), 'db:down-reversible');
    $up = statements($parts[0]);
    $down = statements($parts[1]);
    $operations = json_decode($input, false, 512, JSON_THROW_ON_ERROR)->operations;
    requireCase($up === array_column($operations, 'statement') && $down === array_reverse(array_column($operations, 'inverse')),
        'db:down-order', [$up, $down]);
    foreach ($up as $query) {
        $sql($query);
    }
    $columns = "SELECT count(*) FROM information_schema.columns WHERE table_schema = '$schema' AND table_name = 'task' AND column_name = ";
    requireCase($sql($columns . "'description';") === '1', 'db:up-applied');
    foreach ($down as $query) {
        $sql($query);
    }
    requireCase($sql($columns . "'note';") === '1', 'db:down-restores-column');
    requireCase($sql($columns . "'title' AND is_nullable = 'NO';") === '1', 'db:down-restores-not-null');
    requireCase($sql("SELECT count(*) FROM pg_indexes WHERE schemaname = '$schema' AND indexname = 'idx_task_note';") === '0',
        'db:down-drops-index');
}

function oneFocus(callable $sql): void
{
    $sql('ALTER TABLE task ADD COLUMN user_id uuid NOT NULL DEFAULT gen_random_uuid(), ADD COLUMN focused_at timestamptz;');
    $sql('CREATE UNIQUE INDEX uq_task_one_focus_per_user ON task (user_id) WHERE focused_at IS NOT NULL;');
    $insert = 'INSERT INTO task (id, title, status, minutes, row_etag, tenant_id, user_id, focused_at, created_at, updated_at) ';
    $sql($insert . "VALUES (gen_random_uuid(), 'a', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), gen_random_uuid(), now(), now(), now());");
    $sql($insert . "SELECT gen_random_uuid(), 'b', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), user_id, now(), now(), now() FROM task LIMIT 1;", true);
    $sql($insert . "VALUES (gen_random_uuid(), 'c', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), gen_random_uuid(), now(), now(), now());");
    $sql('INSERT INTO task (id, title, status, minutes, row_etag, tenant_id, user_id, created_at, updated_at) '
        . "VALUES (gen_random_uuid(), 'd', 'todo', 0, decode('65746167','hex'), gen_random_uuid(), gen_random_uuid(), now(), now());");
    echo json_encode(['stage' => 'one-focus-proven', 'strategy' => 'partial-unique-index-per-user'], JSON_FLAGS), "\n";
}

function postgresChecks(): bool
{
    $db = new Postgres();
    try {
        if (!$db->connect()) {
            echo json_encode(['stage' => 'postgres-skip', 'reason' => 'no postgres service configured and no Linux Docker engine available'], JSON_FLAGS), "\n";
            return false;
        }
        $version = $db->sql("SELECT current_setting('server_version');", database: 'postgres');
        requireCase(preg_match('/^1[5-8]\.\d/', $version) === 1, 'db:server-version', $version);
        $cases = ['additive', 'rename', 'column-rename', 'destructive', 'backfill'];
        foreach ($cases as $name) {
            $db->schema($name, fn($sql, $schema) => transition($name, $sql, $schema));
        }
        $db->schema('down', rollback(...));
        $db->schema('one_focus', oneFocus(...));
        echo json_encode(['stage' => 'postgres-executed', 'serverVersion' => $version, 'transitions' => count($cases)], JSON_FLAGS), "\n";
        return true;
    } finally {
        $db->close();
    }
}
