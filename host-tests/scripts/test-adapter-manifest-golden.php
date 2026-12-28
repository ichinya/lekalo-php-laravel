<?php
/** Verify identity, compatibility, file and package digests, and default permissions. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

require_once __DIR__ . '/lib/laravel-manifest.php';

gate(function (): array {
    $manifest = document(MANIFEST);
    $id = 'lekalo-target-php-laravel';
    requireCase($manifest->schemaVersion === 'lekalo/adapter-manifest/v0.6.4', 'schema-version', $manifest->schemaVersion);
    requireCase($manifest->identity === 'dev.lekalo.adapter-manifest@0.6.4', 'identity', $manifest->identity);
    requireCase($manifest->adapter->id === $id, 'adapter-id', $manifest->adapter->id);
    $protocols = $manifest->compatibility->protocolVersions;
    $versions = $manifest->compatibility->irVersions;
    requireCase(in_array('0.3.2', $protocols, true), 'protocol-compatibility', implode(',', $protocols));
    requireCase(in_array('0.2.16', $versions, true), 'ir-compatibility', implode(',', $versions));
    requireCase(in_array('0.6.4', $protocols, true) && in_array('lint', $manifest->capabilities->operations, true),
        'lint-compatibility', $id);

    $files = [];
    $root = realpath(DIRECTORY) . DIRECTORY_SEPARATOR;
    foreach ($manifest->integrity->files as $file) {
        $path = $file->path;
        $asset = realpath($root . $path);
        requireCase($asset !== false && str_starts_with($asset, $root) && is_file($asset)
            && !isset($files[$path]), 'asset-integrity', $path);
        $bytes = file_get_contents($asset);
        $actual = digest($bytes);
        $size = strlen($bytes);
        if ($path === 'adapter.php') {
            requireCase($file->digest === $actual, 'entry-digest', "manifest=$file->digest actual=$actual");
            requireCase($file->bytes === $size, 'entry-length', "manifest=$file->bytes actual=$size");
        } else {
            requireCase($size === $file->bytes && $actual === $file->digest, 'asset-integrity', $path);
        }
        $files[$path] = $bytes;
    }
    requireCase(isset($files['adapter.php']), 'entry-missing', 'adapter.php is not in integrity.files');
    $expected = $manifest->integrity->packageDigest;
    $actual = packageDigest($manifest, $files);
    requireCase($expected === $actual, 'package-digest', "manifest=$expected actual=$actual");
    requireCase($manifest->hooks === [], 'hooks', 'hooks must be empty');
    $network = $manifest->permissions->network->mode;
    requireCase($network === 'denied', 'network', $network);
    return ['ok' => true, 'adapter' => $id, 'bytes' => strlen($files['adapter.php'])];
});
