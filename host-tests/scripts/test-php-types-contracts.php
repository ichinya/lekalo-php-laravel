<?php
/** Issue #58. Type inputs, generated mapping and observed class evidence. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-contracts.php';

gate(function (): array {
    $input = new Contract('php-types-input');
    $map = new Contract('php-types-map');
    $evidence = new Contract('php-types-evidence');
    // A stale digest is structurally valid. Runtime binding checks its actual value.
    $names = ['planner', 'planner-scaffold', 'planner-checked', 'planner-stale-digest', 'edge'];
    $inputs = [];
    foreach ($names as $name) {
        $inputs[$name] = $input->canonicalFixture(FIXTURES . "/types/inputs/$name.types.json");
    }
    $evidence->accept('evidence-golden', document(FIXTURES . '/types/evidence/golden-evidence.json'));
    $map->accept('map-sample', document(FIXTURES . '/contracts/php-types-map.json'));

    $cases = [
        'unknown-member' => ['crateDigest', 'sha256:' . str_repeat('3', 64)],
        'unknown-custody' => ['policy', (object) ['custody' => 'best-effort']],
        'unrecognized-scaffold-root' => ['policy', (object) [
            'custody' => 'scaffold-once', 'scaffoldRoot' => 'src/Domain/Generated',
        ]],
        'scaffold-root-without-mode' => ['policy', (object) ['scaffoldRoot' => 'app/lekalo-types']],
        'scaffold-root-on-managed' => ['policy', (object) [
            'custody' => 'managed', 'scaffoldRoot' => 'app/lekalo-types',
        ]],
        'library-codec-member' => ['policy', (object) [
            'custody' => 'managed', 'classMap' => true, 'library' => (object) ['package' => 'ramsey/uuid'],
        ]],
        'bad-ir-digest' => ['irDigest', 'md5:deadbeef'],
        'dotted-project-id' => ['projectId', 'planner.project'],
    ];
    foreach ($cases as $case => [$field, $value]) {
        $invalid = clone $inputs['planner'];
        $invalid->$field = $value;
        $input->reject($case, $invalid);
    }
    return ['ok' => true, 'gate' => 'php-types-contracts', 'validInputs' => count($inputs),
        'rejects' => count($cases), 'evidence' => true, 'sidecar' => true];
});
