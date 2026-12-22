<?php

declare(strict_types=1);

namespace Lekalo\TemporalSpike;

use DateTimeImmutable;
use JsonSerializable;
use MathiasOnea\Rulebook\Inputs\RuleInput;
use MathiasOnea\Rulebook\Periods\ValidityPeriod;
use MathiasOnea\Rulebook\Results\RuleResult;
use MathiasOnea\Rulebook\Rule;
use MathiasOnea\Rulebook\Rulebook;
use RuntimeException;

/**
 * Bounded vehicle-pricing subject mirroring tests/fixtures/temporal-decisions/vehicle-pricing-v2026-1.json.
 */
final readonly class VehicleSubject
{
    public function __construct(
        public string $country,
        public string $powertrain,
        public ?string $customerEmail = null,
    ) {}
}

final readonly class PricingContext
{
    public function __construct(
        public ?string $channel = null,
    ) {}
}

/**
 * Typed portable Money value matching Lekalo's temporal money outcome shape.
 */
final readonly class MoneyAmount implements JsonSerializable
{
    public function __construct(
        public string $amount,
        public string $currency,
    ) {}

    /** @return array{amount: string, currency: string} */
    public function jsonSerialize(): array
    {
        return [
            'amount' => $this->amount,
            'currency' => $this->currency,
        ];
    }
}

final class GlobalDefaultPriceRule extends Rule
{
    public function key(): string
    {
        return 'pricing.global_default';
    }

    public function priority(): int
    {
        return 10;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::always();
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $input->subject(VehicleSubject::class);

        return RuleResult::applies(
            outcome: new MoneyAmount('500.00', 'EUR'),
            reason: 'Global fallback vehicle tariff applied',
            reasonCode: 'PRICE_GLOBAL_DEFAULT',
        );
    }
}

final class GermanyStandardPriceRule extends Rule
{
    public function key(): string
    {
        return 'pricing.de_standard';
    }

    public function priority(): int
    {
        return 50;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::from(new DateTimeImmutable('2025-01-01T00:00:00Z'));
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $subject = $input->subject(VehicleSubject::class);

        if ($subject->country !== 'DE') {
            return RuleResult::doesNotApply('Vehicle country is not DE', 'temporal.condition-not-met');
        }

        return RuleResult::applies(
            outcome: new MoneyAmount('450.00', 'EUR'),
            reason: 'Germany country-specific vehicle tariff applied',
            reasonCode: 'PRICE_DE_STANDARD',
        );
    }
}

final class Ev2025PriceRule extends Rule
{
    public function key(): string
    {
        return 'pricing.ev_2025';
    }

    public function priority(): int
    {
        return 100;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2025-01-01T00:00:00Z'),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $subject = $input->subject(VehicleSubject::class);

        if ($subject->country !== 'DE' || $subject->powertrain !== 'ev') {
            return RuleResult::doesNotApply('Requires DE electric vehicle', 'temporal.condition-not-met');
        }

        return RuleResult::applies(
            outcome: new MoneyAmount('320.00', 'EUR'),
            reason: '2025 German EV incentive tariff applied',
            reasonCode: 'PRICE_DE_EV_2025',
        );
    }
}

final class Ev2026PriceRule extends Rule
{
    public function key(): string
    {
        return 'pricing.ev_2026';
    }

    public function priority(): int
    {
        return 100;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2027-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $subject = $input->subject(VehicleSubject::class);

        if ($subject->country !== 'DE' || $subject->powertrain !== 'ev') {
            return RuleResult::doesNotApply('Requires DE electric vehicle', 'temporal.condition-not-met');
        }

        return RuleResult::applies(
            outcome: new MoneyAmount('360.00', 'EUR'),
            reason: '2026 German EV tariff applied',
            reasonCode: 'PRICE_DE_EV_2026',
        );
    }
}

final class Ev2026PromoConflictRule extends Rule
{
    public function key(): string
    {
        return 'pricing.ev_2026_promo';
    }

    public function priority(): int
    {
        return 100;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2027-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $subject = $input->subject(VehicleSubject::class);

        if ($subject->country !== 'DE' || $subject->powertrain !== 'ev') {
            return RuleResult::doesNotApply('Requires DE electric vehicle', 'temporal.condition-not-met');
        }

        return RuleResult::applies(
            outcome: new MoneyAmount('340.00', 'EUR'),
            reason: '2026 promotional German EV tariff applied',
            reasonCode: 'PRICE_DE_EV_2026_PROMO',
        );
    }
}

/**
 * Demonstrates legitimate null outcome (outcomeType.nullable = true), distinct from doesNotApply().
 */
final class Ev2026FeeWaivedNullRule extends Rule
{
    public function key(): string
    {
        return 'pricing.ev_2026_waived';
    }

    public function priority(): int
    {
        return 120;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2027-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        $subject = $input->subject(VehicleSubject::class);

        if ($subject->country !== 'DE' || $subject->powertrain !== 'ev') {
            return RuleResult::doesNotApply('Waiver applies only to DE EV', 'temporal.condition-not-met');
        }

        return RuleResult::applies(
            outcome: null,
            reason: '2026 EV fee explicitly waived (legitimate null outcome)',
            reasonCode: 'PRICE_DE_EV_2026_WAIVED',
        );
    }
}

/**
 * Demonstrates operational/dependency failure propagation (must NEVER become doesNotApply or activate fallback).
 */
final class FaultyDependencyPriceRule extends Rule
{
    public function key(): string
    {
        return 'pricing.ev_2026_faulty';
    }

    public function priority(): int
    {
        return 100;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2027-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        throw new RuntimeException('Simulated upstream pricing dependency timeout');
    }
}

/**
 * Negative control: rule using default Rule::key() (returns PHP FQCN static::class).
 * The Lekalo bridge must reject class-name-coupled keys.
 */
final class ImplicitClassKeyRule extends Rule
{
    public function evaluate(RuleInput $input): RuleResult
    {
        return RuleResult::applies(new MoneyAmount('100.00', 'EUR'), 'Uses implicit FQCN key');
    }
}

/**
 * Demonstrates mutable injected dependency drift: re-evaluating the SAME historical date
 * after repository state mutates silently alters the recalculated decision.
 */
final class MutableTariffStore
{
    public function __construct(public string $ev2025Amount = '320.00') {}
}

final class MutableDependencyEv2025Rule extends Rule
{
    public function __construct(private readonly MutableTariffStore $store) {}

    public function key(): string
    {
        return 'pricing.ev_2025_mutable';
    }

    public function priority(): int
    {
        return 100;
    }

    public function validity(): ValidityPeriod
    {
        return ValidityPeriod::between(
            new DateTimeImmutable('2025-01-01T00:00:00Z'),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
        );
    }

    public function evaluate(RuleInput $input): RuleResult
    {
        return RuleResult::applies(
            outcome: new MoneyAmount($this->store->ev2025Amount, 'EUR'),
            reason: 'Mutable dependency tariff lookup',
            reasonCode: 'PRICE_MUTABLE_DEP',
        );
    }
}

/**
 * Parameterized Rulebook wrapper for executing bounded fixture rule lists.
 */
final class ConfigurableRulebook extends Rulebook
{
    /** @param list<class-string<Rule>> $ruleClasses */
    public function __construct(
        \MathiasOnea\Rulebook\Resolution\RuleResolver $resolver,
        private readonly array $ruleClasses,
    ) {
        parent::__construct($resolver);
    }

    /** @return list<class-string<Rule>> */
    protected function rules(): array
    {
        return $this->ruleClasses;
    }
}
