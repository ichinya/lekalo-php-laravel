<?php

declare(strict_types=1);

namespace Lekalo\TemporalSpike;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MathiasOnea\Rulebook\Evaluations\Evaluation;
use MathiasOnea\Rulebook\Evaluations\RuleEvaluation;
use MathiasOnea\Rulebook\Evaluations\RuleEvaluationStatus;
use MathiasOnea\Rulebook\Exceptions\AmbiguousRuleMatch;
use MathiasOnea\Rulebook\Exceptions\NoMatchingRule;
use Throwable;

/**
 * Experimental bridge normalizing mathiasonea/laravel-rulebook v0.3.0
 * Evaluation / Decision / Snapshot objects into Lekalo Temporal Business
 * Decisions v1.3.8 contracts (issues ichinya/lekalo#213-#215,
 * ichinya/lekalo-php-laravel#2).
 *
 * Intentionally exposes semantic mismatches and limitations rather than hiding them.
 */
final class LekaloRulebookBridge
{
    public const RULEBOOK_PACKAGE = 'mathiasonea/laravel-rulebook';
    public const RULEBOOK_VERSION = '0.3.0';
    public const RULEBOOK_COMMIT = '498177d7c792b680941063fc1523ef47b94edb05';
    public const EVALUATION_SCHEMA_VERSION = 'lekalo/temporal-decision-evaluation/v1.3.8';
    public const EVALUATION_IDENTITY = 'dev.lekalo.temporal-decision-evaluation@1.3.8';
    public const SNAPSHOT_SCHEMA_VERSION = 'lekalo/temporal-decision-snapshot/v1.3.8';
    public const SNAPSHOT_IDENTITY = 'dev.lekalo.temporal-decision-snapshot@1.3.8';
    public const SEMANTICS_VERSION = 'dev.lekalo.temporal-decisions-semantics@1.3.8';

    /**
     * Evaluate a Rulebook at an explicit business instant (`effectiveAt`) and
     * separate explicit execution instant (`executedAt`), normalizing the output
     * to `lekalo/temporal-decision-evaluation/v1.3.8`.
     *
     * @param  array{decisionSetId: string, decisionSetDigest: string, policyVersion: string, implementationRevision: string, outcomeKind: string, outcomeNullable: bool, outcomeCurrency?: string|null, rulePolicyVersions?: array<string, string>}  $meta
     * @return array<string, mixed>
     */
    public static function evaluate(
        ConfigurableRulebook $rulebook,
        object $subject,
        ?object $context,
        string $effectiveAtInput,
        string $executedAtInput,
        array $meta,
    ): array {
        $effectiveInstant = new DateTimeImmutable($effectiveAtInput);
        $executedInstant = new DateTimeImmutable($executedAtInput);
        $effectiveUtc = self::formatCanonicalUtc($effectiveInstant);
        $executedUtc = self::formatCanonicalUtc($executedInstant);

        $provenance = [
            'decisionSetId' => $meta['decisionSetId'],
            'decisionSetDigest' => $meta['decisionSetDigest'],
            'policyVersion' => $meta['policyVersion'],
            'semanticsVersion' => self::SEMANTICS_VERSION,
            'implementationRevision' => $meta['implementationRevision'],
            'modelRef' => null,
            'irRef' => null,
        ];

        $timing = [
            'effectiveAt' => $effectiveUtc,
            'effectiveAtInput' => $effectiveAtInput,
            'executedAt' => $executedUtc,
        ];

        $mismatches = [];

        try {
            $evaluation = $rulebook->evaluateAt($subject, $effectiveInstant, $context);
        } catch (Throwable $error) {
            // Mismatch M6: RuleResolver::evaluate() aborts mid-loop on exception,
            // discarding partial candidate evaluations. Expose this honestly!
            return [
                'schemaVersion' => self::EVALUATION_SCHEMA_VERSION,
                'identity' => self::EVALUATION_IDENTITY,
                'executionMode' => 'reference-profile',
                'provenance' => $provenance,
                'timing' => $timing,
                'resolution' => [
                    'strategy' => 'highest-priority-single-winner',
                    'status' => 'operational-error',
                    'winnerRuleId' => null,
                    'conflictingRuleIds' => [],
                    'outcomePresent' => false,
                    'outcome' => null,
                    'reason' => 'Operational dependency failure prevented safe resolution; fallbacks were not activated',
                    'reasonCode' => 'temporal.operational-error',
                    'errorDetail' => sprintf('%s: %s', $error::class, $error->getMessage()),
                ],
                'candidates' => [],
                'canonicalCandidateOrder' => 'priority-desc-rule-id-asc',
                'unsupportedCapabilities' => ['rulebook:partial-candidate-trace-on-exception'],
                'limitations' => [
                    'M6: mathiasonea/laravel-rulebook v0.3.0 aborts RuleResolver::evaluate() on first thrown exception, so per-candidate diagnostics are unavailable for operational-error runs.',
                    'Binding a Lekalo semantic ID to a PHP Rule class does not prove PHP evaluation purity.',
                ],
            ];
        }

        // Enforce stable semantic IDs independent of PHP FQCNs (reject default static::class keys).
        foreach ($evaluation->evaluations() as $ruleEval) {
            if ($ruleEval->key() === $ruleEval->ruleClass() || str_contains($ruleEval->key(), '\\')) {
                throw new InvalidArgumentException(sprintf(
                    'Rule [%s] uses PHP class-coupled key [%s]; override Rule::key() with a stable Lekalo semantic ID.',
                    $ruleEval->ruleClass(),
                    $ruleEval->key(),
                ));
            }
        }

        $winnerKey = null;
        $conflictingKeys = [];
        $outcomePresent = false;
        $outcome = null;
        $resolutionStatus = 'winner';
        $resolutionReason = '';
        $resolutionReasonCode = null;

        try {
            $decision = $evaluation->resolve();
            $winnerKey = $decision->winningRuleKey();
            $outcomePresent = true;
            $outcome = self::encodeTypedValue(
                $decision->outcome(),
                $meta['outcomeKind'],
                $meta['outcomeNullable'],
                $meta['outcomeCurrency'] ?? null,
            );
            $resolutionReason = $decision->winningResult()->reason();
            $resolutionReasonCode = $decision->winningResult()->reasonCode();
        } catch (NoMatchingRule $e) {
            $resolutionStatus = 'no-match';
            $resolutionReason = sprintf('No rule in \'%s\' applied at effectiveAt %s', $meta['decisionSetId'], $effectiveUtc);
            $resolutionReasonCode = 'temporal.no-match';
            // Confirm full evaluation survives NoMatchingRule exception.
            $evaluation = $e->evaluation();
        } catch (AmbiguousRuleMatch $e) {
            $resolutionStatus = 'conflict';
            $evaluation = $e->evaluation();
            // Mismatch M3: Rulebook preserves registration order in conflicting keys; sort canonically.
            $conflictingKeys = array_map(
                static fn (RuleEvaluation $re): string => $re->key(),
                $evaluation->conflictingEvaluations(),
            );
            sort($conflictingKeys, SORT_STRING);
            $topPriority = $evaluation->conflictingEvaluations()[0]->priority();
            $resolutionReason = sprintf(
                'Ambiguous highest-priority tie at priority %d between rules: %s',
                $topPriority,
                implode(', ', $conflictingKeys),
            );
            $resolutionReasonCode = 'temporal.priority-conflict';
            $mismatches[] = 'M3: Rulebook conflictingRuleKeys reflect registration order; bridge re-sorted canonically.';
        }

        $candidates = self::normalizeCandidates(
            $evaluation,
            $winnerKey,
            $conflictingKeys,
            $meta,
        );

        return [
            'schemaVersion' => self::EVALUATION_SCHEMA_VERSION,
            'identity' => self::EVALUATION_IDENTITY,
            'executionMode' => 'reference-profile',
            'provenance' => $provenance,
            'timing' => $timing,
            'resolution' => [
                'strategy' => 'highest-priority-single-winner',
                'status' => $resolutionStatus,
                'winnerRuleId' => $winnerKey,
                'conflictingRuleIds' => $conflictingKeys,
                'outcomePresent' => $outcomePresent,
                'outcome' => $outcome,
                'reason' => $resolutionReason,
                'reasonCode' => $resolutionReasonCode,
            ],
            'candidates' => $candidates,
            'canonicalCandidateOrder' => 'priority-desc-rule-id-asc',
            'unsupportedCapabilities' => [],
            'limitations' => array_merge([
                'Executed via optional PHP foreign implementation mathiasonea/laravel-rulebook@0.3.0 (not Lekalo core runtime).',
                'M1/M2: Rulebook records only effectiveAt (evaluated_at) with original timezone; bridge injects separate executedAt and canonicalizes to UTC.',
                'PHP rule purity and historical dependency immutability cannot be guaranteed from a binding declaration alone.',
            ], $mismatches),
        ];
    }

    /**
     * Map Rulebook's DecisionSnapshot (winner) or EvaluationSnapshot (no-match/conflict)
     * into a portable Lekalo `lekalo/temporal-decision-snapshot/v1.3.8` envelope with
     * canonical integrityDigest, explicit allowlist input projection, and persistence boundary.
     *
     * @param  array<string, mixed>  $evalReport
     * @param  array{subject: array<string, mixed>, context: array<string, mixed>}  $projectedFacts
     * @param  list<string>  $omittedFields
     * @param  array{kind: string, id: string, association: string}  $businessRecordRef
     * @return array<string, mixed>
     */
    public static function toLekaloSnapshot(
        Evaluation $nativeEvaluation,
        array $evalReport,
        array $projectedFacts,
        array $omittedFields,
        array $businessRecordRef,
        string $outcomeKind,
        bool $outcomeNullable,
    ): array {
        // Exercise Rulebook's native snapshot APIs directly (Mismatch M5:
        // DecisionSnapshot throws LogicException unless a winner exists, so
        // no-match and conflict MUST use Evaluation::snapshot()).
        if ($nativeEvaluation->hasWinner()) {
            $nativeSnapshot = $nativeEvaluation->resolve()->snapshot();
            $nativeArray = $nativeSnapshot->toArray();
            if ($nativeArray['schema_version'] !== 1) {
                throw new RuntimeException('Unexpected Rulebook DecisionSnapshot schema_version');
            }
        } else {
            $nativeSnapshot = $nativeEvaluation->snapshot();
            $nativeArray = $nativeSnapshot->toArray();
            if ($nativeArray['schema_version'] !== 1) {
                throw new RuntimeException('Unexpected Rulebook EvaluationSnapshot schema_version');
            }
        }

        sort($omittedFields, SORT_STRING);

        $payload = [
            'schemaVersion' => self::SNAPSHOT_SCHEMA_VERSION,
            'identity' => self::SNAPSHOT_IDENTITY,
            'provenance' => $evalReport['provenance'],
            'timing' => $evalReport['timing'],
            'businessRecordRef' => $businessRecordRef,
            'persistenceBoundary' => [
                'owner' => 'application',
                'atomicityRequired' => true,
                'canonicalModelUnmodified' => true,
                'note' => sprintf(
                    'Application owns atomic persistence of %s \'%s\' with this snapshot; mathiasonea/laravel-rulebook provides no persistence backend and snapshots never mutate canonical Model state.',
                    $businessRecordRef['kind'],
                    $businessRecordRef['id'],
                ),
            ],
            'decisionEvidence' => [
                'outcomeTypeKind' => $outcomeKind,
                'outcomeNullable' => $outcomeNullable,
                'resolution' => $evalReport['resolution'],
                'candidates' => $evalReport['candidates'],
            ],
            'inputFactProjection' => [
                'mode' => 'explicit-allowlist',
                'projectedFacts' => $projectedFacts,
                'omittedFields' => $omittedFields,
                'retentionPolicy' => 'application-defined-explicit-projection',
                'privacyNotice' => 'Only explicitly allowlisted non-PII/non-restricted facts are projected. Live PHP subject/context objects are never serialized implicitly.',
            ],
            'replayMaterial' => null,
        ];

        $canonicalPayloadBytes = self::canonicalJson($payload);
        $hex = hash('sha256', $canonicalPayloadBytes);

        return array_merge(
            [
                'schemaVersion' => self::SNAPSHOT_SCHEMA_VERSION,
                'identity' => self::SNAPSHOT_IDENTITY,
                'snapshotId' => 'tds-' . $hex,
                'integrityDigest' => 'sha256:' . $hex,
            ],
            array_diff_key($payload, ['schemaVersion' => true, 'identity' => true]),
        );
    }

    /**
     * @param  list<string>  $conflictingKeys
     * @param  array<string, mixed>  $meta
     * @return list<array<string, mixed>>
     */
    private static function normalizeCandidates(
        Evaluation $evaluation,
        ?string $winnerKey,
        array $conflictingKeys,
        array $meta,
    ): array {
        $rows = [];
        $ruleVersions = $meta['rulePolicyVersions'] ?? [];

        foreach ($evaluation->evaluations() as $re) {
            $key = $re->key();
            $status = $re->status();
            $applicability = match ($status) {
                RuleEvaluationStatus::Applicable => 'applicable',
                RuleEvaluationStatus::DoesNotApply => 'does-not-apply',
                RuleEvaluationStatus::OutsideValidity => 'outside-validity',
            };

            $role = match ($status) {
                RuleEvaluationStatus::OutsideValidity => 'outside-validity',
                RuleEvaluationStatus::DoesNotApply => 'not-applicable',
                RuleEvaluationStatus::Applicable => match (true) {
                    $winnerKey === $key => 'winner',
                    in_array($key, $conflictingKeys, true) => 'conflicting',
                    default => 'shadowed',
                },
            };

            $outcomePresent = $re->isApplicable();
            $candidateOutcome = $outcomePresent
                ? self::encodeTypedValue(
                    $re->result()->outcome(),
                    $meta['outcomeKind'],
                    $meta['outcomeNullable'],
                    $meta['outcomeCurrency'] ?? null,
                )
                : null;

            $reason = $re->result()->reason();
            $reasonCode = $re->result()->reasonCode();
            if ($status === RuleEvaluationStatus::OutsideValidity && $reasonCode === null) {
                $reasonCode = 'temporal.outside-validity';
            }

            $rows[] = [
                'ruleId' => $key,
                'policyVersion' => $ruleVersions[$key] ?? $meta['policyVersion'],
                'priority' => $re->priority(),
                'validity' => [
                    'from' => $re->validity()->startsAt() !== null
                        ? self::formatCanonicalUtc($re->validity()->startsAt())
                        : null,
                    'until' => $re->validity()->endsAt() !== null
                        ? self::formatCanonicalUtc($re->validity()->endsAt())
                        : null,
                ],
                'evaluated' => $re->wasEvaluated(),
                'applicability' => $applicability,
                'role' => $role,
                'reason' => $reason,
                'reasonCode' => $reasonCode,
                'outcomePresent' => $outcomePresent,
                'candidateOutcome' => $candidateOutcome,
                'diagnosticData' => new \stdClass(),
            ];
        }

        // Canonical sort (-priority, ruleId asc) for registration-order-independent output.
        usort($rows, static function (array $a, array $b): int {
            $prioCmp = $b['priority'] <=> $a['priority'];
            if ($prioCmp !== 0) {
                return $prioCmp;
            }
            return strcmp($a['ruleId'], $b['ruleId']);
        });

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function encodeTypedValue(
        mixed $value,
        string $expectedKind,
        bool $nullable,
        ?string $expectedCurrency,
    ): array {
        if ($value === null) {
            if (! $nullable) {
                throw new InvalidArgumentException('Null outcome forbidden when outcomeNullable is false.');
            }
            return ['kind' => 'null'];
        }

        if ($expectedKind === 'money' && $value instanceof MoneyAmount) {
            if ($expectedCurrency !== null && $value->currency !== $expectedCurrency) {
                throw new InvalidArgumentException(sprintf(
                    'Currency mismatch: got %s, expected %s.',
                    $value->currency,
                    $expectedCurrency,
                ));
            }
            return [
                'kind' => 'money',
                'value' => [
                    'amount' => $value->amount,
                    'currency' => $value->currency,
                ],
            ];
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported or mismatched native PHP outcome [%s] for declared Lekalo outcomeKind [%s].',
            get_debug_type($value),
            $expectedKind,
        ));
    }

    public static function formatCanonicalUtc(DateTimeImmutable $dt): string
    {
        $utc = $dt->setTimezone(new DateTimeZone('UTC'));
        $micros = $utc->format('u');
        if ($micros === '000000') {
            return $utc->format('Y-m-d\TH:i:s\Z');
        }
        $trimmed = rtrim($micros, '0');
        return $utc->format('Y-m-d\TH:i:s') . '.' . $trimmed . 'Z';
    }

    public static function canonicalJson(mixed $value): string
    {
        $normalized = self::sortRecursive($value);
        $json = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $json;
    }

    private static function sortRecursive(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $arr = (array) $value;
            if ($arr === []) {
                return new \stdClass();
            }
            ksort($arr, SORT_STRING);
            foreach ($arr as $k => $v) {
                $arr[$k] = self::sortRecursive($v);
            }
            return $arr;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sortRecursive(...), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortRecursive($v);
        }
        return $value;
    }
}
