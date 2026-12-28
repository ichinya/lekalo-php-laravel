<?php
/** Issue #60. Exercise the generated Laravel surface against the maintained planner. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\run;

require_once __DIR__ . '/lib/laravel-generation.php';

const INPUTS = HOST . '/tests/fixtures/php-laravel/routes/inputs';
const ROUTES = '.lekalo/generated/php-laravel/routes';
const CONTROLLER = 'app/Http/Controllers/TaskFocusController.php';
const OPENAPI = '.lekalo/cache/openapi/planner.json';
const TASK = '3f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b45';
const SECOND = '8f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b88';
const UNKNOWN = '9f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b99';

function routeInput(string $name, array $digests): string
{
    $bytes = file_get_contents(INPUTS . "/planner.$name.json");
    $empty = 'sha256:' . str_repeat('0', 64);
    foreach ($digests as $field => $hash) {
        $bytes = preg_replace('/("' . $field . '":\s*")' . $empty . '"/', '$1' . $hash . '"', $bytes, -1, $count);
        requireCase($count === 1, 'input-digest', [$name, $field]);
    }
    return $bytes;
}

function routeFiles(bool $withEvidence = true): array
{
    $ir = json_encode(document(INPUTS . '/ir/planner.ir.json'), JSON_FLAGS);
    $irDigest = digest($ir);
    $transport = preg_replace('/\n\z/', '', file_get_contents(INPUTS . '/transport.json'));
    $openapi = preg_replace('/\n\z/', '', file_get_contents(INPUTS . '/openapi/planner.openapi.json'));
    $provenance = json_decode($openapi, false, 512, JSON_THROW_ON_ERROR)->{'x-lekalo-provenance'};
    requireCase(json_decode($transport, false, 512, JSON_THROW_ON_ERROR)->irRef->digest === $irDigest
        && $provenance->irRef->digest === $irDigest
        && $provenance->transportRef->digest === digest($transport), 'route-provenance');
    $hashes = ['irDigest' => $irDigest];
    $types = routeInput('types', $hashes);
    $hashes['typesInputDigest'] = digest($types);
    $operations = routeInput('operations', $hashes);
    $routes = routeInput('routes', $hashes + ['transportDigest' => digest($transport), 'operationsInputDigest' => digest($operations)]);
    $files = [
        IR_PATH => $ir, '.lekalo/cache/transport/planner.json' => $transport, 'lekalo/transport.yaml' => $transport,
        OPENAPI => $openapi, TYPE_INPUT => $types, 'lekalo/operations/planner.operations.json' => $operations,
        'lekalo/routes/planner.routes.json' => $routes,
    ];
    if ($withEvidence) {
        $files[CONTROLLER] = file_get_contents(PLANNER . '/' . CONTROLLER);
        $hash = digest($files[CONTROLLER]);
        $files['.lekalo/import/observed/routes-evidence.json'] = prettyJson([
            'schemaVersion' => 'lekalo/php-routes-evidence/v0.4.0', 'identity' => 'dev.lekalo.php-routes-evidence@0.4.0',
            'projectId' => 'planner', 'irDigest' => $irDigest, 'routesInputDigest' => digest($routes),
            'producer' => ['tool' => 'artisan-route-list', 'version' => '1.0.0'],
            'sources' => [['path' => strtolower(CONTROLLER), 'digest' => $hash]],
            'routes' => [[
                'method' => 'POST', 'uri' => '/api/tasks/{task_id}/focus', 'name' => 'tasks.focus',
                'action' => 'App\Http\Controllers\TaskFocusController@focus', 'path' => CONTROLLER,
                'digest' => $hash, 'middleware' => ['fixture.auth'],
            ]],
        ], 1);
    }
    return $files;
}

function routeRequest(string $id = 'a'): array
{
    $generate = $id === 'a';
    return ['protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'operation' => $generate ? 'generate' : 'verify', 'request_id' => 'req-' . str_repeat($id, 64),
        'project_root' => '.', 'target' => 'php-laravel', 'ir_path' => IR_PATH] + ($generate ? ['dry_run' => true] : []);
}

function applyRoutes(Project $project): object
{
    $request = routeRequest();
    $plan = $project->call($request);
    $request['dry_run'] = false;
    $request['plan_id'] = $plan->evidence->plan_id;
    $applied = $project->call($request);
    requireCase(canonical($plan->writes) === canonical($applied->writes), 'apply-echo');
    return $plan;
}

function containsAll(string $source, array $parts): void
{
    foreach ($parts as $part) {
        requireCase(str_contains($source, $part), 'missing-fragment', $part);
    }
}

function managed(Project $project): void
{
    $plan = applyRoutes($project);
    $paths = array_column($plan->writes, 'path');
    foreach (['routes.php', 'routes.map.json', 'classmap.php', 'openapi.json', 'http-envelope.php', 'error-http-map.php',
        'planner/endpoint_focus_task_by_id_controller.php', 'planner/endpoint_focus_task_by_id_request.php',
        'planner/endpoint_today_controller.php'] as $name) {
        requireCase(in_array(ROUTES . "/$name", $paths, true), 'missing-artifact', $name);
    }
    foreach ($plan->writes as $entry) {
        requireCase($entry->action === 'create' && $entry->path !== 'routes/api.php'
            && digest($project->read($entry->path)) === $entry->sha256, 'write-digest', $entry->path);
    }
    $source = $project->read(ROUTES . '/routes.php');
    containsAll($source, ["Route::post('/tasks/{task_id}/focus'", "Route::get('/today'", "->middleware(['fixture.auth'])"]);
    requireCase(!str_contains($source, '/api/tasks'), 'manual-registration');
    $findings = $project->call(routeRequest('b'))->result->findings;
    requireCase($findings === [], 'verify', $findings);
}

function surface(Project $project): void
{
    applyRoutes($project);
    $controller = $project->read(ROUTES . '/planner/endpoint_focus_task_by_id_controller.php');
    requireCase(preg_match_all('/public function (?!__construct)/', $controller) === 1, 'action-count');
    containsAll($controller, [
        'final readonly class EndpointFocusTaskByIdController',
        'private \Lekalo\Generated\Operations\Planner\FocusTaskHandler $handler,',
        "ErrorHttpMap::validation('planner.endpoint_focus_task_by_id', \$failure->fields)",
        "ErrorHttpMap::domain('planner.endpoint_focus_task_by_id', 'planner.task_not_found'",
        'HttpEnvelope::actor($request, true)',
    ]);
    foreach (['::query(', 'DB::', 'Event::', '->save(', 'new Query', 'Eloquent'] as $banned) {
        requireCase(!str_contains($controller, $banned), 'controller-logic', $banned);
    }
    containsAll($project->read(ROUTES . '/planner/endpoint_focus_task_by_id_request.php'), [
        'FocusTaskInputCodec::decode($wire)', "\$route->parameter('task_id')",
        "RequestValidationError(['task_id'])", "header('Idempotency-Key') === null",
    ]);
    foreach ([ROUTES, '.lekalo/generated/php-laravel/operations', TYPES] as $family) {
        loadClassmap($project, $family);
    }
}

const ERRORS = [
    'task_not_found' => [404, 'not-found', 'LEK-ERR-005'],
    'focus_conflict' => [409, 'conflict', 'LEK-ERR-001'],
    'focus_denied' => [403, 'auth', 'LEK-ERR-002'],
    'input_invalid' => [400, 'validation', 'LEK-ERR-003'],
    'store_unavailable' => [503, 'infrastructure', 'LEK-ERR-004'],
];

function httpMap(Project $project): void
{
    applyRoutes($project);
    $table = $project->read(ROUTES . '/error-http-map.php');
    $parts = ["'planner.endpoint_today'"];
    foreach (ERRORS as $id => [$status, $category, $code]) {
        $parts[] = "'planner.$id' => ['status' => $status, 'category' => '$category', 'code' => '$code']";
    }
    foreach (['validation' => 400, 'auth' => 403, 'conflict' => 409, 'not-found' => 404, 'domain' => 422,
        'infrastructure' => 500] as $category => $status) {
        $parts[] = "'$category' => $status";
    }
    containsAll($table, $parts);
    requireCase(preg_replace('/\n\z/', '', $project->read(ROUTES . '/openapi.json')) === $project->read(OPENAPI), 'openapi-bytes');
}

function checked(Project $project): void
{
    project(routeFiles(false), fn($p) => $p->call(routeRequest(), 'routes.binding-missing'));
    $plan = applyRoutes($project);
    foreach ($plan->writes as $entry) {
        requireCase(!str_contains($entry->path, 'TaskFocus'), 'checked-write', $entry->path);
    }
    $project->write(CONTROLLER, $project->read(CONTROLLER) . "// drifted\n");
    $project->call(routeRequest(), 'routes.binding-stale');
}

function drift(Project $project): void
{
    applyRoutes($project);
    $path = ROUTES . '/openapi.json';
    $changed = preg_replace('/"planner"/', '"tampered"', $project->read($path), 1, $count);
    requireCase($count === 1, 'mutation');
    $project->write($path, $changed);
    $findings = $project->call(routeRequest('c'))->result->findings;
    requireCase(array_filter($findings, fn($row) => $row->code === 'routes.drift' && $row->path === $path) !== [],
        'projection-drift', $findings);
}

/** One ordered request sequence shares one real Laravel application and its SQLite state. */
function exercise(array $specs, callable $verify): void
{
    requireCase(is_file(PLANNER . '/vendor/autoload.php'), 'missing-vendor',
        'Run composer install --no-interaction --prefer-dist --no-scripts in ' . PLANNER . ' before verification.');
    project([], function (Project $project) use ($specs, $verify) {
        copyFixture(PLANNER, $project->root);
        foreach (routeFiles() as $path => $bytes) {
            $project->write($path, $bytes);
        }
        applyRoutes($project);
        [$exit, $out, $err] = run([$project->php, INPUTS . '/../runtime/driver.php', json_encode($specs, JSON_FLAGS)],
            $project->root, maxOutputBytes: 16 * 1024 * 1024);
        requireCase($exit === 0, 'http-driver', [$exit, substr($err, 0, 3000), substr($out, 0, 3000)]);
        $results = json_decode($out, false, 512, JSON_THROW_ON_ERROR);
        requireCase(count($results) === count($specs), 'http-result-count');
        $verify($results, $project);
    });
}

function statuses(array $results, array $expected): void
{
    requireCase(count($results) === count($expected), 'expected-status-count');
    foreach ($expected as $i => $status) {
        if ($status !== null) {
            requireCase(in_array($results[$i]->status, (array) $status, true), 'http-status', [$i, $status, $results[$i]]);
        }
    }
}

function focusRoutes(): void
{
    $today = ['method' => 'GET', 'uri' => '/today'];
    $focus = fn($id, $headers = []) => ['method' => 'POST', 'uri' => "/tasks/$id/focus", 'body' => ['task_id' => $id]]
        + ($headers ? ['headers' => $headers] : []);
    $user = fn($n) => ['X-Fixture-User' => 'user-1', 'Idempotency-Key' => "idem-$n"];
    exercise([
        $today, $focus(TASK), $focus(TASK, $user(1)), $today, $focus(TASK, $user(2)), $focus(UNKNOWN, $user(3)),
        array_replace($focus(TASK, $user(4)), ['body' => (object) []]),
        $focus(SECOND, ['X-Fixture-User' => 'user-2', 'X-Fixture-Mode' => 'bulk', 'Idempotency-Key' => 'idem-5']),
        $today + ['headers' => ['X-Fixture-Fail' => 'store']],
        ['method' => 'POST', 'uri' => '/api/tasks/' . TASK . '/focus', 'body' => ['focused_at' => '2026-01-01T00:00:00Z']],
    ], function (array $r, Project $project) {
        statuses($r, [200, 403, 202, 200, 409, 404, 400, 403, 503, 200]);
        requireCase($r[0]->body === 'backlog' && $r[3]->body === 'focused', 'today-focus');
        foreach ([1 => 'focus_denied', 4 => 'focus_conflict', 5 => 'task_not_found', 6 => 'input_invalid',
            7 => 'focus_denied', 8 => 'store_unavailable'] as $i => $id) {
            $error = $r[$i]->body->error;
            requireCase($error->id === "planner.$id" && [$r[$i]->status, $error->category, $error->code] === ERRORS[$id],
                'http-error', [$i, $error]);
        }
        requireCase($r[4]->body->error->payload->task_id === TASK && $r[5]->body->error->payload->task_id === UNKNOWN
            && $r[6]->body->error->payload->field === 'task_id', 'error-payload');
        requireCase($r[9]->body->ok === true && $r[9]->body->value->focused === true, 'manual-focus');
        $paths = document("$project->root/" . ROUTES . '/openapi.json')->paths;
        requireCase(isset($paths->{'/api/tasks/{task_id}/focus'}, $paths->{'/today'}), 'published-paths');
    });
}

const OWNER = '11111111-1111-4111-8111-111111111111';
const OTHER = '22222222-2222-4222-8222-222222222222';
const THIRD = '33333333-3333-4333-8333-333333333333';
const FOCUS = '4f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b33';
const RIVAL = '5f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b44';
const BACKLOG = '6f2e5f3a-9f4e-4d1e-b35a-2f6d0a7c1b55';
const DAY = '2026-01-02';
const NEXT_DAY = '2026-01-03';
const NOW = '2026-01-02T09:00:00Z';

function planningSpecs(): array
{
    $actor = fn($id, $extra = []) => array_replace(['X-Fixture-User' => $id,
        'X-Fixture-Workspace' => '0a0a0a0a-0a0a-4a0a-8a0a-0a0a0a0a0a01', 'X-Fixture-Now' => NOW], $extra);
    $get = fn($name, $id = OWNER, $extra = []) => ['method' => 'GET', 'uri' => "/planning/$name", 'headers' => $actor($id, $extra)];
    $send = fn($uri, $key, $body = null, $id = OWNER, $method = 'POST', $extra = []) =>
        ['method' => $method, 'uri' => $uri] + ($body === null ? [] : ['body' => $body])
        + ['headers' => $actor($id, ['Idempotency-Key' => "k-$key"] + $extra)];
    $plan = fn($task, $key, $id = OWNER, $day = DAY, $extra = []) =>
        $send('/planning', $key, ['task_id' => $task, 'planned_for' => $day], $id, extra: $extra);
    $ref = fn($task, $day = DAY) => '{{planning:' . OWNER . '|' . $task . '|' . $day . '}}';
    $first = $ref(TASK);
    $second = $ref(SECOND);
    $reorder = fn($key, $version, $order) => $send('/planning/reorder', $key,
        ['planned_for' => DAY, 'expected_version' => $version, 'order' => $order]);
    $boundary = fn($bucket, $zone) => $get($bucket, THIRD,
        ['X-Fixture-Now' => '2026-01-01T21:30:00Z', 'X-Fixture-Timezone' => $zone]);
    $focus = fn($task, $key) => $send("/tasks/$task/focus", $key, ['task_id' => $task], THIRD);
    $plannings = ['probe' => 'plannings'];
    $tasks = ['probe' => 'tasks'];
    $complete = '/planning/' . $ref(BACKLOG, NEXT_DAY) . '/complete';
    return [
        // Plan, move, remove, then plan the same task independently for two owners.
        $plan(TASK, 's1a'), $get('today'),
        $send("/planning/$first", 's1b', ['planned_for' => DAY, 'position' => 2], OWNER, 'PATCH'), $get('today'),
        $send("/planning/$first", 's1c', null, OWNER, 'DELETE'), $get('today'),
        $plan(TASK, 's2a'), $plan(TASK, 's2b', OTHER), $get('today', OTHER),
        $plan(SECOND, 's5a'), $reorder('s5b', 1, "$second,$first"), $reorder('s5c', 1, "$first,$second"),
        $reorder('s5d', 2, "$first,$second"),
        // The same instant on opposite sides of midnight.
        $boundary('today', 'UTC'), $boundary('today', '+05:00'), $boundary('carry-over', '+05:00'),
        $boundary('carry-over', 'UTC'), $plannings, $boundary('carry-over', '+05:00'), $plannings,
        $plan(FOCUS, 's7', OWNER, NEXT_DAY), $plan(FOCUS, 's7', OWNER, NEXT_DAY), $plan(FOCUS, 's7', OWNER, '2026-01-04'),
        $plan(UNKNOWN, 's8a'), $plan(RIVAL, 's8b', extra: ['X-Fixture-Fail' => 'store']),
        // Force a conflict from a second connection, then through the HTTP kernel.
        $focus(FOCUS, 's4a'), ['probe' => 'second-focus', 'task_id' => RIVAL, 'user_id' => THIRD], $focus(RIVAL, 's4b'), $tasks,
        $plannings, ['method' => 'POST', 'uri' => '/api/provider/webhook', 'body' => ['task_id' => TASK, 'synced_at' => NOW]],
        $plannings, $tasks, $get('backlog'), $send('/planning/' . $ref(FOCUS, NEXT_DAY) . '/pause', 'pause'), $plannings,
        $plan(BACKLOG, 's10a', OWNER, NEXT_DAY), $send($complete, 's10b'), $plannings, $get('completed'),
        $send($complete, 's10c'), $send($complete, 's10d', null, OTHER, extra: ['X-Fixture-Mode' => 'foreign']),
        $get('completed', OTHER),
    ];
}

function planning(array $r): void
{
    statuses($r, [
        202, 200, 202, 200, 202, 200, 202, 202, 200, 202, 202, 409, 202,
        200, 200, 200, 200, null, 200, null, 202, 202, 409, 404, 503, 202, null, [500, 'throwable'], null,
        null, 200, null, null, 200, 202, null, 202, 202, null, 200, 409, 404, 200,
    ]);
    $first = $r[1]->body[0];
    requireCase([$first->task_id, $first->position, $first->planned_for] === [TASK, 1, DAY]
        && $r[3]->body[0]->position === 2 && $r[5]->body === [], 'plan-move-remove');
    requireCase($r[8]->body[0]->user_id === OTHER && $r[8]->body[0]->task_id === TASK, 'two-owners');
    foreach ([11 => ['reorder_stale', '009'], 22 => ['planning_conflict', '006'], 23 => ['task_not_found', '005'],
        24 => ['store_unavailable', '004'], 40 => ['planning_conflict', '006'], 41 => ['planning_not_found', '008']] as $i => [$id, $code]) {
        $error = $r[$i]->body->error;
        requireCase($error->id === "planner.$id" && $error->code === "LEK-ERR-$code", 'planning-error', [$i, $error]);
    }
    requireCase(count($r[13]->body) === 1 && $r[13]->body[0]->planned_for === '2026-01-01'
        && $r[14]->body === [] && $r[15]->body[0]->planning_id === 'a1b2c3d4-0000-4000-8000-000000000001'
        && $r[15]->body[0]->planned_for === '2026-01-01' && $r[16]->body === [], 'timezone-boundary');
    requireCase(json_encode($r[17]->rows, JSON_FLAGS) === json_encode($r[19]->rows, JSON_FLAGS), 'carry-over-mutated');
    $owned = fn($i, $id) => array_values(array_filter($r[$i]->rows, fn($row) => $row->task_id === $id && $row->user_id === OWNER));
    requireCase(count($owned(31, FOCUS)) === 1, 'replay-duplicate');
    $focused = array_values(array_filter($r[28]->rows, fn($row) => in_array($row->focused, [1, true], true)));
    requireCase($r[26]->violated === true && count($focused) === 1 && $focused[0]->task_id === FOCUS, 'focus-rollback');
    requireCase(json_encode($r[29]->rows, JSON_FLAGS) === json_encode($r[31]->rows, JSON_FLAGS)
        && array_column($r[32]->rows, 'provider_synced_at', 'task_id')[TASK] === NOW, 'provider-write');
    requireCase(in_array(BACKLOG, array_column($r[33]->body, 'task_id'), true)
        && $owned(35, FOCUS)[0]->paused_at === NOW, 'backlog-pause');
    $completed = $r[39]->body;
    requireCase($owned(38, BACKLOG)[0]->completed_at === NOW && count($completed) === 1
        && $completed[0]->task_id === BACKLOG && $completed[0]->planned_for === NEXT_DAY
        && $completed[0]->completed_at === NOW && $r[42]->body === [], 'completed-owner');
}

gate(function (): array {
    $suite = new Suite();
    $files = routeFiles();
    $suite->step('managed custody: the composed run plans types, operations, and routes in one authorized plan',
        fn() => project($files, managed(...)));
    $suite->step('byte stability: two clean roots emit identical plan ids and writes', function () use ($files) {
        $plan = fn() => project($files, fn($p) => $p->call(routeRequest()));
        $a = $plan();
        $b = $plan();
        requireCase($a->evidence->plan_id === $b->evidence->plan_id && canonical($a->writes) === canonical($b->writes), 'plan-drift');
    });
    $suite->step('the generated surface is thin, typed, and loads under php -n', fn() => project($files, surface(...)));
    $suite->step('the emitted error-to-HTTP table is the declared projection', fn() => project($files, httpMap(...)));
    $suite->step('checked custody: absent evidence vetoes, conforming evidence passes, stale evidence is a finding',
        fn() => project($files, checked(...)));
    $suite->step('scope immunity: the plan never writes outside the generated roots', fn() => project($files, function ($project) {
        foreach ($project->call(routeRequest())->writes as $entry) {
            requireCase(str_starts_with($entry->path, '.lekalo/generated/php-laravel/'), 'scope', $entry->path);
        }
    }));
    $suite->step('code + OpenAPI sync: a tampered projection is a typed drift finding', fn() => project($files, drift(...)));
    $suite->step('runtime: the planner fixture serves the Today and focus endpoints through the generated surface', focusRoutes(...));
    $suite->step('runtime: the planning battery serves the nine issue-50 scenarios through the generated surface',
        fn() => exercise(planningSpecs(), planning(...)));
    return $suite->result();
});
