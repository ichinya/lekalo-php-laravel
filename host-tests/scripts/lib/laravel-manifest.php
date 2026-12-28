<?php
/** Byte framing for the shipped PHP/Laravel adapter (issue #32). */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/laravel-json.php';

const DIRECTORY = HOST . '/adapters/php-laravel';
const MANIFEST = DIRECTORY . '/adapter.manifest.json';

function digest(string $bytes): string
{
    return 'sha256:' . hash('sha256', $bytes);
}

function frame(string $path, string $bytes): string
{
    $header = $path . "\0" . pack('J', strlen($bytes)) . "\0";
    return pack('J', strlen($header) + strlen($bytes)) . $header . $bytes;
}

function packageDigest(object $manifest, array $files): string
{
    $copy = clone $manifest;
    unset($copy->manifestDigest);
    $copy->integrity = clone $manifest->integrity;
    $copy->integrity->packageDigest = 'sha256:' . str_repeat('0', 64);
    $hash = hash_init('sha256');
    foreach ($files as $name => $bytes) {
        hash_update($hash, frame($name, $bytes));
    }
    hash_update($hash, frame('adapter.manifest.json', canonical($copy)));
    return 'sha256:' . hash_final($hash);
}
