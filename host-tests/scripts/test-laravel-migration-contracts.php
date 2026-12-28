<?php
/** Issue #57. Check migration plans, approval semantics and rejection reasons. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use Composer\InstalledVersions;

require_once __DIR__ . '/lib/laravel-contracts.php';

gate(function (): array {
    $input = new Contract('laravel-migration-input');
    $root = HOST . '/tests/fixtures/laravel-migrations';
    // Effective status, destructive gate, backfill gate, history digest.
    $expectations = [
        'additive.json' => ['ready', false, false, false],
        'destructive-confirmed.json' => ['confirmed', true, false, false],
        'backfill-confirmed.json' => ['confirmed', false, true, false],
        'rename-confirmed.json' => ['confirmed', true, false, true],
        'column-rename-confirmed.json' => ['confirmed', true, false, true],
    ];
    $goldens = preg_grep('/\.json$/D', scandir("$root/golden"));
    requireCase(count($goldens) === count($expectations), 'missing-goldens', array_values($goldens));
    foreach ($goldens as $file) {
        requireCase(isset($expectations[$file]), 'unknown-golden', $file);
        $plan = $input->canonicalFixture("$root/golden/$file");
        $actual = [$plan->effectiveStatus, $plan->gated, $plan->backfillGated, !empty($plan->historyDigest)];
        requireCase($actual === $expectations[$file], "golden:$file:semantics", $actual);
        requireCase(!($plan->effectiveStatus === 'ready' && $plan->gated), 'ready-with-destructive', $file);
    }

    $signals = [
        'unknown-field' => fn($key, $path) => $key === 'additionalProperties',
        'unknown-operation-kind' => fn($key, $path) => $key === 'enum' && in_array('kind', $path, true),
        'wrong-schema-version' => fn($key, $path) => in_array($key, ['const', 'enum'], true)
            && end($path) === 'schemaVersion',
        'bad-plan-id-shape' => fn($key, $path) => $key === 'pattern' && in_array('planId', $path, true),
    ];
    $count = 0;
    foreach (scandir("$root/invalid") as $file) {
        if (!str_ends_with($file, '.json') || str_ends_with($file, '.expect.json')) {
            continue;
        }
        $name = basename($file, '.json');
        $expect = document("$root/invalid/$name.expect.json");
        requireCase($expect->rule === 'schema', "invalid:$name:rule", $expect->rule);
        requireCase(isset($signals[$expect->detail]), "invalid:$name:expectation", $expect->detail);
        $input->reject("invalid:$name", document("$root/invalid/$file"), $signals[$expect->detail]);
        ++$count;
    }
    requireCase($count > 0, 'no-invalid-vectors');
    return ['validator' => 'opis/json-schema@' . InstalledVersions::getPrettyVersion('opis/json-schema'),
        'goldens' => count($goldens), 'invalidVectors' => $count, 'ok' => true];
});
