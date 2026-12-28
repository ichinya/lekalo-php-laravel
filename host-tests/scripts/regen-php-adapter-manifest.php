<?php
/** Regenerate the adapter manifest in the staged host checkout. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-manifest.php';

function withoutManifestDigest(mixed $value): mixed
{
    if (is_array($value)) {
        return array_map(withoutManifestDigest(...), $value);
    }
    if (is_object($value)) {
        $value = clone $value;
        unset($value->manifestDigest);
        foreach ($value as $key => $child) {
            $value->$key = withoutManifestDigest($child);
        }
    }
    return $value;
}

gate(function (): array {
    $manifest = document(MANIFEST);
    $bytes = file_get_contents(DIRECTORY . '/adapter.php');
    $entry = (object) ['path' => 'adapter.php', 'digest' => digest($bytes), 'bytes' => strlen($bytes)];
    // Refresh the file claim before hashing the manifest's own contribution.
    foreach ($manifest->integrity->files as $index => $file) {
        if ($file->path === $entry->path) {
            $manifest->integrity->files[$index] = $entry;
        }
    }
    $digest = packageDigest(withoutManifestDigest($manifest), [$entry->path => $bytes]);
    $manifest->integrity->packageDigest = $digest;

    // The committed manifest uses two spaces per indentation level.
    $text = preg_replace_callback('/^ +/m', fn($m) => str_repeat(' ', intdiv(strlen($m[0]), 2)),
        json_encode($manifest, JSON_FLAGS | JSON_PRETTY_PRINT)) . "\n";
    requireCase(file_put_contents(MANIFEST, $text) === strlen($text), 'manifest-write', MANIFEST);
    return ['ok' => true, 'entryDigest' => $entry->digest, 'packageDigest' => $digest, 'bytes' => $entry->bytes];
});
