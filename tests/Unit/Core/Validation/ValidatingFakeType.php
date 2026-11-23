<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Validation;

use Mn\Recommendations\Tests\Unit\Core\Double\FakeType;

/**
 * A FakeType whose validateConfig() returns fixed error keys and records the configs it saw.
 */
class ValidatingFakeType extends FakeType
{
    /** @var list<array<string, mixed>> */
    public array $validated = [];

    /**
     * @param list<string> $errors
     */
    public function __construct(string $name, private readonly array $errors = [])
    {
        parent::__construct($name);
    }

    public function validateConfig(array $config): array
    {
        $this->validated[] = $config;

        return $this->errors;
    }
}
