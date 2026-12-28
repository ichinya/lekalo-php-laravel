<?php
/** Issue #58. Type generation, lifecycle, evidence and projection refusals. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-generation.php';

const FIXTURES = HOST . '/tests/fixtures/php-laravel/types';
const SCAFFOLD = 'app/lekalo-types';
const CHECKED = 'lekalo/types/planner-checked.types.json';
const TYPE_MAP = TYPES . '/types.map.json';
const OBSERVED = '.lekalo/import/observed/types-evidence.json';

function typeFiles(string $fixture = 'planner', string $ir = MINIMAL_IR, string $input = TYPE_INPUT): array
{
    $bytes = file_get_contents($ir);
    $doc = document(FIXTURES . "/inputs/$fixture.types.json");
    $doc->irDigest = digest($bytes);
    return [IR_PATH => $bytes, $input => canonical($doc) . "\n"];
}

function typeRequest(string $seed, string $input = TYPE_INPUT): array
{
    return request('generate', $seed, $input) + ['dry_run' => true];
}

function checkGoldens(Project $project, object $dry, object $apply, bool $regen): void
{
    $version = document(MANIFEST)->adapter->version;
    requireCase(in_array($version, ['0.2.0', '0.8.0', '0.9.0'], true), 'unapproved-type-golden', $version);
    $home = FIXTURES . '/goldens';
    $previous = document("$home/digests.json")->files;
    $path = $version === '0.2.0' ? "$home/digests.json" : "$home/digests.product-$version.json";
    $expected = array_keys((array) $previous);
    $actual = [];
    foreach ($expected as $relative) {
        $bytes = $project->read(TYPES . "/$relative");
        $actual[$relative] = digest($bytes);
        // A producer version bump may change only the header and sidecar version.
        $normalized = str_replace(
            ["php-laravel@$version", "\"version\":\"$version\""],
            ['php-laravel@0.2.0', '"version":"0.2.0"'],
            $bytes,
        );
        requireCase(digest($normalized) === $previous->$relative, 'predecessor-drift', $relative);
    }
    requireCase(count($dry->writes) === count($expected) && count($apply->writes) >= count($dry->writes),
        'type-write-count', count($dry->writes));
    if ($regen && $version !== '0.2.0' && !file_exists($path)) {
        $reference = document("$home/digests.product-0.8.0.json");
        $text = prettyJson(['schemaVersion' => $reference->schemaVersion, 'irDigest' => $reference->irDigest,
            'files' => $actual], 4);
        requireCase(file_put_contents($path, $text) === strlen($text), 'write-golden', $path);
    }
    $golden = document($path)->files;
    requireCase(array_keys((array) $golden) === $expected, 'golden-inventory');
    foreach ($actual as $relative => $digest) {
        requireCase($digest === $golden->$relative, 'golden-drift', $relative);
    }
}

function mapping(Project $project): void
{
    $sidecar = document("$project->root/" . TYPE_MAP);
    $types = array_column($sidecar->types, null, 'semanticId');
    $fields = array_column($types['planner.task']->fields, null, 'name');
    requireCase($fields['task_id']->property === 'taskId', 'wire-name');
    requireCase($fields['task_id']->presence === 'required-nonnull'
        && $fields['due']->presence === 'optional-nullable'
        && $fields['window']->presence === 'optional-nonnull', 'task-presence');
    $payload = array_column($types['planner.task_focused']->fields, 'presence', 'name');
    $command = array_column($types['planner.focus_task']->fields, 'presence', 'name');
    requireCase($payload['focused_at'] === 'optional-nonnull' && $command['task_id'] === 'required-nonnull', 'presence');
    $task = $types['planner.task_id'];
    $user = $types['notify.user_id'];
    requireCase($task->fqn !== $user->fqn && $task->base === 'uuid' && $user->base === 'uuid', 'nominal-uuid');
    requireCase(array_column($types['planner.task_state']->values, 'value') === ['backlog', 'focused', 'done'], 'enum-order');

    $codec = $project->read(TYPES . '/planner/task_dto_codec.php');
    requireCase(str_contains($codec, "'task_id'") && str_contains($codec, 'strict_types=1'), 'wire-codec');
    $classmap = $project->read(TYPES . '/classmap.php');
    requireCase(str_contains($classmap, 'Lekalo\\\\Generated\\\\Types\\\\Planner\\\\TaskId')
        && str_contains($classmap, 'Lekalo\\\\Generated\\\\Types\\\\Notify\\\\UserId'), 'type-classmap');
}

function checkClean(Project $project, string $seed): void
{
    // Type ownership is tracked in the core. The wire plan must not delete these files.
    $plan = $project->call(request('plan-clean', $seed, targeted: false));
    foreach ($plan->writes as $entry) {
        requireCase(!str_starts_with($entry->path, TYPES . '/') && !str_starts_with($entry->path, SCAFFOLD . '/'),
            'clean-type-path', $entry);
    }
}

function managed(Suite $suite, Project $project, bool $regen): void
{
    $suite->step('managed generation matches the committed golden digests', function () use ($project, $regen) {
        [$dry, $apply] = $project->generate(TYPE_INPUT, 'managed-a');
        checkGoldens($project, $dry, $apply, $regen);
        $stale = 'lekalo/types/stale.types.json';
        $project->write($stale, canonical(document(FIXTURES . '/inputs/planner-stale-digest.types.json')) . "\n");
        $project->refuse(typeRequest('stale', $stale), 'types-input-digest');

        $invalid = document("$project->root/" . TYPE_INPUT);
        $invalid->policy = (object) ['custody' => 'best-effort'];
        $unknown = 'lekalo/types/unknown-custody.types.json';
        $project->write($unknown, canonical($invalid) . "\n");
        $project->refuse(typeRequest('unknown-custody', $unknown), 'types-input-shape');
    });

    $suite->step('two clean roots emit identical bytes, sidecars, and plan ids', function () use ($project) {
        project(typeFiles(), function (Project $other) use ($project) {
            [$second] = $other->generate(TYPE_INPUT, 'managed-b');
            $first = $project->call(typeRequest('dry-managed-a'));
            requireCase(canonical($first->writes) === canonical($second->writes), 'different-writes');
            requireCase($first->evidence->plan_id === $second->evidence->plan_id, 'different-plan-id');
            requireCase($project->read(TYPE_MAP) === $other->read(TYPE_MAP), 'different-sidecars');
            $map = document("$project->root/" . TYPE_MAP);
            requireCase($map->custody === 'managed' && $map->namespacePrefix === 'Lekalo\Generated\Types'
                && $map->digests->ir === digest(file_get_contents(MINIMAL_IR)), 'sidecar-identity');
        });
    });

    $suite->step('wire names stay verbatim and nominal ids stay distinct', fn() => mapping($project));

    $suite->step('drift is a finding and clean removes exactly the managed types', function () use ($project) {
        requireCase($project->findings('verify', TYPE_INPUT, 'verify-clean-verify') === [], 'verify-generated');
        $target = TYPES . '/planner/task_dto.php';
        $original = $project->read($target);
        $project->write($target, $original . "\n// tampered\n");
        $findings = $project->findings('verify', TYPE_INPUT, 'verify-drift-verify');
        requireCase((bool) array_filter($findings, fn($f) => str_ends_with($f->path, 'task_dto.php')
            && $f->code === 'php-types.drift' && $f->detail === 'drifted'), 'drift-finding', $findings);
        requireCase($project->findings('validate', TYPE_INPUT, 'validate-validate') === [], 'valid-mapping');
        $project->write($target, $original);
        $project->refuse(request('plan-clean', 'plan-clean', TYPE_INPUT), 'ir-path');
        checkClean($project, 'plan-clean-wire');
    });
}

function scaffold(Project $project): void
{
    $foreign = SCAFFOLD . '/planner/task_state.php';
    $project->write($foreign, "<?php\n// user's own class\n");
    $project->refuse(typeRequest('scaffold-refused'), 'types-scaffold-unowned');
    $project->remove($foreign);

    [$first] = $project->generate(TYPE_INPUT, 'scaffold-first');
    $dto = SCAFFOLD . '/planner/task_dto.php';
    requireCase(count($first->writes) > 0 && is_file("$project->root/$dto")
        && is_file("$project->root/" . SCAFFOLD . '/types.map.json'), 'scaffold-emission');
    $second = $project->call(typeRequest('scaffold-second'));
    requireCase($second->writes === [], 'scaffold-rewritten', $second->writes);
    $project->write($dto, $project->read($dto) . "\n// user edit\n");
    requireCase($project->findings('verify', TYPE_INPUT, 'verify-scaffold-edit') === [], 'scaffold-user-edit');
    $project->remove($dto);
    $findings = $project->findings('verify', TYPE_INPUT, 'verify-scaffold-missing');
    requireCase((bool) array_filter($findings, fn($f) => $f->code === 'php-types.scaffold-missing'
        && str_ends_with($f->path, 'task_dto.php')), 'missing-scaffold-finding', $findings);
    checkClean($project, 'scaffold-plan-clean');
}

function observedTypes(Project $project): object
{
    $map = document("$project->root/" . TYPE_MAP);
    $classes = [];
    foreach ($map->types as $entry) {
        $path = TYPES . '/' . $entry->path;
        $record = (object) [
            'semanticId' => $entry->semanticId, 'fqn' => $entry->fqn, 'path' => $path,
            'sourceDigest' => digest($project->read($path)), 'kind' => $entry->kind, 'codec' => $entry->codec,
        ];
        if (isset($entry->values)) {
            $record->enumCases = array_map(fn($v) => (object) ['case' => $v->case, 'value' => $v->value], $entry->values);
        }
        if (isset($entry->fields)) {
            $record->properties = array_map(fn($f) => (object) ['name' => $f->property, 'type' => 'T'], $entry->fields);
        }
        $classes[] = $record;
    }
    return (object) ['schemaVersion' => 'lekalo/php-types-evidence/v0.4.0',
        'identity' => 'dev.lekalo.php-types-evidence@0.4.0', 'classes' => $classes];
}

function hasFinding(array $findings, string $code, string $detail = ''): void
{
    foreach ($findings as $finding) {
        if ($finding->code === $code && str_contains($finding->detail ?? '', $detail)) {
            return;
        }
    }
    throw new GateFailure($code, [$detail, $findings]);
}

function checkedTypes(Project $project): void
{
    $dry = $project->call(typeRequest('checked-absent', CHECKED), 'php-types.binding-missing');
    requireCase($dry->error->class === 'invalid', 'checked-error', $dry);
    $absent = $project->findings('validate', CHECKED, 'validate-checked-absent-validate');
    hasFinding($absent, 'php-types.binding-missing');
    requireCase(count($absent) === 13, 'missing-binding-count', count($absent));

    // Use real generated classes as the observer's input, then vary one fact at a time.
    $project->write(TYPE_INPUT, typeFiles()[TYPE_INPUT]);
    $project->generate(TYPE_INPUT, 'checked-managed');
    $baseline = canonical(observedTypes($project));
    $project->write(OBSERVED, $baseline . "\n");
    requireCase($project->findings('validate', CHECKED, 'checked-conforming') === [], 'conforming-evidence');

    $stale = json_decode($baseline, false, 512, JSON_THROW_ON_ERROR);
    foreach ($stale->classes as $record) {
        $record->sourceDigest = 'sha256:' . str_repeat('f', 64);
    }
    $project->write(OBSERVED, canonical($stale) . "\n");
    hasFinding($project->findings('validate', CHECKED, 'validate-checked-stale'),
        'php-types.binding-mismatch', 'stale-source-digest');

    $diverging = json_decode($baseline, false, 512, JSON_THROW_ON_ERROR);
    $state = array_column($diverging->classes, null, 'semanticId')['planner.task_state'];
    foreach ($state->enumCases as $case) {
        if ($case->case === 'Backlog') {
            $case->value = 'queued';
        }
    }
    $project->write(OBSERVED, canonical($diverging) . "\n");
    hasFinding($project->findings('validate', CHECKED, 'validate-checked-diverging'),
        'php-types.binding-mismatch', 'enum-cases-diverge');

    $ambiguous = json_decode($baseline, false, 512, JSON_THROW_ON_ERROR);
    $ambiguous->classes[] = $ambiguous->classes[0];
    $project->write(OBSERVED, canonical($ambiguous) . "\n");
    hasFinding($project->findings('validate', CHECKED, 'validate-checked-ambiguous'), 'php-types.binding-ambiguous');
}

function invalidInputs(Suite $suite): void
{
    $home = FIXTURES . '/inputs/ir';
    foreach ([
        'recursive codec cycle' => ['recursive.ir.json', 'recursive-codec-unsupported'],
        'normalization collision' => ['collision.ir.json', 'name-collision'],
        'default metadata' => ['default-metadata.ir.json', 'default-unsupported'],
        'enum-level default metadata' => ['enum-default.ir.json', 'default-unsupported'],
    ] as $name => [$file, $reason]) {
        $suite->step("$name refuses with the bounded reason and zero writes", function () use ($home, $file, $reason) {
            project(typeFiles(ir: "$home/$file"), function (Project $project) use ($reason) {
                $code = 'php-types.mapping-unsupported';
                $dry = $project->call(typeRequest("unsupported-$reason"), $code);
                requireCase($dry->error->class === 'invalid' && str_contains($dry->error->message, $reason), $reason, $dry);
                hasFinding($project->findings('validate', TYPE_INPUT, "validate-unsupported-$reason"), $code, $reason);
            });
        });
    }
    foreach ([
        'a structured definition without its field list' => 'missing-fields.ir.json',
        'a definition id with an illegal spelling' => 'bad-id.ir.json',
        'a definition id with the wrong segment count' => 'deep-id.ir.json',
    ] as $name => $file) {
        $suite->step("$name is a bounded types-ir-shape refusal", function () use ($home, $file) {
            project(typeFiles(ir: "$home/$file"), fn($p) => $p->refuse(typeRequest("shape-$file"), 'types-ir-shape'));
        });
    }
}

gate(function () use ($argv): array {
    $suite = new Suite();
    project(typeFiles(), fn($p) => managed($suite, $p, in_array('--regen-goldens', $argv, true)));
    $suite->step('scaffold-once emits once, keeps user bytes, and refuses unowned paths',
        fn() => project(typeFiles('planner-scaffold'), scaffold(...)));
    $suite->step('checked custody is strict: absent evidence can never pass',
        fn() => project(typeFiles('planner-checked', input: CHECKED), checkedTypes(...)));
    invalidInputs($suite);
    return $suite->result('php-laravel-types');
});
