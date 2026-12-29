<?php
/** Loopback-only clients for the disposable reference applications and their lock barriers. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use CurlHandle;
use PDO;
use PDOException;

require_once __DIR__ . '/laravel-json.php';

const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

function referenceUrl(string $name, int $port): string
{
    $url = getenv($name) ?: "http://127.0.0.1:$port";
    $parts = parse_url($url);
    requireCase(in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        && in_array($parts['host'] ?? '', LOOPBACK, true)
        && !array_diff(array_keys($parts), ['scheme', 'host', 'port']), 'loopback-http-only', $name);
    return $url;
}

function referenceDatabase(string $url, bool $reader = false): PDO
{
    $parts = parse_url($url);
    requireCase(in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true)
        && in_array($parts['host'] ?? '', LOOPBACK, true) && ($parts['path'] ?? '') === '/lekalo_reference'
        && !isset($parts['query']) && !isset($parts['fragment']), 'dedicated-loopback-database-only');
    $host = trim($parts['host'], '[]');
    $port = $parts['port'] ?? 5432;
    $user = $reader ? 'reference_reader' : rawurldecode($parts['user'] ?? 'postgres');
    return new PDO("pgsql:host=$host;port=$port;dbname=lekalo_reference;connect_timeout=5",
        $user, rawurldecode($parts['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function expectSqlError(PDO $connection, string $sql, string $expected): void
{
    $connection->beginTransaction();
    try {
        $connection->exec($sql);
        throw new GateFailure('unexpected-write', $expected);
    } catch (PDOException $error) {
        requireCase($error->getCode() === $expected, 'wrong-sqlstate', [$expected, $error->getCode()]);
    } finally {
        $connection->rollBack();
    }
}

final class ReferenceClient
{
    private int $serial = 0;

    public function __construct(
        public readonly string $base,
        public readonly PDO $db,
        private readonly PDO $observer,
        private readonly ?string $peer = null,
    ) {}

    public function ready(): void
    {
        foreach (array_unique([$this->base, $this->peer ?? $this->base]) as $url) {
            $handle = $this->handle('/health', base: $url);
            curl_setopt($handle, CURLOPT_TIMEOUT, 1);
            for ($i = 0; $i < 100; ++$i) {
                if (curl_exec($handle) !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200) {
                    continue 2;
                }
                usleep(100_000);
            }
            throw new GateFailure('server-unavailable', $url);
        }
    }

    public function reset(): void
    {
        $this->db->exec('TRUNCATE reference_planning, reference_receipts');
    }

    private function handle(
        string $path, string $method = 'GET', array|string|null $body = null,
        ?string $key = null, array $headers = [], ?string $base = null,
    ): CurlHandle {
        $headers += ['X-Actor' => 'user-a', 'X-Tenant' => 'workspace-a', 'Content-Type' => 'application/json'];
        if ($method !== 'GET') {
            $headers['Idempotency-Key'] ??= $key ?? 'request-' . ++$this->serial;
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $handle = curl_init(($base ?? $this->base) . $path);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_FLAGS));
        }
        return $handle;
    }

    private function response(CurlHandle $handle, string|false|null $body, ?int $expected): array
    {
        $url = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        requireCase(is_string($body) && curl_errno($handle) === 0, 'http-failed', [$url, curl_error($handle)]);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        requireCase($expected === null || $status === $expected, 'http-status', [$url, $expected, $status, $data]);
        return [$status, $data];
    }

    public function request(
        string $path, string $method = 'GET', array|string|null $body = null,
        ?string $key = null, array $headers = [], int $status = 200,
    ): array {
        $handle = $this->handle($path, $method, $body, $key, $headers);
        return $this->response($handle, curl_exec($handle), $status)[1];
    }

    /** Dispatch while the barrier is held. Inspect the waiters from another
     * session so pg_stat_activity is refreshed on each poll. */
    private function blocked(array $handles, string $lock, string $waiters, string $failure): array
    {
        $multi = curl_multi_init();
        try {
            $this->db->beginTransaction();
            $this->db->exec($lock);
            foreach ($handles as $handle) {
                requireCase(curl_multi_add_handle($multi, $handle) === CURLM_OK, 'curl-add');
            }
            $deadline = hrtime(true) + 3_000_000_000;
            do {
                requireCase(curl_multi_exec($multi, $running) === CURLM_OK, 'curl-dispatch');
                if ($this->db->inTransaction()) {
                    $count = (int) $this->observer->query($waiters)->fetchColumn();
                    if ($count === count($handles)) {
                        $this->db->rollBack();
                    } else {
                        requireCase($running === count($handles) && hrtime(true) < $deadline, $failure, $count);
                    }
                }
                if ($running) {
                    curl_multi_select($multi, 0.025);
                }
            } while ($running);
            return array_map(fn($h) => $this->response($h, curl_multi_getcontent($h), null), $handles);
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    public function concurrent(array $first, array $second): array
    {
        $handles = [$this->handle(...$first), $this->handle(...($second + ['base' => $this->peer]))];
        return $this->blocked($handles,
            "SELECT 1 FROM reference_actors WHERE tenant='workspace-a' AND user_id='user-a' FOR UPDATE",
            "SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()
             AND application_name IN ('reference-node','reference-laravel') AND wait_event_type='Lock'",
            'expected-two-blocked-transactions');
    }

    public function checkForwarding(): void
    {
        // Each request goes to the writer. Only a query from the reader role
        // blocked by this exact session proves the route was delegated.
        $pid = (int) $this->db->query('SELECT pg_backend_pid()')->fetchColumn();
        foreach (['today', 'backlog', 'carry-over'] as $route) {
            [[$status, $body]] = $this->blocked([$this->handle("/planning/$route")],
                'LOCK TABLE reference_planning IN ACCESS EXCLUSIVE MODE',
                "SELECT count(*) FROM pg_stat_activity WHERE datname=current_database()
                 AND usename='reference_reader' AND wait_event_type='Lock' AND $pid = ANY(pg_blocking_pids(pid))",
                "reader-not-forwarded-$route");
            requireCase($status === 200 && is_array($body['items']), 'reader-response', $route);
        }
    }
}
