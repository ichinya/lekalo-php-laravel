<?php
/** Independent Draft 2020-12 validation using the pinned PHP package's test dependencies. */
declare(strict_types=1);

namespace Lekalo\Laravel\Tests;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\Validator;
use function Lekalo\Tests\Contracts\loadContract;

require_once __DIR__ . '/laravel-json.php';
require_once HOST . '/tests/external/lekalo-php/tests/contracts/schema.php';

const FIXTURES = HOST . '/tests/fixtures/php-laravel';

final class Contract
{
    private Validator $validator;
    private Schema $schema;

    public function __construct(string $name)
    {
        $package = str_starts_with($name, 'php-') ? 'lekalo-php' : 'lekalo-php-laravel';
        $this->validator = new Validator(null, 64, false);
        // Validation must not populate optional fields or change the canonical bytes.
        $this->validator->parser()->setOption('allowDefaults', false);
        $this->schema = loadContract($this->validator->loader(),
            HOST . "/tests/external/$package/contracts", "$name.schema.v0.4.0.json");
    }

    public function accept(string $case, object $value): void
    {
        $error = $this->validator->schemaValidation($value, $this->schema);
        if ($error !== null) {
            throw new GateFailure($case, self::signals($error));
        }
    }

    public function reject(string $case, object $value, ?callable $expected = null): void
    {
        $error = $this->validator->schemaValidation($value, $this->schema);
        requireCase($error !== null, $case, 'Unexpectedly accepted');
        if ($expected !== null) {
            $signals = self::signals($error);
            foreach ($signals as [$keyword, $path]) {
                if ($expected($keyword, $path)) {
                    return;
                }
            }
            throw new GateFailure("$case:wrong-reason", $signals);
        }
    }

    /** Retain nested causes below properties, items and local references. */
    private static function signals(ValidationError $error): array
    {
        $signals = [[$error->keyword(), $error->data()->fullPath()]];
        foreach ($error->subErrors() as $child) {
            array_push($signals, ...self::signals($child));
        }
        return $signals;
    }

    public function canonicalFixture(string $path): object
    {
        $raw = file_get_contents($path);
        $value = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $this->accept(basename($path) . ':schema', $value);
        requireCase(canonical($value) === trim($raw), 'noncanonical-fixture', basename($path));
        return $value;
    }
}
