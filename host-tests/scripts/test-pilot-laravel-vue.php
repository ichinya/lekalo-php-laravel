<?php
/** Run the contracted planner pilot in a provisioned Lekalo host. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use RuntimeException;
use function Lekalo\Tests\Host\run;

require_once __DIR__ . '/lib/laravel-json.php';

const PILOT = 'pilot-laravel-vue';
const VENDOR = 'tests/fixtures/php-laravel/planner';

if (!is_file(HOST . '/' . VENDOR . '/vendor/autoload.php')) {
    fwrite(STDERR, prettyJson([
        'ok' => false, 'gate' => PILOT, 'reason' => 'vendor-missing',
        'detail' => 'provision the planner fixture vendor tree first: composer install --no-interaction --prefer-dist --no-scripts --working-dir ' . VENDOR,
    ]));
    exit(1);
}

require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

function available(array $command): bool
{
    try {
        return run($command, HOST, seconds: 30)[0] === 0;
    } catch (RuntimeException) {
        return false;
    }
}

function pilotSteps(): iterable
{
    yield 'model-neutrality' => [
        'the semantic planner model carries no target-specific concepts',
        ['cargo', 'run', '--quiet', '--locked', '--manifest-path', 'scripts/contracts/Cargo.toml',
            '--bin', 'foundation-contract-gates', '--', 'planner-model-neutrality'],
    ];
    yield 'observed-baseline' => [
        'the Node observed baseline is digest-pinned and still current',
        ['node', 'tests/external/lekalo-typescript/scripts/test-observed-baseline.mjs'],
    ];
    yield 'php-laravel-operations' => [
        'command/query/policy/storage bindings generate and verify (13 stages)',
        [PHP_BINARY, 'scripts/test-php-laravel-operations.php'],
    ];
    yield 'php-laravel-routes' => [
        'the HTTP/OpenAPI projection serves the runtime battery (9 stages)',
        [PHP_BINARY, 'scripts/test-php-laravel-routes.php'],
    ];
    yield 'php-laravel-ui' => [
        'the generated/checked TS client, the maintained Vue screen, and the E2E bindings (6 stages)',
        ['node', 'tests/external/lekalo-typescript/scripts/test-planner-ui.mjs'],
    ];
    $mago = [PHP_BINARY, 'scripts/test-mago-integration.php'];
    $role = 'the Mago analysis gate (fake suite; set LEKALO_MAGO for the real toolchain)';
    yield 'mago' => [$role, [...$mago, '--fake']];
    // An explicit override must reach the real suite even if it is broken.
    $override = getenv('LEKALO_MAGO');
    if ($override === false ? available(['mago', '--version']) : $override !== '') {
        yield 'mago-real' => [
            $role . ' (real toolchain)',
            [...$mago, '--real', '--require-available'],
        ];
    }
    yield 'php-laravel-native-gates' => [
        'the Composer/Laravel native gate planning battery (zero-spawn legs)',
        [PHP_BINARY, 'scripts/test-php-laravel-native-gates.php'],
    ];
    yield 'php-laravel-scenario-tests' => [
        'the portable corpus executes under the pinned Testo/Laratesto stack (6 scenarios)',
        [PHP_BINARY, 'scripts/test-php-laravel-scenario-tests.php'],
    ];
    yield 'php-laravel-parity' => [
        'the neutral node/laravel equivalence over the same corpus (6 scenarios)',
        [PHP_BINARY, 'scripts/test-php-laravel-parity.php'],
    ];
}

$note = available(['node', '--require', 'ajv/dist/2020.js', '-']) ? ''
    : ' (warning: ajv is not reachable through NODE_PATH - the ui leg will refuse; provision Ajv 8.20.0, TypeScript, Vue, vue-tsc, and @vue/compiler-sfc outside the checkout as CI does)';
$results = [];
foreach (pilotSteps() as $name => [$role, $command]) {
    $start = hrtime(true);
    try {
        [$exit, $stdout, $stderr] = run($command, HOST, seconds: 900, maxOutputBytes: 64 * 1024 * 1024);
    } catch (RuntimeException $error) {
        [$exit, $stdout, $stderr] = [1, '', $error->getMessage()];
    }
    $ms = intdiv(hrtime(true) - $start, 1_000_000);
    $ok = $exit === 0;
    $results[] = ['leg' => $name, 'ok' => $ok, 'duration_ms' => $ms];
    printf("%s - %s (%.1Fs): %s\n", $ok ? 'ok' : 'FAIL', $name, $ms / 1000, $role);
    if (!$ok) {
        $lines = explode("\n", trim($stdout . $stderr));
        echo implode("\n", array_slice($lines, -15)), "\n";
        fwrite(STDERR, prettyJson([
            'ok' => false, 'gate' => PILOT, 'failures' => 1, 'results' => $results, 'note' => $note,
        ]));
        exit(1);
    }
}
echo prettyJson(['ok' => true, 'gate' => PILOT, 'legs' => count($results), 'results' => $results, 'note' => $note]);
