<?php
/** Issue #109. Exercise both applications against a disposable PostgreSQL database. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use PDO;
use function Lekalo\Tests\Host\run;

require_once __DIR__ . '/lib/laravel-reference-cases.php';
require_once HOST . '/tests/external/lekalo-php/tests/host-process.php';

const NODE_PROBE = 'tests/external/lekalo-typescript/scripts/reference-node-probe.mjs';

function checkMutant(PDO $db, PDO $observer, array $env, string $clock): void
{
    $port = getenv('REFERENCE_MUTANT_PORT') ?: '56332';
    requireCase(preg_match('/^[0-9]{1,5}$/D', $port) === 1 && (int) $port > 0 && (int) $port <= 65535, 'mutant-port');
    $client = new ReferenceClient("http://127.0.0.1:$port", $db, $observer);
    $log = tmpfile();
    $process = proc_open(['node', NODE_PROBE, 'mutant'], [1 => $log, 2 => $log], $pipes, HOST,
        ['PORT' => $port, 'REFERENCE_NOW' => $clock] + $env);
    requireCase(is_resource($process), 'mutant-start');
    try {
        $client->ready();
        requireCase(proc_get_status($process)['running'], 'mutant-exited');
        $client->reset();
        try {
            planningCases($client, $clock)['focus-and-pause']();
        } catch (GateFailure $e) {
            if ($e->getMessage() !== 'focus-not-stored' || ($e->detail['focused'] ?? null) !== false) {
                throw $e;
            }
            echo "ok - deliberate application behavior drift detected\n";
            return;
        }
        throw new GateFailure('undetected-mutant', null);
    } finally {
        if (!proc_get_status($process)['running']) {
            rewind($log);
            fwrite(STDERR, stream_get_contents($log, 2000));
        }
        proc_terminate($process);
        proc_close($process);
    }
}

gate(function () use ($argv) {
    $args = array_slice($argv, 1);
    requireCase(in_array($args, [[], ['--static'], ['--extraction']], true),
        'usage', 'php scripts/test-reference-projects.php [--static|--extraction]');
    [$exit, $source, $err] = run(['materialize-reference-project', '--check-source'], HOST);
    requireCase($exit === 0, 'reference-source', $err);
    if ($args === ['--static']) {
        return json_decode($source, true, 512, JSON_THROW_ON_ERROR);
    }

    $extracted = $args === ['--extraction'];
    $corpus = document(HOST . '/examples/planner-shared/scenarios.json');
    $digest = hash_file('sha256', HOST . '/examples/planner-laravel/reference-revision.json');
    requireCase($digest !== false, 'missing-revision');
    $node = referenceUrl('REFERENCE_NODE_URL', 56330);
    $laravel = referenceUrl('REFERENCE_LARAVEL_URL', 56331);
    $peer = referenceUrl('REFERENCE_LARAVEL_PEER_URL', 56334);
    $reader = referenceUrl('REFERENCE_READER_URL', 56333);
    $url = getenv('REFERENCE_DATABASE_URL') ?: 'postgres://postgres@127.0.0.1:56329/lekalo_reference';
    $db = referenceDatabase($url);
    $observer = referenceDatabase($url);
    $targets = ['node' => new ReferenceClient($node, $db, $observer)];
    if (!$extracted) {
        $targets['laravel'] = new ReferenceClient($laravel, $db, $observer, $peer);
    } else {
        $readOnly = new ReferenceClient($reader, $db, $observer);
        $readOnly->ready();
    }

    $ids = [];
    foreach ($targets as $target => $client) {
        $cases = planningCases($client, $corpus->clock);
        $names = array_keys($cases);
        $declared = $corpus->cases;
        sort($names);
        sort($declared);
        requireCase($declared === $names, 'reference-corpus', $declared);
        $client->ready();
        if ($extracted) {
            $client->checkForwarding();
        }
        foreach ($corpus->cases as $name) {
            $client->reset();
            $cases[$name]();
            $ids[] = $id = "reference.$target.$name";
            echo "ok - $id\n";
        }
    }
    if ($extracted) {
        $refusal = $readOnly->request('/planning', 'POST', status: 403);
        requireCase($refusal['error'] === 'read_only', 'reader-write');
        expectSqlError(referenceDatabase($url, true), 'DELETE FROM reference_planning', '42501');
        echo "ok - extracted module refuses writes at HTTP and database boundaries\n";
    }
    $targets['node']->reset();
    $env = ['REFERENCE_DATABASE_URL' => $url] + getenv();
    [$exit, $out, $err] = run(['node', NODE_PROBE, 'clock'], HOST, env: $env);
    requireCase($exit === 0, 'node-clock', $err);
    echo $out;
    checkMutant($db, $observer, $env, $corpus->clock);
    return [
        'ok' => true, 'gate' => 'reference-projects-http-postgres', 'revision' => $corpus->revision,
        'inputDigest' => 'sha256:' . $digest, 'scenarios' => count($corpus->cases), 'targets' => count($targets),
        'assertions' => count($ids), 'testIds' => $ids, 'concurrentTransactionsProven' => true,
        'defaultClockRollover' => true, 'negativeControl' => 'real-mutant-rejected', 'extracted' => $extracted,
    ];
});
