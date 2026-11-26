<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Psr\Log\AbstractLogger;

/**
 * Collects log lines as "<level> <message>".
 */
final class ListLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $messages = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->messages[] = (\is_string($level) ? $level : 'log') . ' ' . $message;
    }
}
