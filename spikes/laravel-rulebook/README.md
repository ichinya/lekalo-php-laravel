# Temporal Decisions — Laravel Rulebook Integration Spike

Tracking issue: `ichinya/lekalo-php-laravel#2` (Parent: `ichinya/lekalo#212`, depends on `ichinya/lekalo#213`, `#214`, `#215`; related `#99`).

## Verdict: **Conditional GO (Optional Consumer Bridge Only — Never a Core Dependency)**

`mathiasonea/laravel-rulebook` (`v0.3.0`) matches Lekalo's core temporal decision semantics closely enough to serve as an **optional, isolated PHP/Laravel foreign implementation** behind a thin Lekalo adapter bridge — **subject to strict boundaries** documented below. It must **never** become a required dependency of `lekalo` core or of `lekalo-php-laravel`'s PHP `8.0–8.6` rules package.

## 1. Inspected Package & Toolchain Pins

| Item | Pinned Value |
|---|---|
| Package | `mathiasonea/laravel-rulebook` |
| Version | `v0.3.0` (released `2026-10-06`; supersedes `v0.2.1` from initial research) |
| Exact Git revision | `498177d7c792b680941063fc1523ef47b94edb05` |
| License | `MIT` |
| Runtime requirements | `php: ^8.3`, `illuminate/contracts: ^12.0\|^13.0`, `illuminate/support: ^12.0\|^13.0` (`spatie/laravel-package-tools` was removed after `v0.1.3`) |
| Lekalo contracts verified against | `lekalo/temporal-decision-evaluation/v1.3.8`, `lekalo/temporal-decision-snapshot/v1.3.8` (`dev.lekalo.temporal-decisions-semantics@1.3.8`) |
| Native PHP execution verified on | PHP `8.4.28` locally + PHP `8.3` / `8.4` in CI via Composer |

## 2. Reproducible Execution Instructions

### With Composer (CI / standard Laravel environment, PHP >= 8.3)

```sh
composer install --working-dir spikes/laravel-rulebook --no-interaction --prefer-dist --no-scripts
php spikes/laravel-rulebook/run-spike.php
```

### With live cross-verification against the Lekalo reference CLI

```sh
LEKALO_BIN=/path/to/lekalo/target/debug/lekalo \
LEKALO_REPO=/path/to/lekalo \
  php spikes/laravel-rulebook/run-spike.php
```

This runs the exact Vehicle Pricing fixture (`tests/fixtures/temporal-decisions/vehicle-pricing-v2026-1.json`) through `mathiasonea/laravel-rulebook@0.3.0`, checks all 8 conformance scenarios, verifies `lekalo temporal snapshot-verify` accepts the snapshot emitted by the bridge, and asserts resolution & candidate status/role/outcome parity with `lekalo temporal evaluate`.

## 3. Contract Mapping Matrix

| Lekalo Temporal Decisions (`#213–#215`) | `mathiasonea/laravel-rulebook@0.3.0` | Bridge Requirement |
|---|---|---|
| Stable semantic `rule.id` | `Rule::key()` (defaults to `static::class`) | **Mandatory override.** Bridge rejects any key equal to PHP FQCN or containing `\`. |
| Half-open `[from, until)`, open bounds | `ValidityPeriod::between/from/until/always`, rejects `$from >= $until` (`InvalidValidityPeriod`) | Exact semantic match. |
| Absolute instant UTC normalization | `DateTimeImmutable` compares absolute instants across offsets | Exact evaluation match; bridge canonicalizes output strings to UTC `Z` (see M2). |
| `effectiveAt` vs `executedAt` | Only `RuleInput::$at` (`evaluated_at` in snapshots) | **Mismatch M1:** Bridge forbids `evaluateNow`/`resolveNow` in contract mode and injects separate `executedAt`. |
| Selection metadata capture before eval | `RuleResolver::resolveRules()` captures `key`, `priority`, `validity` before `evaluate()` | Exact match. |
| Skip outside-validity without evaluating | `RuleResolver::evaluate()` skips `$rule->evaluate()` and emits `RuleEvaluationStatus::OutsideValidity` (`evaluated: false`) | Exact match. |
| Evaluate all in-window candidates incl. fallbacks | Evaluates every in-window rule; `Evaluation::shadowedEvaluations()` | Exact match. |
| `winner` / `no-match` / `conflict` | `Decision` / `NoMatchingRule($eval)` / `AmbiguousRuleMatch($eval)` | Exceptions carry full `$evaluation`; bridge converts to explicit status and canonically sorts candidates & `conflictingRuleIds` (see M3). |
| Legitimate `null` outcome (`nullable: true`) | `RuleResult::applies(null, $reason, $code)` (`isApplicable() === true`) | Exact match; bridge validates against declared `outcomeNullable`. |
| Operational failure isolation | Uncaught exceptions propagate out of `RuleResolver::evaluate()` — never converted to `doesNotApply` or fallback | Propagates safely, **but aborts mid-loop** (see M6). |
| Snapshots (`winner`, `no-match`, `conflict`) | `Decision::snapshot()` (winner only, schema `1`) + `Evaluation::snapshot()` (any state, schema `1`) | Bridge wraps with provenance pins, `businessRecordRef`, `persistenceBoundary`, allowlist `inputFactProjection`, `replayMaterial`, and canonical `integrityDigest` (see M4, M5). |

## 4. Explicit Semantic Mismatches & Unsupported Capabilities (Not Hidden by Normalization)

1. **M1 — Single timestamp (`evaluated_at`) only:** Rulebook snapshots carry only `evaluated_at` (`effectiveAt`) and have no `executedAt` field. The bridge must supply `executedAt` explicitly and forbid `Rulebook::evaluateNow()` / `resolveNow()` under deterministic contracts.
2. **M2 — Timezone & microsecond formatting:** Rulebook formats snapshot timestamps as `Y-m-d\TH:i:s.uP` preserving input offset (`+02:00`), whereas Lekalo canonicalizes to UTC `Z` with minimal fractional digits and stores `effectiveAtInput` separately.
3. **M3 — Registration-order leakage in diagnostics:** While winner/conflict selection is priority-based, `Evaluation::evaluations()` and `AmbiguousRuleMatch` preserve registration order of `$ruleClasses`. The bridge must sort candidates by `(-priority, ruleId)` and `conflictingRuleIds` ascending.
4. **M4 — Missing Lekalo provenance, privacy projection & integrity digest:** Rulebook's `DecisionSnapshot` / `EvaluationSnapshot` do not include `policyVersion`, `modelRef`, `irRef`, `semanticsVersion`, `implementationRevision`, `businessRecordRef`, allowlist `inputFactProjection`, `replayMaterial`, or `integrityDigest`, and `RuleEvaluationSnapshot` exposes `rule_class` (PHP FQCN). The outer bridge must add provenance/digest and keep `rule_class` out of language-neutral semantic IDs.
5. **M5 — Split snapshot classes (`DecisionSnapshot` vs `EvaluationSnapshot`):** `DecisionSnapshot` throws `LogicException` if there is no single winner; `no-match` and `conflict` snapshots must use `Evaluation::snapshot()`.
6. **M6 — Mid-loop abort on operational failure:** When a rule throws an exception inside `RuleResolver::evaluate()`, the loop terminates immediately and discards earlier/later candidate evaluations. Unlike Lekalo's reference profile (which preserves full candidate diagnostics on `operational-error`), the native Rulebook run reports `unsupportedCapabilities: ["rulebook:partial-candidate-trace-on-exception"]` rather than fabricating partial candidate rows.
7. **M7 — Unbounded PHP outcome types & floats:** `SnapshotValueNormalizer` permits raw IEEE-754 `float`s and arbitrary `JsonSerializable` payloads without checking Lekalo's `outcomeType` (e.g., decimal-string `Money` + ISO-4217 currency). The bridge must strictly validate or reject non-conforming outcomes.
8. **M8 — Purity, DI/mutable dependencies, and historical replay cannot be guaranteed by bindings:**
   - `RuleResolver` instantiates rules via `Illuminate\Contracts\Container\Container::make($ruleClass)`. Injected repositories, config, `CarbonImmutable::now()`, Eloquent models, or shared base-class/trait methods can mutate behavior silently.
   - Re-evaluating an old date (`resolveAt($subject, $oldDate)`) runs **currently deployed PHP code and live dependencies** (demonstrated in conformance check #8: mutating `MutableTariffStore` changes the recalculated 2025 tariff from `320.00` to `999.00` while the saved snapshot stays `320.00`).
   - Static overlap/coverage proofs cannot be derived from opaque PHP `evaluate()` closures/methods.

## 5. Costs, Constraints & Scope of Possible Next Implementation

- **Single winner only:** Rulebook resolves at most one winning rule; stacking multiple discounts/taxes remains out of scope.
- **No persistence backend:** Rulebook produces in-memory snapshot objects only; applications must persist business records (e.g., invoices) and snapshots atomically in their own database transaction.
- **No automatic historical replay:** Reading saved snapshots explains what was decided; reproducing historical calculations requires explicit frozen `replayMaterial` and exact deployed code/dependency revision.
- **PHP version constraint:** Rulebook requires PHP `^8.3` and Laravel `12`/`13`, whereas `lekalo-php-laravel` supports PHP `8.0–8.6`. Keeping any future bridge in a separate optional package (e.g., `lekalo/laravel-temporal-bridge` or consumer-installed opt-in) preserves zero impact on `lekalo` core and PHP `8.0–8.2` users.

### Concrete bounded scope if pursued next (follow-up outside `#212`)

1. Publish an optional, separately installable Composer bridge package (`php: ^8.3`, `mathiasonea/laravel-rulebook: ^0.3`) exposing `LekaloRulebookBridge` + a PHPUnit/Pest conformance trait that runs a project's `Rulebook` against Lekalo's `temporal-decision-set` scenario corpus (reusing `#99` differential principles).
2. Enforce `Rule::key()` semantic-ID checks and ban `evaluateNow`/`resolveNow` via static lint / conformance checks.
3. Never bundle `mathiasonea/laravel-rulebook` into `lekalo` core, `lekalo-php`, or `compat/adapter.php`.
