<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Tracking;

use Mn\Recommendations\Tracking\TrackingConventions;
use PHPUnit\Framework\TestCase;

/**
 * R13: the retention cutoff is 13 calendar months back, clamped to the end
 * of a shorter month (no overflow into the next month).
 */
class TrackingConventionsTest extends TestCase
{
    public function testRetentionCutoffClampsToTheEndOfAShorterMonth(): void
    {
        static::assertSame('2025-02-28', TrackingConventions::retentionCutoff(new \DateTimeImmutable('2026-03-31', new \DateTimeZone('UTC'))));
        static::assertSame('2025-10-24', TrackingConventions::retentionCutoff(new \DateTimeImmutable('2026-11-24', new \DateTimeZone('UTC'))));
    }
}
