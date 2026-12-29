<?php
/** One corpus, driven over real HTTP on each backend. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/laravel-reference.php';

const DAY = '2026-01-02';

function task(int $n): string
{
    return sprintf('00000000-0000-4000-8000-%012d', $n);
}

function planningCases(ReferenceClient $client, string $clock): array
{
    $request = $client->request(...);
    $plan = fn(int $n, string $date = DAY, ...$options) => $request('/planning', 'POST',
        ['task_id' => task($n), 'planned_for' => $date], ...$options);
    $focus = fn(int $n) => $request('/tasks/' . task($n) . '/focus', 'POST');
    $today = fn() => $request('/planning/today')['items'];
    $reverse = fn() => array_reverse(array_column($today(), 'planning_id'));
    $order = fn(array $ids, int $version = 1) => [
        'planned_for' => DAY, 'expected_version' => $version, 'order' => implode(',', $ids),
    ];
    $versions = function (int $version, int $count) use ($today) {
        requireCase(array_column($today(), 'version') === array_fill(0, $count, $version), 'day-version', $version);
    };

    return [
        'plan-and-unplan' => function () use ($plan, $request, $today) {
            requireCase(count($request('/planning/backlog')['items']) === 3, 'initial-backlog');
            $plan(1);
            requireCase(array_column($request('/planning/backlog')['items'], 'task_id') === [task(2), task(3)], 'backlog');
            $row = $today()[0];
            requireCase($row['task_id'] === task(1) && $row['planning_id'] === 'f16aeb12-d13b-57d4-9ca5-5f17e6d8b90e', 'uuid5-vector');
            $request('/planning/' . $row['planning_id'], 'DELETE');
            requireCase($today() === [] && count($request('/planning/backlog')['items']) === 3, 'unplan');
        },
        'focus-and-pause' => function () use ($plan, $focus, $today, $request, $clock) {
            $plan(1);
            $plan(2);
            $focus(1);
            $row = $today()[0];
            requireCase($row['focused'] === true, 'focus-not-stored', $row);
            $request('/planning/' . $row['planning_id'] . '/pause', 'POST');
            $paused = $today()[0];
            requireCase($paused['focused'] === false && $paused['paused_at'] === $clock, 'pause', $paused);
            $focus(2);
            requireCase(array_column(array_filter($today(), fn($r) => $r['focused']), 'task_id') === [task(2)], 'focus-switch');
        },
        'today-and-carry-over' => function () use ($plan, $today, $request) {
            $plan(1);
            $plan(2, '2026-01-01');
            requireCase(array_column($today(), 'task_id') === [task(1)], 'today');
            $old = $request('/planning/carry-over')['items'][0];
            requireCase($old['planned_for'] === '2026-01-01' && $old['task_id'] === task(2), 'carry-over');
        },
        'timezone-boundary' => function () use ($plan, $request) {
            $plan(1);
            $plan(2, '2026-01-01');
            $west = $request('/planning/today', headers: ['X-Timezone' => 'America/Los_Angeles']);
            requireCase(array_column($west['items'], 'task_id') === [task(2)], 'timezone');
        },
        'tenant-and-owner-isolation' => function () use ($plan, $today, $request) {
            $plan(1);
            $row = $today()[0];
            foreach ([['X-Actor' => 'user-b'], ['X-Tenant' => 'workspace-b']] as $headers) {
                requireCase($request('/planning/today', headers: $headers)['items'] === [], 'read-isolation');
                $request('/planning/' . $row['planning_id'], 'DELETE', headers: $headers, status: 404);
                $plan(1, headers: $headers, status: 404);
            }
            requireCase(count($today()) === 1, 'write-isolation');
        },
        'authorization' => function () use ($request) {
            $error = $request('/planning/today', headers: ['X-Actor' => ''], status: 401);
            requireCase($error['error'] === 'actor_required', 'actor-required');
            $request('/planning/today', headers: ['X-Actor' => 'unknown'], status: 403);
        },
        'idempotent-replay' => function () use ($plan, $today) {
            $first = $plan(1, key: 'replay');
            requireCase($plan(1, key: 'replay') === $first && count($today()) === 1, 'replay');
        },
        'idempotency-conflict' => function () use ($plan, $today) {
            $plan(1, key: 'conflict');
            $error = $plan(2, key: 'conflict', status: 409);
            requireCase($error['error'] === 'idempotency_conflict' && count($today()) === 1, 'conflict');
        },
        'duplicate-planning' => function () use ($plan) {
            $plan(1);
            requireCase($plan(1, status: 409)['error'] === 'planning_conflict', 'duplicate');
        },
        'reorder-and-stale-version' => function () use ($plan, $today, $request, $reverse, $order, $versions) {
            $plan(1);
            $plan(2);
            $ids = $reverse();
            $body = $order($ids);
            $decimal = ['expected_version' => 1.0] + $body;
            $request('/planning/reorder', 'POST', json_encode($decimal, JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION), 'numeric-order');
            $request('/planning/reorder', 'POST', $body, 'numeric-order');
            requireCase(array_column($today(), 'planning_id') === $ids, 'reorder');
            $error = $request('/planning/reorder', 'POST', $body, status: 409);
            requireCase($error['error'] === 'reorder_stale', 'stale');
            $versions(2, 2);
        },
        'reorder-must-be-a-permutation' => function () use ($plan, $today, $request, $order, $versions) {
            $plan(1);
            $plan(2);
            $id = $today()[0]['planning_id'];
            foreach ([[$id], [$id, $id]] as $ids) {
                $request('/planning/reorder', 'POST', $order($ids), status: 422);
            }
            $versions(1, 2);
        },
        'plan-after-reorder' => function () use ($plan, $today, $request, $reverse, $order, $versions, $client) {
            $plan(1);
            $plan(2);
            $request('/planning/reorder', 'POST', $order($reverse()));
            $plan(3);
            $versions(2, 3);
            $ids = $reverse();
            $request('/planning/reorder', 'POST', $order($ids, 2));
            requireCase(array_column($today(), 'planning_id') === $ids, 'expanded-order');
            $versions(3, 3);
            $plan(3, '2026-01-03');
            $other = $client->db->query("SELECT version FROM reference_planning WHERE planned_for='2026-01-03'");
            requireCase($other->fetchAll(\PDO::FETCH_COLUMN) === [1], 'day-isolation');
        },
        'invalid-input' => function () use ($request, $plan) {
            foreach (['null', [], '{', '{"planned_for":1e400,"task_id":"00000000-0000-4000-8000-000000000001"}',
                ['task_id' => task(1), 'planned_for' => '2026-02-30'],
                ['task_id' => task(1), 'planned_for' => DAY, 'extra' => true]] as $body) {
                $request('/planning', 'POST', $body, status: 422);
            }
            $request('/planning/today', headers: ['X-Timezone' => 'not/a/zone'], status: 422);
            $plan(1, headers: ['Idempotency-Key' => ''], status: 422);
        },
        'rollback-and-retry' => function () use ($plan, $today) {
            $error = $plan(1, key: 'rollback', headers: ['X-Reference-Fault' => 'rollback'], status: 503);
            requireCase($error['error'] === 'store_unavailable' && $today() === [], 'rollback');
            $plan(1, key: 'rollback');
            requireCase(count($today()) === 1, 'retry');
        },
        'concurrent-focus' => function () use ($plan, $today, $client) {
            $plan(1);
            $plan(2);
            $call = fn($n) => ['path' => '/tasks/' . task($n) . '/focus', 'method' => 'POST', 'key' => "race-$n"];
            $rows = $client->concurrent($call(1), $call(2));
            $statuses = array_column($rows, 0);
            sort($statuses);
            requireCase($statuses === [200, 409] && array_column($rows, 1, 0)[409]['error'] === 'focus_conflict', 'focus-race', $rows);
            requireCase(count(array_filter($today(), fn($r) => $r['focused'])) === 1, 'single-focus');
            expectSqlError($client->db, 'UPDATE reference_planning SET focused=true', '23505');
        },
        'concurrent-idempotency' => function () use ($today, $client) {
            $call = ['path' => '/planning', 'method' => 'POST', 'key' => 'parallel-replay',
                'body' => ['task_id' => task(1), 'planned_for' => DAY]];
            $rows = $client->concurrent($call, $call);
            requireCase(array_column($rows, 0) === [200, 200] && count($today()) === 1, 'parallel-replay', $rows);
        },
    ];
}
