<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Controller\Admin;

use Mn\Recommendations\Assignment\AdminSalesChannelLookup;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Controller\Admin\EffectiveAssignmentController;
use Mn\Recommendations\Tests\Unit\Assignment\StaticAssignmentSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * The effective-assignment endpoint's input handling and the case without any
 * sales channel; the resolution itself is covered by AssignmentResolverTest and
 * the integration tests.
 */
class EffectiveAssignmentControllerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function withoutSalesChannel(): iterable
    {
        yield 'own assignments' => [StaticAssignmentSource::OWN, 'own', [StaticAssignmentSource::U]];
        yield 'a variant uses its parent' => [StaticAssignmentSource::VARIANT, 'parent', [StaticAssignmentSource::U]];
        yield 'a variant with own ones uses them' => [StaticAssignmentSource::VARIANT_OWN, 'own', [StaticAssignmentSource::T]];
        yield 'categories need a channel' => [StaticAssignmentSource::SHIRT, 'none', []];
    }

    /**
     * @param list<string> $setupIds
     */
    #[DataProvider('withoutSalesChannel')]
    public function testWithoutAnySalesChannelOwnAndParentAssignmentsAreResolved(string $productId, string $source, array $setupIds): void
    {
        $lookup = $this->createMock(AdminSalesChannelLookup::class);
        $lookup->method('productExists')->willReturn(true);
        $lookup->method('defaultSalesChannelId')->willReturn(null);
        $contextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);
        $contextFactory->expects(static::never())->method('create');
        $assignments = new StaticAssignmentSource();
        $controller = new EffectiveAssignmentController(new AssignmentResolver($assignments), $lookup, $contextFactory, $assignments);

        $response = $controller->effectiveAssignment(strtoupper($productId), new Request(), Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
        static::assertSame(
            ['productId' => $productId, 'salesChannelId' => null, 'source' => $source, 'setupIds' => $setupIds, 'category' => null],
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testUppercaseIdsAreAcceptedAndLowercased(): void
    {
        $salesChannelId = '0190dddddddddddddddddddddddddd01';
        $lookup = $this->createMock(AdminSalesChannelLookup::class);
        $lookup->expects(static::once())->method('productExists')->with(StaticAssignmentSource::OWN)->willReturn(true);
        $lookup->expects(static::once())->method('salesChannelExists')->with($salesChannelId)->willReturn(false);
        $assignments = new StaticAssignmentSource();
        $controller = new EffectiveAssignmentController(new AssignmentResolver($assignments), $lookup, $this->createMock(AbstractSalesChannelContextFactory::class), $assignments);

        $response = $controller->effectiveAssignment(
            strtoupper(StaticAssignmentSource::OWN),
            new Request(['salesChannelId' => strtoupper($salesChannelId)]),
            Context::createDefaultContext(),
        );

        // valid ids of an unknown channel: 404, not 400
        static::assertSame(404, $response->getStatusCode());
    }

    public function testInvalidIdsAreRejected(): void
    {
        $lookup = $this->createMock(AdminSalesChannelLookup::class);
        $lookup->method('productExists')->willReturn(true);
        $assignments = new StaticAssignmentSource();
        $controller = new EffectiveAssignmentController(new AssignmentResolver($assignments), $lookup, $this->createMock(AbstractSalesChannelContextFactory::class), $assignments);

        static::assertSame(400, $controller->effectiveAssignment('not-an-id', new Request(), Context::createDefaultContext())->getStatusCode());
        static::assertSame(400, $controller->effectiveAssignment(StaticAssignmentSource::OWN, new Request(['salesChannelId' => 'nope']), Context::createDefaultContext())->getStatusCode());
    }
}
