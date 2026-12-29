<?php
declare(strict_types=1);

$source = realpath(getenv('LEKALO_PHP_SRC') ?: dirname(__DIR__, 2) . '/lekalo-php/src');
if (!$source || !is_file(dirname($source) . '/scripts/lib/version-matrix.php')) {
    fwrite(STDERR, "Set LEKALO_PHP_SRC to the src directory of a current lekalo-php checkout.\n");
    exit(1);
}
require dirname($source) . '/scripts/lib/version-matrix.php';

exit(Lekalo\Tests\Matrix\run(['tests/laravel.php'], [
    '/work/lekalo-php-laravel' => dirname(__DIR__),
    '/work/lekalo-php' => dirname($source),
], '/work/lekalo-php-laravel'));
