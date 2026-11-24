<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\Validation\BoxSettingsValidator;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingEntity;
use Mn\Recommendations\Migration\Migration1795430000PlacementBoxSettings;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Box settings per placement and sales channel (FEAT-0002 R1, R4, R5): the
 * column, Admin API validation, reading without an additional query and
 * cache invalidation.
 *
 * The rows use placement names no extension registers, so the test never
 * touches a shop's placement settings (UNIQUE per placement and sales
 * channel); it deletes its rows in finally.
 */
class BoxSettingsStorageTest extends IntegrationTestCase
{
    private const PLACEMENT_PREFIX = 'mnRecommendationsBoxTest';

    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    /** @var list<string> placement setting ids, deleted after the test */
    private array $created = [];

    /** @var list<list<string>> invalidated tags per write */
    private array $tags = [];

    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $invalidator = static::service(RecommendationCacheInvalidator::class);
        $this->listener = function (EntityWrittenContainerEvent $event) use ($invalidator): void {
            $this->tags[] = $invalidator->tagsFor($event);
        };
        $this->dispatcher()->addListener(EntityWrittenContainerEvent::class, $this->listener);
        static::service(PlacementSettings::class)->reset();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->listener !== null) {
                $this->dispatcher()->removeListener(EntityWrittenContainerEvent::class, $this->listener);
                $this->listener = null;
            }
        } finally {
            try {
                if ($this->created !== []) {
                    static::connection()->executeStatement(
                        'DELETE FROM mn_recommendation_placement_setting WHERE id IN (:ids)',
                        ['ids' => Uuid::fromHexToBytesList($this->created)],
                        ['ids' => ArrayParameterType::BINARY],
                    );
                    $this->created = [];
                }
            } finally {
                static::service(PlacementSettings::class)->reset();
                parent::tearDown();
            }
        }
    }

    public function testTheValidatorIsRegisteredForWrites(): void
    {
        static::assertContains(
            [static::service(BoxSettingsValidator::class), 'validate'],
            $this->dispatcher()->getListeners(PreWriteValidationEvent::class),
        );
    }

    public function testAfterTheMigrationRowsWithoutBoxSettingsReadNull(): void
    {
        $column = static::connection()->fetchAssociative(
            'SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => Migration1795430000PlacementBoxSettings::TABLE, 'column' => Migration1795430000PlacementBoxSettings::COLUMN],
        );
        static::assertIsArray($column, 'the migration has run');
        static::assertSame('json', strtolower((string) $column['DATA_TYPE']));
        static::assertSame('YES', $column['IS_NULLABLE']);
        static::assertNull($column['COLUMN_DEFAULT'], 'rows that existed before the migration are NULL');

        // a row as FEAT-0001 wrote it: no box settings in the payload
        $id = $this->createRow(self::PLACEMENT_PREFIX . 'Legacy', null, withBoxSettings: false);

        // running the migration again changes nothing
        (new Migration1795430000PlacementBoxSettings())->update(static::connection());

        static::assertNull($this->storedJson($id));
        static::assertNull($this->entity($id)->getBoxSettings());
        static::assertNull(static::service(PlacementSettings::class)->boxSettings(self::PLACEMENT_PREFIX . 'Legacy', static::salesChannelId()));
    }

    public function testAnAdminApiWriteWithoutNameAndImageIsRejected(): void
    {
        $id = Uuid::randomHex();
        $this->created[] = $id;

        $response = static::adminApi('POST', '/api/mn-recommendation-placement-setting', $this->payload($id, self::PLACEMENT_PREFIX . 'NoName', [
            'v' => 1, 'size' => 'compact', 'parts' => ['price', 'addToCart'],
        ]));

        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED]], $this->errors($response));
        static::assertFalse($this->exists($id));
    }

    public function testAnAdminApiWriteWithAnUnknownPartIsRejected(): void
    {
        $id = Uuid::randomHex();
        $this->created[] = $id;

        $response = static::adminApi('POST', '/api/mn-recommendation-placement-setting', $this->payload($id, self::PLACEMENT_PREFIX . 'Unknown', [
            'v' => 1, 'size' => 'normal', 'parts' => ['name', 'description'],
        ]));

        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_INVALID]], $this->errors($response));
        static::assertFalse($this->exists($id));
    }

    public function testAnInvalidPatchOfAnExistingRowIsRejectedAndChangesNothing(): void
    {
        $id = $this->createRow(self::PLACEMENT_PREFIX . 'Patch', self::COMPACT);
        $before = $this->storedJson($id);
        static::assertNotNull($before);

        $response = static::adminApi('PATCH', '/api/mn-recommendation-placement-setting/' . $id, ['boxSettings' => [
            'v' => 1, 'size' => 'compact', 'parts' => ['price'],
        ]]);

        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED]], $this->errors($response));
        static::assertSame($before, $this->storedJson($id), 'stored JSON unchanged');
        static::assertSame(self::COMPACT, $this->entity($id)->getBoxSettings());
    }

    public function testASyncApiWriteIsValidatedToo(): void
    {
        $id = Uuid::randomHex();
        $this->created[] = $id;

        $response = static::adminApi('POST', '/api/_action/sync', ['placementSettings' => [
            'entity' => 'mn_recommendation_placement_setting',
            'action' => 'upsert',
            'payload' => [$this->payload($id, self::PLACEMENT_PREFIX . 'Sync', ['v' => 1, 'size' => 'compact', 'parts' => ['price']])],
        ]]);

        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED]], $this->errors($response));
        static::assertFalse($this->exists($id));
    }

    public function testAValidWriteIsStoredAndReadWithoutAnAdditionalQuery(): void
    {
        $placement = self::PLACEMENT_PREFIX . 'Valid';
        $id = Uuid::randomHex();
        $this->created[] = $id;

        static::json(static::adminApi('POST', '/api/mn-recommendation-placement-setting', $this->payload($id, $placement, [
            'v' => 1, 'size' => 'compact', 'parts' => ['price', 'name', 'image'],
        ])), 204);

        // stored as written; BoxSettings puts the parts in PARTS order when reading
        $written = ['v' => 1, 'size' => 'compact', 'parts' => ['price', 'name', 'image']];
        static::assertSame($written, $this->entity($id)->getBoxSettings());
        $read = static::json(static::adminApi('GET', '/api/mn-recommendation-placement-setting/' . $id));
        static::assertIsArray($read['data'] ?? null);
        static::assertSame($written, $read['data']['boxSettings'] ?? null, 'readable through the Admin API');

        // one query for the setup, the active flag and the box settings of every placement of the channel
        $real = static::connection();
        $counting = $this->createMock(Connection::class);
        $counting->expects(static::once())->method('fetchAllAssociative')
            ->willReturnCallback(static fn (string $sql, array $params = [], array $types = []): array => $real->fetchAllAssociative($sql, $params, $types));
        $settings = new PlacementSettings($counting);

        static::assertFalse($settings->isActive($placement, static::salesChannelId()));
        $boxSettings = $settings->boxSettings($placement, strtoupper(static::salesChannelId()));
        static::assertInstanceOf(BoxSettings::class, $boxSettings);
        static::assertSame(self::COMPACT, $boxSettings->toArray());
        static::assertTrue($boxSettings->isCompact());

        // the shop's service reads the same
        static::assertSame(self::COMPACT, static::service(PlacementSettings::class)->boxSettings($placement, static::salesChannelId())?->toArray());

        // and switching back to "not customised"
        static::json(static::adminApi('PATCH', '/api/mn-recommendation-placement-setting/' . $id, ['boxSettings' => null]), 204);
        static::service(PlacementSettings::class)->reset();
        static::assertNull($this->storedJson($id));
        static::assertNull(static::service(PlacementSettings::class)->boxSettings($placement, static::salesChannelId()));
    }

    public function testAWriteOfOnlyTheBoxSettingsInvalidatesThePlacement(): void
    {
        $placement = self::PLACEMENT_PREFIX . 'Cache';
        $id = $this->createRow($placement, null, withBoxSettings: false);
        $this->tags = [];

        static::json(static::adminApi('PATCH', '/api/mn-recommendation-placement-setting/' . $id, ['boxSettings' => self::COMPACT]), 204);

        static::assertNotSame([], $this->tags, 'no write event seen');
        static::assertContains(RecommendationCacheInvalidator::placementTag($placement), array_merge(...$this->tags));
        static::assertSame(self::COMPACT, $this->entity($id)->getBoxSettings());
    }

    public function testASystemContextWriteIsNotValidated(): void
    {
        $placement = self::PLACEMENT_PREFIX . 'System';
        $id = $this->createRow($placement, ['v' => 1, 'size' => 'compact', 'parts' => ['price']]);

        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['price']], $this->entity($id)->getBoxSettings(), 'stored as written');
        // and repaired when read for rendering
        static::assertSame(['name', 'price'], static::service(PlacementSettings::class)->boxSettings($placement, static::salesChannelId())?->getParts());
    }

    /**
     * Creates a placement setting through the DAL in the system context (not validated).
     *
     * @param array<string, mixed>|null $boxSettings
     */
    private function createRow(string $placement, ?array $boxSettings, bool $withBoxSettings = true): string
    {
        $id = Uuid::randomHex();
        $this->created[] = $id;
        $payload = ['id' => $id, 'placement' => $placement, 'salesChannelId' => static::salesChannelId(), 'active' => false];
        if ($withBoxSettings) {
            $payload['boxSettings'] = $boxSettings;
        }
        static::repository('mn_recommendation_placement_setting')->create([$payload], static::adminContext());

        return $id;
    }

    /**
     * @param array<string, mixed> $boxSettings
     *
     * @return array<string, mixed>
     */
    private function payload(string $id, string $placement, array $boxSettings): array
    {
        return ['id' => $id, 'placement' => $placement, 'salesChannelId' => static::salesChannelId(), 'active' => false, 'boxSettings' => $boxSettings];
    }

    private function entity(string $id): PlacementSettingEntity
    {
        $entity = static::repository('mn_recommendation_placement_setting')->search(new Criteria([$id]), static::adminContext())->first();
        static::assertInstanceOf(PlacementSettingEntity::class, $entity);

        return $entity;
    }

    private function exists(string $id): bool
    {
        return static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_placement_setting WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]) !== false;
    }

    private function storedJson(string $id): ?string
    {
        $json = static::connection()->fetchOne('SELECT box_settings FROM mn_recommendation_placement_setting WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]);
        static::assertNotFalse($json, 'row missing');

        return \is_string($json) ? $json : null;
    }

    /**
     * The JSON pointer suffix and code of each error of a rejected write.
     *
     * @return list<array{string, string}>
     */
    private function errors(Response $response): array
    {
        $body = static::json($response, 400);
        static::assertIsArray($body['errors'] ?? null);

        $errors = [];
        foreach ($body['errors'] as $error) {
            static::assertIsArray($error);
            $pointer = $error['source']['pointer'] ?? '';
            static::assertIsString($pointer);
            static::assertIsString($error['code']);
            // the pointer starts with the command's path, e.g. "/0" or "/placementSettings/0"; never the field root
            static::assertMatchesRegularExpression('#/boxSettings/\d+$#', $pointer);
            $errors[] = [(string) preg_replace('#^.*?(/boxSettings/\d+)$#', '$1', $pointer), $error['code']];
        }

        return $errors;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
