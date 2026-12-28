<?php
/** Independent checks of the planner fields, package references and v0.4.0 digest domains. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/laravel-generation.php';

/** Use the host contract's pinned enums, expressions and bounds for the native planner checks. */
final class NativePlan
{
    private readonly object $schema;
    private readonly object $defs;

    public function __construct()
    {
        $this->schema = document(HOST . '/contracts/native-gate-plan.schema.v0.4.0.json');
        $this->defs = $this->schema->{'$defs'};
    }

    private function members(object $value, object $schema, array $optional = []): void
    {
        $keys = array_keys((array) $value);
        requireCase(!array_diff($schema->required, $keys) && !array_diff($keys, $schema->required, $optional),
            'plan-members', $keys);
    }

    private function token(string $kind, mixed $value): void
    {
        $def = $this->defs->$kind;
        requireCase(is_string($value) && strlen($value) <= ($def->maxLength ?? PHP_INT_MAX)
            && preg_match('~' . $def->pattern . '~D', $value) === 1, 'plan-token', $kind);
    }

    private function fields(string $kind, object $value, array $names): void
    {
        foreach ($names as $key) {
            $rule = $this->defs->$kind->properties->$key;
            $item = $value->$key;
            $valid = match ($rule->type) {
                'integer' => is_int($item) && $item >= $rule->minimum && $item <= $rule->maximum,
                'array' => is_array($item) && count($item) >= ($rule->minItems ?? 0)
                    && count($item) <= ($rule->maxItems ?? PHP_INT_MAX),
                'string' => is_string($item) && $item !== '' && (!isset($rule->enum) || in_array($item, $rule->enum, true))
                    && (!isset($rule->pattern) || preg_match('~' . $rule->pattern . '~D', $item) === 1)
                    && (!isset($rule->maxLength) || strlen($item) <= $rule->maxLength),
            };
            requireCase($valid, 'plan-field', "$kind.$key");
        }
    }

    private function limits(object $limits): void
    {
        $this->members($limits, $this->defs->limits);
        $this->fields('limits', $limits, $this->defs->limits->required);
    }

    private function writes(object $policy): void
    {
        requireCase(in_array($policy->mode, ['stage-only', 'scoped'], true), 'write-mode');
        if ($policy->mode === 'scoped') {
            $this->fields('writePolicy', $policy, ['scopes']);
            foreach ($policy->scopes as $scope) {
                $this->token('logicalPath', $scope->root);
            }
        }
    }

    private function packages(object $plan): array
    {
        $workspace = $plan->workspace;
        $this->fields('workspace', $workspace, ['manager', 'completeness', 'packages', 'edges', 'uncertainties']);
        $packages = [];
        foreach ($workspace->packages as $package) {
            $this->token('packageId', $package->id);
            requireCase(!isset($packages[$package->id]), 'duplicate-package', $package->id);
            $packages[$package->id] = true;
            if ($package->root !== '.') {
                $this->token('logicalPath', $package->root);
            }
            $this->token('sha256Digest', $package->manifest_digest);
        }
        foreach ($workspace->edges as $edge) {
            requireCase(isset($packages[$edge->from], $packages[$edge->to]), 'edge-package');
            $this->fields('edge', $edge, ['kind']);
        }
        foreach ($workspace->uncertainties as $uncertainty) {
            $this->fields('uncertainty', $uncertainty, ['kind', 'detail']);
        }
        foreach (['affected', 'excluded'] as $name) {
            requireCase(is_array($plan->$name) && count($plan->$name) <= 1024, 'package-list', $name);
            foreach ($plan->$name as $item) {
                requireCase(isset($packages[$item->package_id]), 'unknown-package', $item->package_id);
                if ($name === 'excluded') {
                    $this->fields('excludedPackage', $item, ['reason']);
                    continue;
                }
                $this->fields('affectedPackage', $item, ['reasons']);
                foreach ($item->reasons as $reason) {
                    $this->fields('reason', $reason, ['kind', 'source_ref']);
                    if (property_exists($reason, 'edge_path')) {
                        $this->fields('reason', $reason, ['edge_path']);
                        foreach ($reason->edge_path as $hop) {
                            requireCase(isset($packages[$hop]), 'unknown-hop', $hop);
                        }
                    }
                }
            }
        }
        return $packages;
    }

    public function check(object $plan): void
    {
        $this->members($plan, $this->schema);
        requireCase($plan->kind === 'native-plan' && $plan->schema_version === 'lekalo/native-gate-plan/v0.4.0'
            && is_object($plan->profile_ref), 'plan-header');
        $this->fields('adapterIdentity', $plan->adapter, ['id']);
        foreach ([$plan->adapter->version, $plan->planner_version, $plan->canonicalization_version] as $version) {
            $this->token('contractVersion', $version);
        }
        foreach ([$plan->adapter->digest, $plan->input_manifest_digest, $plan->tool_catalog_digest,
            $plan->capability_snapshot_digest, $plan->scan_ref->digest, $plan->observed_ref->digest] as $hash) {
            $this->token('sha256Digest', $hash);
        }
        $this->fields('runEligibility', $plan->run_eligibility, ['state', 'reason_codes']);
        $this->fields('env', $plan->env, ['allowed_names', 'bindings']);
        foreach ($plan->env->bindings as $binding) {
            $this->fields('envBinding', $binding, ['name', 'kind']);
            if ($binding->kind === 'literal') {
                $this->fields('envBinding', $binding, ['value']);
            }
        }
        $this->limits($plan->limits);
        $this->writes($plan->write_policy);
        requireCase(is_array($plan->required_capabilities), 'required-capabilities');
        foreach ($plan->required_capabilities as $capability) {
            $this->token('capabilityId', $capability);
        }

        $selection = $plan->selection;
        $this->fields('selection', $selection, ['mode', 'modules', 'tests', 'mandatory_gate_ids', 'excluded', 'uncertainties']);
        requireCase($selection->mode === $plan->selection_mode && property_exists($selection, 'fallback_rule_ref'), 'selection-mode');
        if ($selection->fallback_rule_ref !== null) {
            $this->token('sha256Digest', $selection->fallback_rule_ref);
        }
        $reference = digest('lekalo.native-selection.v0.4.0' . canonical($selection));
        $packages = $this->packages($plan);
        $ids = $gates = [];
        requireCase(is_array($plan->commands) && count($plan->commands) <= 128, 'command-count');
        foreach ($plan->commands as $cmd) {
            $this->members($cmd, $this->defs->command, ['tsconfig_ref', 'provenance']);
            $this->fields('command', $cmd, ['id', 'gate', 'script_name', 'tool_ref', 'argv', 'env',
                'depends_on', 'affected_reason_refs', 'covers_suite_ids']);
            $this->token('gateId', $cmd->gate_id);
            requireCase(!isset($ids[$cmd->id]) && !isset($gates[$cmd->gate_id]), 'duplicate-command', $cmd->id);
            $ids[$cmd->id] = $gates[$cmd->gate_id] = true;
            requireCase(in_array($cmd->gate_kind, $this->defs->gateKind->enum, true) && is_bool($cmd->required)
                && isset($packages[$cmd->package_id]) && $cmd->selection_ref === $reference, 'command-binding', $cmd->id);
            foreach ([$cmd->script_digest, $cmd->confirmation_ref, $cmd->read_manifest_ref] as $hash) {
                $this->token('sha256Digest', $hash);
            }
            if ($cmd->cwd !== '.') {
                $this->token('logicalPath', $cmd->cwd);
            }
            foreach ($cmd->depends_on as $dependency) {
                $this->token('gateId', $dependency);
            }
            $size = 0;
            foreach ($cmd->argv as $arg) {
                requireCase(is_string($arg) && $arg !== '' && strlen($arg) <= 1024, 'command-argument');
                $size += strlen($arg);
            }
            requireCase($size <= 16384, 'argv-size');
            $this->limits($cmd->limits);
            $this->writes($cmd->allowed_writes);
        }
        requireCase(!array_diff($selection->mandatory_gate_ids, array_keys($gates)), 'missing-mandatory');
        $payload = clone $plan;
        unset($payload->plan_digest);
        requireCase(digest('lekalo.native-plan.v0.4.0' . canonical($payload)) === $plan->plan_digest, 'plan-digest');
    }
}
