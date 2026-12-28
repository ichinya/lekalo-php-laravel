<?php
declare(strict_types=1);
define('ADAPTER_ID', 'lekalo-target-php-laravel');
define('TARGET_TOKEN', 'php-laravel');
// Fail before loading the planner if the caller omitted process restrictions.
foreach (['proc_open', 'exec', 'shell_exec', 'system', 'passthru', 'popen', 'pcntl_exec'] as $function) {
    if (function_exists($function)) {
        fwrite(STDERR, "Driver requires disabled process functions\n");
        exit(1);
    }
}
$repo = dirname(__DIR__, 2);
require $repo . '/tests/external/lekalo-php/src/analyzer.php';
require $repo . '/tests/external/lekalo-php/src/strict-profile.php';
require $repo . '/tests/external/lekalo-php/src/kernel.php';
require $repo . '/tests/external/lekalo-php/src/provider.php';
require $repo . '/tests/external/lekalo-php-laravel/src/native-policy.php';
require $repo . '/tests/external/lekalo-php-laravel/src/native-plan.php';
require $repo . '/tests/external/lekalo-php-laravel/src/laravel-provider.php';
$operation = $argv[1];
$sandbox = $argv[2];
if (!chdir($sandbox)) { exit(1); }
if ($operation === 'plan') {
    $request = json_decode(file_get_contents($argv[3]), true, 64, JSON_THROW_ON_ERROR);
    try {
        $envelope = dispatch($request);
    } catch (RequestRefusal $refusal) {
        echo json_encode(['envelope' => ['status' => 'refused', 'code' => $refusal->getMessage()], 'plan' => null]), "\n";
        exit(0);
    }
    $plan = native_last_plan();
    echo json_encode(['envelope' => $envelope, 'plan' => $plan], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
if ($operation === 'decoder') {
    // The hostile Composer script decoder probes (research doc section 3):
    // every probe must be refused with its bounded reason.
    $probes = [
        ['interpolation-dollar', ['gate:x' => '@php echo \$HOME'], 'script-shell-syntax'],
        ['interpolation-percent', ['gate:x' => '@php echo %PATH%'], 'script-shell-syntax'],
        ['composer-dispatch', ['gate:x' => '@composer install'], 'script-package-manager'],
        ['composer-invocation', ['gate:x' => 'composer update'], 'script-package-manager'],
        ['install-subcommand', ['gate:x' => '@php composer.phar install'], 'script-package-manager'],
        ['networked-artisan', ['gate:x' => '@php artisan serve'], 'script-network-or-interactive'],
        ['interactive-artisan', ['gate:x' => '@php artisan tinker'], 'script-network-or-interactive'],
        ['env-assignment', ['gate:x' => 'FOO=1 @php bin/console'], 'script-package-manager'],
        ['redirect', ['gate:x' => '@php bin/a > out.txt'], 'script-shell-syntax'],
        ['flag-leaf', ['gate:x' => '@php --version'], 'script-program-path'],
        ['inline-program', ['gate:x' => '@php -v'], 'script-program-path'],
    ];
    $failures = [];
    foreach ($probes as [$name, $scripts, $expected]) {
        $decoded = php_decode_composer_script($scripts, 'gate:x');
        if (($decoded['ok'] ?? true) || ($decoded['reason'] ?? '') !== $expected) {
            $failures[] = $name . ':' . ($decoded['reason'] ?? 'accepted');
        }
    }
    // Cycles: a -> b -> a must be refused, never spun.
    $decoded = php_decode_composer_script(['a' => '@b', 'b' => '@a'], 'a');
    if (($decoded['ok'] ?? true) || ($decoded['reason'] ?? '') !== 'script-cycle') {
        $failures[] = 'cycle:' . ($decoded['reason'] ?? 'accepted');
    }
    // A valid literal recipe still decodes.
    $decoded = php_decode_composer_script(['gate:ok' => '@php vendor/bin/testo run --config testo.php'], 'gate:ok');
    if (!($decoded['ok'] ?? false) || $decoded['commands'] !== [['php', 'vendor/bin/testo', 'run', '--config', 'testo.php']]) {
        $failures[] = 'valid-literal:' . ($decoded['reason'] ?? json_encode($decoded['commands'] ?? null));
    }
    echo json_encode(['ok' => $failures === [], 'failures' => $failures]), "\n";
    exit(0);
}
if ($operation === 'policy-probes') {
    // The confirmation-level refusals: drift and argv mismatch, each
    // against the real manifest bytes of this sandbox.
    $policy = json_decode(file_get_contents($argv[3]), true, 64, JSON_THROW_ON_ERROR);
    $manifestBytes = file_get_contents('composer.json');
    $manifest = json_decode($manifestBytes, true, 64, JSON_THROW_ON_ERROR);
    $failures = [];
    // 1. Manifest drift: a stale custody digest refuses.
    $confirmation = $policy['confirmations'][0];
    $confirmation['manifest_digest'] = 'sha256:' . str_repeat('e', 64);
    $joined = php_verify_one_confirmation($confirmation, '.=' . $manifest['name'], 'sha256:' . hash('sha256', $manifestBytes), $manifest['scripts'], 'native_read_project_bytes');
    if (($joined['ok'] ?? true) || ($joined['reason'] ?? '') !== 'manifest-digest-drift') {
        $failures[] = 'manifest-drift:' . ($joined['reason'] ?? 'accepted');
    }
    // 2. Argv mismatch: the policy argv is verified, never copied.
    $confirmation = $policy['confirmations'][2];
    $confirmation['argv'] = ['php', 'vendor/bin/mago', 'analyze', '--invented-flag'];
    $joined = php_verify_one_confirmation($confirmation, '.=' . $manifest['name'], 'sha256:' . hash('sha256', $manifestBytes), $manifest['scripts'], 'native_read_project_bytes');
    if (($joined['ok'] ?? true) || !str_starts_with($joined['reason'] ?? '', 'argv-mismatch')) {
        $failures[] = 'argv-mismatch:' . ($joined['reason'] ?? 'accepted');
    }
    echo json_encode(['ok' => $failures === [], 'failures' => $failures]), "\n";
    exit(0);
}
if ($operation === 'fallback') {
    // The explicit release-full fallback: a checked rule with a recorded
    // digest expands the selection to the full confirmed inventory.
    $policy = json_decode(file_get_contents($argv[3]), true, 64, JSON_THROW_ON_ERROR);
    $policy['fallback_rule'] = ['mode' => 'release-full', 'rule_digest' => 'sha256:' . str_repeat('7', 64)];
    $digestInput = $policy;
    unset($digestInput['policy_digest']);
    $policy['policy_digest'] = php_domain_digest(PHP_POLICY_DIGEST_DOMAIN, $digestInput);
    $verification = php_verify_confirmations($policy, 'native_read_project_bytes');
    if (!$verification['ok']) {
        echo json_encode(['ok' => false, 'reason' => $verification['unverifiable'][0] ?? 'unverifiable']), "\n";
        exit(0);
    }
    $selection = json_decode(file_get_contents('.lekalo/import/native-selection.json'), true, 64, JSON_THROW_ON_ERROR);
    $composer = json_decode(file_get_contents('composer.json'), true, 64, JSON_THROW_ON_ERROR);
    $request = json_decode(file_get_contents($argv[4] ?? ''), true, 64, JSON_THROW_ON_ERROR);
    $native = $request['native_request'];
    $custody = [
        'input_manifest_digest' => $native['input_manifest_digest'],
        'tool_catalog_digest' => php_tool_catalog_digest($verification['tool_catalog']),
        'capability_snapshot_digest' => $native['capability_snapshot_digest'],
        'scan_ref' => $native['scan_ref']['digest'],
        'observed_ref' => $native['observed_ref']['digest'] ?? 'sha256:' . str_repeat('0', 64),
        'profile_id' => 'default',
        'profile_digest' => 'sha256:' . hash('sha256', 'default@php-laravel'),
        'adapter_identity' => adapter_identity(),
    ];
    try {
        $plan = php_build_native_plan([
            'composer' => $composer,
            'composer_lock_state' => 'absent',
            'composer_lock_digest' => null,
            'policy' => $policy,
            'confirmed' => $verification['confirmed'],
            'tool_catalog' => $verification['tool_catalog'],
            'changes' => $native['changes'],
            'selection_manifest' => $selection,
            'custody' => $custody,
        ]);
        echo json_encode(['ok' => true, 'plan' => $plan], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    } catch (PhpPlanRefusal $refusal) {
        echo json_encode(['ok' => false, 'reason' => $refusal->getMessage()]), "\n";
    }
    exit(0);
}
fwrite(STDERR, 'unknown operation ' . $operation . "\n");
exit(1);
