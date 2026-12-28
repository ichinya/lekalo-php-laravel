<?php
/** Issue #59. Operation inputs, generated mapping and observed handler evidence. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-contracts.php';

gate(function (): array {
    $input = new Contract('php-operations-input');
    $map = new Contract('php-operations-map');
    $evidence = new Contract('php-operations-evidence');

    // The planner template uses spaces for digest substitution by the kernel tests.
    $planner = document(FIXTURES . '/operations/inputs/planner.operations.json');
    $input->accept('fixture-input-valid', $planner);
    $bytes = canonical($planner);
    requireCase(json_encode(json_decode($bytes, false, 512, JSON_THROW_ON_ERROR), JSON_FLAGS) === $bytes,
        'fixture-input-canonical');

    $valid = document(FIXTURES . '/contracts/php-operations-input.json');
    $input->accept('valid-input', $valid);
    $invalid = clone $valid;
    $invalid->custody = 'managed';
    $input->reject('unknown-input-member', $invalid);
    $invalid = clone $valid;
    $invalid->schemaVersion = 'lekalo/php-operations-input/v0.4.1';
    $input->reject('foreign-schema-version', $invalid);
    $invalid = clone $valid;
    $second = clone $valid->operations[0];
    $second->id = 'planner.aaa.focus';
    $invalid->operations[] = $second;
    $input->reject('noncanonical-order', $invalid);

    $command = ['id' => 'planner.focus_task', 'kind' => 'command', 'errors' => []];
    $cases = [
        'clock-operand' => ['mode' => 'managed', 'recipe' => (object) [
            'kind' => 'single-entity-update', 'entity' => 'planner.task', 'key' => 'task_id',
            'assignments' => [(object) ['field' => 'state', 'value' => (object) ['now' => true]]],
            'kept' => ['title'], 'missingBehavior' => (object) ['error' => 'planner.task_not_found'],
        ]],
        'unknown-recipe-kind' => ['mode' => 'managed', 'recipe' => (object) ['kind' => 'workflow', 'steps' => []]],
        'foreign-entrypoint-method' => ['mode' => 'checked', 'entry' => (object) [
            'fqn' => 'App\\X\\Handler', 'method' => 'execute', 'path' => 'app/x_handler.php',
        ]],
        'transaction-optional' => ['mode' => 'scaffold-once', 'transaction' => (object) ['mode' => 'optional']],
    ];
    foreach ($cases as $case => $fields) {
        $invalid = clone $valid;
        $invalid->operations = [(object) ($command + $fields)];
        $input->reject($case, $invalid);
    }

    $path = FIXTURES . '/contracts/php-operations-map.json';
    $sample = document($path);
    $map->accept('map-valid', $sample);
    $sample->operations[0]->transaction = 'optional';
    $map->reject('map-unknown-transaction', $sample);
    $declared = document($path);
    $declared->artifacts[0]->role = 'declared';
    $map->accept('map-declared-row', $declared);

    $observed = document(FIXTURES . '/contracts/php-operations-evidence.json');
    $evidence->accept('evidence-valid', $observed);
    $observed->operations[0]->publicMethods[] = 'dispatchNow';
    $evidence->accept('evidence-extra-methods-are-producer-facts', $observed);
    return ['ok' => true, 'gate' => 'php-operations-contracts'];
});
