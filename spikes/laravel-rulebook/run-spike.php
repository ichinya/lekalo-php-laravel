#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Conformance spike runner for mathiasonea/laravel-rulebook@0.3.0 against
 * Lekalo Temporal Business Decisions contracts (ichinya/lekalo-php-laravel#2).
 *
 * Usage:
 *   composer install --working-dir spikes/laravel-rulebook --no-interaction --no-scripts
 *   php spikes/laravel-rulebook/run-spike.php
 *
 * Optional live parity check against the Lekalo CLI reference evaluator:
 *   LEKALO_BIN=/path/to/lekalo LEKALO_REPO=/path/to/lekalo php spikes/laravel-rulebook/run-spike.php
 */

$vendorAutoload = __DIR__ . '/vendor/autoload.php';
$overrideRulebookSrc = getenv('RULEBOOK_SRC') ?: null;

if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} elseif ($overrideRulebookSrc !== null && is_dir($overrideRulebookSrc)) {
    // Minimal PSR-4 loader for running against a pinned extracted v0.3.0 tarball
    // without global Composer installed (CI uses real `composer install`).
    spl_autoload_register(static function (string $class) use ($overrideRulebookSrc): void {
        $prefixes = [
            'MathiasOnea\\Rulebook\\' => rtrim($overrideRulebookSrc, '/') . '/',
            'Lekalo\\TemporalSpike\\' => __DIR__ . '/src/',
        ];
        foreach ($prefixes as $prefix => $baseDir) {
            if (str_starts_with($class, $prefix)) {
                $rel = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                $path = $baseDir . $rel;
                if (is_file($path)) {
                    require_once $path;
                }
            }
        }
    });

    if (! interface_exists(\Illuminate\Contracts\Container\Container::class)) {
        eval('namespace Illuminate\Contracts\Container; interface Container { public function make($abstract, array $parameters = []); }');
    }
} else {
    fwrite(STDERR, "Missing vendor/autoload.php. Run: composer install --working-dir spikes/laravel-rulebook\n");
    exit(2);
}

require_once __DIR__ . '/src/VehiclePricingFixture.php';
require_once __DIR__ . '/src/LekaloRulebookBridge.php';

use Illuminate\Contracts\Container\Container;
use Lekalo\TemporalSpike\ConfigurableRulebook;
use Lekalo\TemporalSpike\Ev2025PriceRule;
use Lekalo\TemporalSpike\Ev2026FeeWaivedNullRule;
use Lekalo\TemporalSpike\Ev2026PriceRule;
use Lekalo\TemporalSpike\Ev2026PromoConflictRule;
use Lekalo\TemporalSpike\FaultyDependencyPriceRule;
use Lekalo\TemporalSpike\GermanyStandardPriceRule;
use Lekalo\TemporalSpike\GlobalDefaultPriceRule;
use Lekalo\TemporalSpike\ImplicitClassKeyRule;
use Lekalo\TemporalSpike\LekaloRulebookBridge;
use Lekalo\TemporalSpike\MutableDependencyEv2025Rule;
use Lekalo\TemporalSpike\MutableTariffStore;
use Lekalo\TemporalSpike\PricingContext;
use Lekalo\TemporalSpike\VehicleSubject;
use MathiasOnea\Rulebook\Exceptions\InvalidValidityPeriod;
use MathiasOnea\Rulebook\Periods\ValidityPeriod;
use MathiasOnea\Rulebook\Resolution\RuleResolver;

final class SpikeContainer implements Container
{
    /** @param array<class-string, object> $singletons */
    public function __construct(private array $singletons = []) {}

    public function make($abstract, array $parameters = []): mixed
    {
        if (isset($this->singletons[$abstract])) {
            return $this->singletons[$abstract];
        }
        return new $abstract();
    }

    public function bound($abstract): bool { return isset($this->singletons[$abstract]); }
    public function alias($abstract, $alias): void {}
    public function tag($abstracts, $tags): void {}
    public function tagged($tag): iterable { return []; }
    public function bind($abstract, $concrete = null, $shared = false): void {}
    public function bindMethod($method, $callback): void {}
    public function bindIf($abstract, $concrete = null, $shared = false): void {}
    public function singleton($abstract, $concrete = null): void {}
    public function singletonIf($abstract, $concrete = null): void {}
    public function scoped($abstract, $concrete = null): void {}
    public function scopedIf($abstract, $concrete = null): void {}
    public function extend($abstract, Closure $closure): void {}
    public function instance($abstract, $instance): mixed { return $this->singletons[$abstract] = $instance; }
    public function addContextualBinding($concrete, $abstract, $implementation): void {}
    public function when($concrete): mixed { return null; }
    public function factory($abstract): Closure { return fn () => $this->make($abstract); }
    public function flush(): void { $this->singletons = []; }
    public function call($callback, array $parameters = [], $defaultMethod = null): mixed { return null; }
    public function resolved($abstract): bool { return false; }
    public function beforeResolving($abstract, ?Closure $callback = null): void {}
    public function resolving($abstract, ?Closure $callback = null): void {}
    public function afterResolving($abstract, ?Closure $callback = null): void {}
    public function get(string $id): mixed { return $this->make($id); }
    public function has(string $id): bool { return class_exists($id); }
}

function assertEq(mixed $actual, mixed $expected, string $label): void
{
    $same = is_array($actual) && is_array($expected)
        ? LekaloRulebookBridge::canonicalJson($actual) === LekaloRulebookBridge::canonicalJson($expected)
        : $actual === $expected;
    if (! $same) {
        fwrite(STDERR, sprintf(
            "FAIL [%s]:\n  expected: %s\n  actual:   %s\n",
            $label,
            json_encode($expected, JSON_UNESCAPED_SLASHES),
            json_encode($actual, JSON_UNESCAPED_SLASHES),
        ));
        exit(1);
    }
}

function assertTrue(bool $cond, string $label): void
{
    if (! $cond) {
        fwrite(STDERR, "FAIL [{$label}]: expected true\n");
        exit(1);
    }
}

$passed = 0;
$record = static function (string $name) use (&$passed): void {
    $passed++;
    echo "PASS: {$name}\n";
};

$meta = [
    'decisionSetId' => 'fleet.vehicle_pricing',
    'decisionSetDigest' => 'sha256:' . str_repeat('c', 64),
    'policyVersion' => '2026.1',
    'implementationRevision' => 'spike:laravel-rulebook@0.3.0',
    'outcomeKind' => 'money',
    'outcomeNullable' => false,
    'outcomeCurrency' => 'EUR',
    'rulePolicyVersions' => [
        'pricing.global_default' => '1.0',
        'pricing.de_standard' => '1.0',
        'pricing.ev_2025' => '2025.1',
        'pricing.ev_2026' => '2026.1',
        'pricing.ev_2026_promo' => '2026.1',
        'pricing.ev_2026_waived' => '2026.1',
    ],
];

$container = new SpikeContainer();
$resolver = new RuleResolver($container);
$standardRules = [
    GlobalDefaultPriceRule::class,
    GermanyStandardPriceRule::class,
    Ev2025PriceRule::class,
    Ev2026PriceRule::class,
];
$rulebook = new ConfigurableRulebook($resolver, $standardRules);
$evDe = new VehicleSubject(country: 'DE', powertrain: 'ev', customerEmail: 'pii@example.org');
$ctx = new PricingContext(channel: 'web');
$executedAt = '2026-06-15T12:00:00Z';

// 1. Invalid half-open intervals rejected (empty and inverted)
$rejectedEmpty = false;
try {
    ValidityPeriod::between(new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-01T00:00:00Z'));
} catch (InvalidValidityPeriod) {
    $rejectedEmpty = true;
}
assertTrue($rejectedEmpty, 'empty interval rejected');

$rejectedInverted = false;
try {
    ValidityPeriod::between(new DateTimeImmutable('2026-06-01T00:00:00Z'), new DateTimeImmutable('2026-01-01T00:00:00Z'));
} catch (InvalidValidityPeriod) {
    $rejectedInverted = true;
}
assertTrue($rejectedInverted, 'inverted interval rejected');
$record('1. half-open interval rejects empty and inverted bounds');

// 2. Boundaries (before / exactly at / after) + equivalent UTC offsets (+02:00, -05:00, Z) + shadowed fallback + skipped outside-validity
$before = LekaloRulebookBridge::evaluate($rulebook, $evDe, $ctx, '2024-12-31T23:59:59Z', $executedAt, $meta);
assertEq($before['resolution']['status'], 'winner', 'before 2025 winner');
assertEq($before['resolution']['winnerRuleId'], 'pricing.global_default', 'before 2025 fallback wins');
assertEq(count(array_filter($before['candidates'], static fn (array $c): bool => ! $c['evaluated'])), 3, '3 rules skipped outside validity before 2025');

$atUtc = LekaloRulebookBridge::evaluate($rulebook, $evDe, $ctx, '2026-01-01T00:00:00Z', $executedAt, $meta);
$atPlus2 = LekaloRulebookBridge::evaluate($rulebook, $evDe, $ctx, '2026-01-01T02:00:00+02:00', $executedAt, $meta);
$atMinus5 = LekaloRulebookBridge::evaluate($rulebook, $evDe, $ctx, '2025-12-31T19:00:00-05:00', $executedAt, $meta);

foreach (['UTC' => $atUtc, '+02:00' => $atPlus2, '-05:00' => $atMinus5] as $label => $rep) {
    assertEq($rep['timing']['effectiveAt'], '2026-01-01T00:00:00Z', "canonical UTC {$label}");
    assertEq($rep['resolution']['status'], 'winner', "winner {$label}");
    assertEq($rep['resolution']['winnerRuleId'], 'pricing.ev_2026', "2026 EV wins {$label}");
    assertEq($rep['resolution']['outcome'], ['kind' => 'money', 'value' => ['amount' => '360.00', 'currency' => 'EUR']], "360 EUR {$label}");

    $byId = [];
    foreach ($rep['candidates'] as $c) {
        $byId[$c['ruleId']] = $c;
    }
    assertEq($byId['pricing.ev_2025']['evaluated'], false, "ev_2025 not evaluated {$label}");
    assertEq($byId['pricing.ev_2025']['applicability'], 'outside-validity', "ev_2025 outside-validity {$label}");
    assertEq($byId['pricing.de_standard']['evaluated'], true, "de_standard evaluated {$label}");
    assertEq($byId['pricing.de_standard']['role'], 'shadowed', "de_standard shadowed {$label}");
    assertEq($byId['pricing.global_default']['role'], 'shadowed', "global_default shadowed {$label}");
}
$record('2. boundaries (before/at/after), offset equivalence (+02:00/-05:00/Z), shadowed fallbacks, outside-validity skip');

// 3. Rule registration permutation invariance + top-priority conflict preserves complete evaluation
$conflictRulesA = [...$standardRules, Ev2026PromoConflictRule::class];
$conflictRulesB = array_reverse($conflictRulesA);
$conflictA = LekaloRulebookBridge::evaluate(new ConfigurableRulebook($resolver, $conflictRulesA), $evDe, $ctx, '2026-06-01T00:00:00Z', $executedAt, $meta);
$conflictB = LekaloRulebookBridge::evaluate(new ConfigurableRulebook($resolver, $conflictRulesB), $evDe, $ctx, '2026-06-01T00:00:00Z', $executedAt, $meta);

assertEq($conflictA['resolution']['status'], 'conflict', 'conflict status');
assertEq($conflictA['resolution']['conflictingRuleIds'], ['pricing.ev_2026', 'pricing.ev_2026_promo'], 'canonical sorted conflicts');
assertEq($conflictA['resolution'], $conflictB['resolution'], 'permutation invariant resolution');
assertEq($conflictA['candidates'], $conflictB['candidates'], 'permutation invariant candidates');
assertEq(count($conflictA['candidates']), 5, 'full candidate breakdown preserved on conflict');
$record('3. registration permutation invariance and top-priority tie conflict with preserved evaluation');

// 4. Explicit no-match preserves full candidate breakdown
$noDefaultBook = new ConfigurableRulebook($resolver, [GermanyStandardPriceRule::class, Ev2025PriceRule::class, Ev2026PriceRule::class]);
$frSubject = new VehicleSubject(country: 'FR', powertrain: 'ice');
$noMatch = LekaloRulebookBridge::evaluate($noDefaultBook, $frSubject, $ctx, '2026-06-01T00:00:00Z', $executedAt, $meta);
assertEq($noMatch['resolution']['status'], 'no-match', 'no-match status');
assertEq($noMatch['resolution']['outcomePresent'], false, 'no-match outcomePresent false');
assertEq($noMatch['resolution']['outcome'], null, 'no-match outcome null');
assertEq(count($noMatch['candidates']), 3, 'full candidate breakdown preserved on no-match');
$record('4. explicit no-match preserves complete candidate explanation');

// 5. Legitimate null outcome distinct from no-match
$nullableMeta = array_merge($meta, ['outcomeNullable' => true]);
$nullableBook = new ConfigurableRulebook($resolver, [...$standardRules, Ev2026FeeWaivedNullRule::class]);
$nullWin = LekaloRulebookBridge::evaluate($nullableBook, $evDe, $ctx, '2026-06-01T00:00:00Z', $executedAt, $nullableMeta);
assertEq($nullWin['resolution']['status'], 'winner', 'nullable winner status');
assertEq($nullWin['resolution']['winnerRuleId'], 'pricing.ev_2026_waived', 'waived rule wins');
assertEq($nullWin['resolution']['outcomePresent'], true, 'nullable outcomePresent true');
assertEq($nullWin['resolution']['outcome'], ['kind' => 'null'], 'typed null outcome');
$record('5. legitimate null outcome distinct from non-applicability');

// 6. Operational dependency failure propagates (never degrades to does-not-apply or silently activates fallback)
// Also confirms M6: Rulebook aborts mid-loop so partial candidates are lost.
$faultBook = new ConfigurableRulebook($resolver, [GlobalDefaultPriceRule::class, FaultyDependencyPriceRule::class]);
$faultRep = LekaloRulebookBridge::evaluate($faultBook, $evDe, $ctx, '2026-06-01T00:00:00Z', $executedAt, $meta);
assertEq($faultRep['resolution']['status'], 'operational-error', 'operational-error status');
assertEq($faultRep['resolution']['winnerRuleId'], null, 'fallback NOT activated on operational error');
assertEq($faultRep['resolution']['outcomePresent'], false, 'no outcome on operational error');
assertEq($faultRep['unsupportedCapabilities'], ['rulebook:partial-candidate-trace-on-exception'], 'M6 explicitly reported');
$record('6. operational failure never activates fallback and explicitly reports M6 mid-loop abort limitation');

// 7. Reject PHP class-coupled default Rule::key()
$implicitRejected = false;
try {
    LekaloRulebookBridge::evaluate(new ConfigurableRulebook($resolver, [ImplicitClassKeyRule::class]), $evDe, $ctx, '2026-06-01T00:00:00Z', $executedAt, $meta);
} catch (InvalidArgumentException) {
    $implicitRejected = true;
}
assertTrue($implicitRejected, 'implicit FQCN key rejected');
$record('7. enforces semantic IDs independent of PHP class names');

// 8. Demonstrates mutable dependency drift on historical recalculation vs immutable snapshot
$store = new MutableTariffStore('320.00');
$mutContainer = new SpikeContainer([
    MutableDependencyEv2025Rule::class => new MutableDependencyEv2025Rule($store),
]);
$mutBook = new ConfigurableRulebook(new RuleResolver($mutContainer), [MutableDependencyEv2025Rule::class]);
$nativeBefore = $mutBook->evaluateAt($evDe, new DateTimeImmutable('2025-07-01T10:00:00Z'), $ctx);
$evalBefore = LekaloRulebookBridge::evaluate($mutBook, $evDe, $ctx, '2025-07-01T10:00:00Z', $executedAt, $meta);
$snapshot = LekaloRulebookBridge::toLekaloSnapshot(
    $nativeBefore,
    $evalBefore,
    [
        'subject' => [
            'country' => ['kind' => 'string', 'value' => 'DE'],
            'powertrain' => ['kind' => 'string', 'value' => 'ev'],
        ],
        'context' => [
            'channel' => ['kind' => 'string', 'value' => 'web'],
        ],
    ],
    ['subject.customer_email'],
    ['kind' => 'invoice', 'id' => 'INV-2025-009', 'association' => 'issued-price'],
    'money',
    false,
);

// Mutate dependency store -> recalculation for SAME historical date 2025-07-01 drifts!
$store->ev2025Amount = '999.00';
$recalcAfter = LekaloRulebookBridge::evaluate($mutBook, $evDe, $ctx, '2025-07-01T10:00:00Z', $executedAt, $meta);
assertEq($recalcAfter['resolution']['outcome']['value']['amount'], '999.00', 'recalculation drifted after dependency mutation');
assertEq($snapshot['decisionEvidence']['resolution']['outcome']['value']['amount'], '320.00', 'snapshot remained immutable');
assertEq($snapshot['replayMaterial'], null, 'evidence-only snapshot has null replayMaterial');
$record('8. mutable dependency drift proven on historical recalculation while snapshot stays immutable');

// 9. Optional live cross-verification against Lekalo CLI reference evaluator & snapshot-verify
$lekaloBin = getenv('LEKALO_BIN') ?: null;
$lekaloRepo = getenv('LEKALO_REPO') ?: null;
if ($lekaloBin !== null && $lekaloRepo !== null && is_executable($lekaloBin)) {
    $tmpDir = sys_get_temp_dir() . '/lekalo-rulebook-parity-' . getmypid();
    @mkdir($tmpDir, 0777, true);
    $snapFile = $tmpDir . '/php-snapshot.json';
    $inputFile = $tmpDir . '/input-2026.json';
    file_put_contents($snapFile, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    file_put_contents($inputFile, json_encode([
        'effectiveAt' => '2026-01-01T02:00:00+02:00',
        'executedAt' => $executedAt,
        'subject' => [
            'country' => ['kind' => 'string', 'value' => 'DE'],
            'powertrain' => ['kind' => 'string', 'value' => 'ev'],
            'customer_email' => ['kind' => 'string', 'value' => 'pii@example.org'],
        ],
        'context' => [
            'channel' => ['kind' => 'string', 'value' => 'web'],
        ],
    ], JSON_PRETTY_PRINT));

    $verifyCmd = sprintf('%s --json temporal snapshot-verify %s', escapeshellarg($lekaloBin), escapeshellarg($snapFile));
    $verifyOut = shell_exec($verifyCmd);
    $verifyJson = json_decode((string) $verifyOut, true, 512, JSON_THROW_ON_ERROR);
    assertEq($verifyJson['valid'], true, 'lekalo temporal snapshot-verify accepts PHP bridge snapshot');

    $refSet = rtrim($lekaloRepo, '/') . '/tests/fixtures/temporal-decisions/vehicle-pricing-v2026-1.json';
    $evalCmd = sprintf('%s --json temporal evaluate %s --input %s', escapeshellarg($lekaloBin), escapeshellarg($refSet), escapeshellarg($inputFile));
    $evalOut = shell_exec($evalCmd);
    $refJson = json_decode((string) $evalOut, true, 512, JSON_THROW_ON_ERROR);

    assertEq($atPlus2['resolution'], $refJson['resolution'], 'PHP Rulebook resolution matches Lekalo reference evaluator byte-for-byte');
    assertEq(
        array_map(static fn (array $c): array => [$c['ruleId'], $c['priority'], $c['evaluated'], $c['applicability'], $c['role'], $c['outcomePresent'], $c['candidateOutcome']], $atPlus2['candidates']),
        array_map(static fn (array $c): array => [$c['ruleId'], $c['priority'], $c['evaluated'], $c['applicability'], $c['role'], $c['outcomePresent'], $c['candidateOutcome']], $refJson['candidates']),
        'PHP Rulebook candidate statuses/roles/outcomes match Lekalo reference evaluator',
    );

    @unlink($snapFile);
    @unlink($inputFile);
    @rmdir($tmpDir);
    $record('9. live parity verified against `lekalo temporal evaluate` and `lekalo temporal snapshot-verify`');
}

echo sprintf("OK: %d temporal rulebook spike conformance checks passed (PHP %s, %s@%s)\n",
    $passed,
    PHP_VERSION,
    LekaloRulebookBridge::RULEBOOK_PACKAGE,
    LekaloRulebookBridge::RULEBOOK_VERSION,
);
