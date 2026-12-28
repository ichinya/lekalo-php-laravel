<?php
/** JSON handling shared by the staged Laravel checks. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use RuntimeException;
use Throwable;

const HOST = __DIR__ . '/../..';
const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

function document(string $path): object
{
    return json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
}

/** Keep empty objects distinct from arrays and order object keys by UTF-8 bytes. */
function canonical(mixed $value): string
{
    if (is_array($value)) {
        return '[' . implode(',', array_map(canonical(...), $value)) . ']';
    }
    if (is_object($value)) {
        $fields = get_object_vars($value);
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $key => $child) {
            $parts[] = json_encode((string) $key, JSON_FLAGS) . ':' . canonical($child);
        }
        return '{' . implode(',', $parts) . '}';
    }
    return json_encode($value, JSON_FLAGS);
}

/** Whitespace is part of the digest for staged inputs and manifests. */
function prettyJson(object|array $value, int $indent = 2): string
{
    $text = json_encode($value, JSON_FLAGS | JSON_PRETTY_PRINT);
    return preg_replace_callback('/^ +/m', fn($m) => str_repeat(' ', intdiv(strlen($m[0]), 4) * $indent), $text) . "\n";
}

final class GateFailure extends RuntimeException
{
    public function __construct(string $reason, public readonly mixed $detail)
    {
        parent::__construct($reason);
    }
}

function requireCase(bool $condition, string $reason, mixed $detail = null): void
{
    if (!$condition) {
        throw new GateFailure($reason, $detail);
    }
}

function gate(callable $run): void
{
    try {
        echo json_encode($run(), JSON_FLAGS), "\n";
    } catch (Throwable $e) {
        $failure = $e instanceof GateFailure
            ? ['reason' => $e->getMessage(), 'detail' => $e->detail]
            : ['reason' => 'invalid-input', 'detail' => $e->getMessage()];
        fwrite(STDERR, json_encode(['ok' => false] + $failure, JSON_FLAGS | JSON_PRETTY_PRINT) . "\n");
        exit(1);
    }
}
