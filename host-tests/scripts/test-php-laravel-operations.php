<?php
/** Issue #59. Composed type and operation plans, generated handlers and binding evidence. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use function Lekalo\Tests\Host\run;

require_once __DIR__ . '/lib/laravel-generation.php';

const INPUTS = HOST . '/tests/fixtures/php-laravel/operations/inputs';
const INPUT = 'lekalo/operations/planner.operations.json';
const OPERATIONS = '.lekalo/generated/php-laravel/operations';
const SCAFFOLD = 'app/lekalo-operations';
const HANDLER = 'planner/focus_task/handler.php';
const EVIDENCE = '.lekalo/import/observed/operations-evidence.json';

/** Keep the template's original whitespace when binding the two digests. */
function operationFiles(): array
{
    $ir = file_get_contents(INPUTS . '/ir/planner.ir.json');
    $types = json_encode([
        'identity' => 'dev.lekalo.php-types-input@0.4.0', 'irDigest' => digest($ir),
        'projectId' => 'planner', 'schemaVersion' => 'lekalo/php-types-input/v0.4.0',
    ], JSON_FLAGS) . "\n";
    $input = file_get_contents(INPUTS . '/planner.operations.json');
    $empty = 'sha256:' . str_repeat('0', 64);
    foreach (['irDigest' => digest($ir), 'typesInputDigest' => digest($types)] as $key => $hash) {
        $input = str_replace("\"$key\": \"$empty\"", "\"$key\": \"$hash\"", $input, $count);
        requireCase($count === 1, 'operation-template', $key);
    }
    return [IR_PATH => $ir, TYPE_INPUT => $types, INPUT => $input];
}

function modified(callable $change): array
{
    $files = operationFiles();
    $input = json_decode($files[INPUT], false, 512, JSON_THROW_ON_ERROR);
    $change($input->operations[0], $input->operations[1]);
    $files[INPUT] = prettyJson($input, 1);
    return $files;
}

function operationRequest(string $operation = 'generate', string $id = 'a', ?string $plan = null): array
{
    $request = ['protocol' => 'lekalo.target/v1', 'protocol_version' => '0.3.2',
        'operation' => $operation, 'request_id' => 'req-' . str_repeat($id, 64),
        'project_root' => '.', 'target' => 'php-laravel'];
    if ($operation !== 'plan-clean') {
        $request['ir_path'] = IR_PATH;
    }
    if ($operation === 'generate') {
        $request['dry_run'] = $plan === null;
        if ($plan !== null) {
            $request['plan_id'] = $plan;
        }
    }
    return $request;
}

function applyPlan(Project $project, object $dry): object
{
    $plan = $dry->evidence->plan_id;
    requireCase(is_string($plan) && $plan !== '', 'missing-plan-id', $dry);
    return $project->call(operationRequest(plan: $plan));
}

function managed(Project $project): void
{
    $dry = $project->call(operationRequest());
    $writes = $dry->writes;
    $paths = array_column($writes, 'path');
    foreach ($writes as $entry) {
        requireCase($entry->action === 'create', 'unexpected-action', $entry);
    }
    foreach ([OPERATIONS . '/operations.map.json', OPERATIONS . '/' . HANDLER,
        OPERATIONS . '/planner/count_focused/input.php', TYPES . '/planner/focus_task_input.php'] as $required) {
        requireCase(in_array($required, $paths, true), 'missing-write', $required);
    }
    $applied = applyPlan($project, $dry);
    requireCase(canonical($applied->writes) === canonical($writes), 'applied-plan-differs');
    foreach ($writes as $entry) {
        requireCase(digest($project->read($entry->path)) === $entry->sha256, 'write-digest', $entry->path);
    }
    $verified = $project->call(operationRequest('verify', 'b'));
    requireCase($verified->result->findings === [], 'managed-verify', $verified->result);
}

function generatedSurface(Project $project): void
{
    applyPlan($project, $project->call(operationRequest()));
    $handler = $project->read(OPERATIONS . '/' . HANDLER);
    foreach ([
        'final readonly class FocusTaskHandler',
        'private readonly \Lekalo\Generated\Operations\Planner\TaskRepository $taskRepository,',
        'private readonly \Lekalo\Generated\Operations\TransactionPort $transactions,',
        'public function handle(\Lekalo\Generated\Types\Planner\FocusTaskInput $input, \Lekalo\Generated\Operations\ActorContext $actor): void',
        'authorize($input, $actor);', '->find($input->taskId);',
        'throw new \Lekalo\Generated\Operations\Planner\Errors\TaskNotFoundError();',
        'throw new \Lekalo\Generated\Operations\Planner\Errors\FocusConflictError();',
        'TaskState::Focused', '->save($taskUpdated);',
        '->taskFocused(new \Lekalo\Generated\Types\Planner\TaskFocusedPayload($input->taskId));',
    ] as $fragment) {
        requireCase(str_contains($handler, $fragment), 'missing-handler-fragment', $fragment);
    }
    requireCase(preg_match_all('/public function (?!__construct)/', $handler) === 1, 'public-entrypoints');
    $query = $project->read(OPERATIONS . '/planner/count_focused/handler.php');
    requireCase(str_contains($query, 'public function handle(\Lekalo\Generated\Operations\Planner\CountFocusedInput $input, \Lekalo\Generated\Operations\ActorContext $actor): \Lekalo\Generated\Types\Planner\TaskState')
        && str_contains($query, 'return $this->focusedCounter->count($input, $actor);'), 'query-surface');

    // Load the generated classes in isolation, without Composer or a project autoloader.
    $loader = <<<'CODE'
    $map = require 'classmap.php';
    foreach ($map as $relative) {
        require $relative;
    }
    $loaded = array_filter(array_keys($map), fn($class) =>
        class_exists($class) || interface_exists($class) || enum_exists($class));
    echo count($loaded) . '/' . count($map);
    exit(count($loaded) === count($map) ? 0 : 1);
    CODE;
    [$exit, $stdout, $stderr] = run([getenv('LEKALO_PHP') ?: 'php', '-n', '-r', $loader],
        "$project->root/" . OPERATIONS, '', 60);
    requireCase($exit === 0 && preg_match('~^\d+/\d+$~D', $stdout) === 1, 'load-classmap', [$stdout, $stderr]);
    requireCase(str_contains($project->read(OPERATIONS . '/classmap.php'), 'FocusTaskHandler'), 'classmap-entry');
}

function generation(Suite $suite): void
{
    $suite->step('managed custody: the composed run plans types and operations in one authorized plan',
        fn() => project(operationFiles(), managed(...)));
    $suite->step('byte stability: two clean roots emit identical plan ids', function () {
        $run = fn(Project $p) => $p->call(operationRequest());
        $first = project(operationFiles(), $run);
        $second = project(operationFiles(), $run);
        requireCase($first->evidence->plan_id === $second->evidence->plan_id
            && canonical($first->writes) === canonical($second->writes), 'root-dependent-plan');
    });
    $suite->step('the generated surface is explicit, typed, and loads under php -n',
        fn() => project(operationFiles(), generatedSurface(...)));
    $suite->step('a query with a write recipe is a typed query-write finding with zero writes', function () {
        $files = modified(function ($query) {
            $query->recipe = [
                'kind' => 'single-entity-update', 'entity' => 'planner.task', 'key' => 'task_id',
                'assignments' => [['field' => 'state', 'value' => ['enumCase' => ['type' => 'planner.task_state', 'value' => 'focused']]]],
                'kept' => ['title'], 'missingBehavior' => ['error' => 'planner.store_unavailable'],
            ];
        });
        project($files, fn($p) => $p->call(operationRequest(), 'operations.query-write'));
    });
    $suite->step('an operations input without the bound types document is a zero-write finding', function () {
        $files = operationFiles();
        unset($files[TYPE_INPUT]);
        project($files, fn($p) => $p->call(operationRequest(), 'operations.types-unbound'));
    });
    $suite->step('a malformed operations input refuses as a bounded diagnostic', function () {
        $files = operationFiles();
        $files[INPUT] = '{not json';
        project($files, fn($p) => $p->refuse(operationRequest(), 'operations-input-shape'));
    });
}

function scaffoldFiles(): array
{
    return modified(fn($query, $command) => $command->mode = 'scaffold-once');
}

function scaffold(): void
{
    $files = scaffoldFiles();
    project($files, function (Project $project) {
        $inScaffold = fn($write) => str_starts_with($write->path, SCAFFOLD . '/');
        $dry = $project->call(operationRequest());
        requireCase((bool) array_filter($dry->writes, $inScaffold), 'missing-scaffold');
        applyPlan($project, $dry);
        $again = $project->call(operationRequest());
        requireCase(!array_filter($again->writes, $inScaffold), 'scaffold-overwrite', $again->writes);
    });
    $files[SCAFFOLD . '/' . HANDLER] = "<?php\n";
    project($files, fn($p) => $p->refuse(operationRequest(), 'operations-scaffold-unowned'));
}

function checkedQuery(object $query, string $class, string $path): void
{
    $query->mode = 'checked';
    $query->entry = ['fqn' => 'App\\LekaloOperations\\' . $class, 'method' => 'handle', 'path' => $path];
    unset($query->recipe, $query->transaction);
}

function checked(): void
{
    $source = 'app/count_focused_handler.php';
    $files = modified(fn($q) => checkedQuery($q, 'CountFocusedHandler', $source));
    project($files, function (Project $project) use ($files, $source) {
        $project->call(operationRequest(), 'operations.binding-missing');
        $bytes = "<?php\n\ndeclare(strict_types=1);\n";
        $project->write($source, $bytes);
        $evidence = [
            'schemaVersion' => 'lekalo/php-operations-evidence/v0.4.0',
            'identity' => 'dev.lekalo.php-operations-evidence@0.4.0',
            'projectId' => 'planner',
            'irDigest' => digest($files[IR_PATH]),
            'operationsInputDigest' => digest($files[INPUT]),
            'producer' => ['tool' => 'mago', 'version' => '1.0.0'],
            'sources' => [['path' => $source, 'digest' => digest($bytes)]],
            'operations' => [[
                'id' => 'planner.count_focused', 'fqn' => 'App\LekaloOperations\CountFocusedHandler',
                'method' => 'handle', 'path' => $source, 'digest' => digest($bytes),
                'constructor' => [['name' => 'counter', 'type' => 'App\Counters\FocusedCounter']],
                'parameters' => [
                    ['name' => 'input', 'type' => 'CountFocusedInput', 'required' => true],
                    ['name' => 'actor', 'type' => 'ActorContext', 'required' => true],
                ],
                'returnType' => 'TaskState', 'publicMethods' => ['handle'],
            ]],
        ];
        $project->write(EVIDENCE, prettyJson($evidence, 1));
        $conforming = $project->call(operationRequest());
        foreach ($conforming->writes as $entry) {
            requireCase(!str_starts_with($entry->path, OPERATIONS . '/planner/count_focused'), 'checked-write', $entry);
        }
        $project->write($source, $bytes . "// drifted\n");
        $project->call(operationRequest(), 'operations.binding-stale');
    });
}

function drift(Project $project): void
{
    applyPlan($project, $project->call(operationRequest()));
    $project->write(OPERATIONS . '/' . HANDLER, "<?php\n// tampered\n");
    $verified = $project->call(operationRequest('verify', 'c'));
    requireCase(in_array('operations.drift', array_column($verified->result->findings, 'code'), true),
        'missing-drift', $verified->result);
    $plan = $project->call(operationRequest('plan-clean', 'd'));
    foreach ($plan->writes as $write) {
        requireCase(!str_starts_with($write->path, SCAFFOLD . '/') && !str_contains($write->path, '/migrations/')
            && !str_starts_with($write->path, OPERATIONS . '/'), 'clean-operation-path', $write);
    }
}

function brokenBindings(Suite $suite): void
{
    $suite->step('B1: a deleted scaffold handler is an operations.scaffold-missing verify finding', function () {
        project(scaffoldFiles(), function (Project $project) {
            applyPlan($project, $project->call(operationRequest()));
            $project->remove(SCAFFOLD . '/' . HANDLER);
            $verified = $project->call(operationRequest('verify', 'b'));
            requireCase(in_array('operations.scaffold-missing', array_column($verified->result->findings, 'code'), true),
                'missing-scaffold-finding', $verified->result);
        });
    });
    $suite->step('B2: required-family findings veto the composed run with zero writes', function () {
        $files = operationFiles();
        $types = json_decode($files[TYPE_INPUT], false, 512, JSON_THROW_ON_ERROR);
        $types->policy = ['custody' => 'checked'];
        $files[TYPE_INPUT] = json_encode($types, JSON_FLAGS) . "\n";
        $input = json_decode($files[INPUT], false, 512, JSON_THROW_ON_ERROR);
        $input->typesInputDigest = digest($files[TYPE_INPUT]);
        $files[INPUT] = prettyJson($input, 1);
        project($files, fn($p) => $p->call(operationRequest(), 'php-types.binding-missing'));
    });
    $suite->step('B3: a write recipe without the required transaction is a typed finding', function () {
        $files = modified(function ($query, $command) {
            unset($command->transaction);
        });
        project($files, fn($p) => $p->call(operationRequest(), 'operations.transaction-required'));
    });
    $suite->step('B4: bogus policy, operation, and effect ids are typed findings, never silent ok', function () {
        $cases = [
            'policy-unresolved' => fn($q, $c) => $c->policy = ['id' => 'planner.bogus_policy'],
            'operation-unresolved' => function ($q) {
                $q->id = 'planner.bogus_op';
                checkedQuery($q, 'BogusHandler', 'app/bogus_handler.php');
            },
            'effect-unresolved' => fn($q, $c) => $c->recipe->emit[0]->event = 'planner.bogus_event',
            'type-mismatch' => fn($q, $c) => $c->recipe->emit[0]->payload->task_id->fromInput = 'bogus_field',
        ];
        foreach ($cases as $code => $change) {
            project(modified($change), fn($p) => $p->call(operationRequest(), "operations.$code"));
        }
    });
}

gate(function (): array {
    $suite = new Suite();
    generation($suite);
    $suite->step('scaffold-once custody: one emission, marker-guarded regeneration, unowned refusal', scaffold(...));
    $suite->step('checked custody: absent, conforming, and stale evidence', checked(...));
    $suite->step('managed drift is a verify finding, and plan-clean never names the scaffold',
        fn() => project(operationFiles(), drift(...)));
    brokenBindings($suite);
    return $suite->result();
});
