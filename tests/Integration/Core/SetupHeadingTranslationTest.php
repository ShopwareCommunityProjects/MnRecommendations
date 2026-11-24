<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Entity\Setup\SetupDefaultTranslationSubscriber;
use Mn\Recommendations\Migration\Migration1795440000SetupDefaultTranslation;
use Mn\Recommendations\Tests\Integration\CrossCutting\CrossCuttingTestCase;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PostWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A setup heading saved in any language is read back in that language
 * (FEAT-0001 R26, FEAT-0002 R13).
 *
 * Root cause of the bug (T14): the DAL reads translated fields with a
 * subquery whose FROM is the translation row in the system default language
 * (Defaults::LANGUAGE_SYSTEM); the rows of the context's other languages are
 * LEFT JOINed to that row (core TranslationFieldResolver::getTranslationQuery).
 * Without a system-language row the subquery returns nothing, so the heading
 * reads null in every language, although the German row exists. Core only
 * demands that row on insert when a translated field is Required
 * (TranslationsAssociationFieldSerializer); the heading is optional, and the
 * administration drops a null or empty heading from the create changeset, so
 * a setup created in German had no system-language row.
 *
 * The fix: SetupDefaultTranslationSubscriber adds an empty (heading NULL)
 * system-language row in the same transaction whenever a setup (or one of
 * its translations) is inserted and that row is missing;
 * Migration1795440000SetupDefaultTranslation adds it to existing setups.
 *
 * Uses S3 of tests/ci/seed/cross-cutting.php (German) for the storefront.
 */
class SetupHeadingTranslationTest extends CrossCuttingTestCase
{
    private const HEADING_DE = 'MN-REC T14 Überschrift nur auf Deutsch';

    /** @var list<string> setups created outside create(), deleted after the test */
    private array $setups = [];

    private bool $subscriberRemoved = false;

    protected function tearDown(): void
    {
        try {
            if ($this->subscriberRemoved) {
                $this->dispatcher()->addListener(PostWriteValidationEvent::class, [static::service(SetupDefaultTranslationSubscriber::class), 'ensureDefaultTranslation']);
                $this->subscriberRemoved = false;
            }
        } finally {
            try {
                if ($this->setups !== []) {
                    $ids = $this->setups;
                    $this->setups = [];
                    static::repository('mn_recommendation_setup')->delete(
                        array_map(static fn (string $id): array => ['id' => $id], $ids),
                        static::adminContext(),
                    );
                }
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testTheSubscriberIsRegistered(): void
    {
        static::assertContains(
            [static::service(SetupDefaultTranslationSubscriber::class), 'ensureDefaultTranslation'],
            $this->dispatcher()->getListeners(PostWriteValidationEvent::class),
        );
    }

    public function testAHeadingSavedOnlyInGermanIsReadInGermanAndShownInAGermanChannel(): void
    {
        $s3 = self::germanChannel();
        $productId = $this->germanVisibleProduct($s3['id']);

        // as the administration creates it with German as content language: only the heading, no translations
        $setupId = Uuid::randomHex();
        $this->setups[] = $setupId;
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', [
            'id' => $setupId,
            'name' => 'MN-REC T14 German only',
            'type' => WidgetFakeType::NAME,
            'config' => ['v' => 1, 'ids' => [$productId]],
            'maxProducts' => 8,
            'active' => true,
            'heading' => self::HEADING_DE,
        ], ['sw-language-id' => $s3['languageId']]), 204);

        static::assertSame([Defaults::LANGUAGE_SYSTEM => null, $s3['languageId'] => self::HEADING_DE], $this->storedHeadings($setupId));

        // Admin API in German: the heading and the translated heading
        $german = $this->readSetup($setupId, $s3['languageId']);
        static::assertSame(self::HEADING_DE, $german['heading'] ?? null);
        static::assertSame(self::HEADING_DE, $german['translated']['heading'] ?? null);

        // in the system language there is no heading (no fallback to another language)
        $default = $this->readSetup($setupId, Defaults::LANGUAGE_SYSTEM);
        static::assertNull($default['translated']['heading'] ?? null);

        // storefront: the widget in the German channel shows it
        $this->newBrowser();
        $response = $this->request('GET', rtrim($s3['url'], '/') . '/widgets/mn-recommendations?' . http_build_query([
            'placement' => 'mn-recommendations',
            'setupId' => $setupId,
        ]), xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), substr((string) $response->getContent(), 0, 500));
        static::assertStringContainsString(htmlspecialchars(self::HEADING_DE), (string) $response->getContent());
    }

    public function testEveryWritePathGetsTheDefaultRow(): void
    {
        $german = self::germanChannel()['languageId'];

        // Sync API with German translations only
        $synced = Uuid::randomHex();
        $this->setups[] = $synced;
        static::json(static::adminApi('POST', '/api/_action/sync', ['setups' => [
            'entity' => 'mn_recommendation_setup',
            'action' => 'upsert',
            'payload' => [[...$this->setupPayload($synced), 'translations' => [$german => ['heading' => 'MN-REC T14 sync']]]],
        ]]), 200);
        static::assertSame([Defaults::LANGUAGE_SYSTEM => null, $german => 'MN-REC T14 sync'], $this->storedHeadings($synced));

        // code writing in a German context (system source)
        $coded = Uuid::randomHex();
        $this->setups[] = $coded;
        static::repository('mn_recommendation_setup')->create([[...$this->setupPayload($coded), 'heading' => 'MN-REC T14 code']], $this->germanContext($german));
        static::assertSame([Defaults::LANGUAGE_SYSTEM => null, $german => 'MN-REC T14 code'], $this->storedHeadings($coded));

        // a setup without any heading, created in German, also gets it
        $empty = Uuid::randomHex();
        $this->setups[] = $empty;
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', $this->setupPayload($empty), ['sw-language-id' => $german]), 204);
        static::assertArrayHasKey(Defaults::LANGUAGE_SYSTEM, $this->storedHeadings($empty));
    }

    public function testAnExistingDefaultHeadingIsKept(): void
    {
        $german = self::germanChannel()['languageId'];
        $setupId = Uuid::randomHex();
        $this->setups[] = $setupId;
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', [
            ...$this->setupPayload($setupId),
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['heading' => 'MN-REC T14 default'], $german => ['heading' => 'MN-REC T14 deutsch']],
        ]), 204);
        $before = $this->storedRows($setupId);

        // a later German edit leaves the default row alone
        static::json(static::adminApi('PATCH', '/api/mn-recommendation-setup/' . $setupId, ['heading' => 'MN-REC T14 deutsch neu'], ['sw-language-id' => $german]), 204);

        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'MN-REC T14 default', $german => 'MN-REC T14 deutsch neu'], $this->storedHeadings($setupId));
        static::assertSame($before[Defaults::LANGUAGE_SYSTEM], $this->storedRows($setupId)[Defaults::LANGUAGE_SYSTEM]);
    }

    /**
     * The repair runs on the shared setup table of the test shop: it only adds
     * the missing system-language row to setups that lack one (this test's
     * $broken setup and any other such setup), never changes a setup that has
     * it, which $intact proves on this test's own data.
     */
    public function testTheMigrationRepairsExistingSetupsAndLeavesOthersUnchanged(): void
    {
        $german = self::germanChannel()['languageId'];

        // the state before the fix: a German-only setup without a system-language row
        $this->dispatcher()->removeListener(PostWriteValidationEvent::class, [static::service(SetupDefaultTranslationSubscriber::class), 'ensureDefaultTranslation']);
        $this->subscriberRemoved = true;
        $broken = Uuid::randomHex();
        $this->setups[] = $broken;
        static::repository('mn_recommendation_setup')->create([[...$this->setupPayload($broken), 'heading' => 'MN-REC T14 alt']], $this->germanContext($german));
        $this->dispatcher()->addListener(PostWriteValidationEvent::class, [static::service(SetupDefaultTranslationSubscriber::class), 'ensureDefaultTranslation']);
        $this->subscriberRemoved = false;

        $intact = Uuid::randomHex();
        $this->setups[] = $intact;
        static::repository('mn_recommendation_setup')->create([[
            ...$this->setupPayload($intact),
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['heading' => 'MN-REC T14 intact'], $german => ['heading' => 'MN-REC T14 heil']],
        ]], static::adminContext());

        static::assertSame([$german => 'MN-REC T14 alt'], $this->storedHeadings($broken));
        // the bug: the German heading reads null even in German
        static::assertNull($this->readSetup($broken, $german)['translated']['heading'] ?? null);
        $intactBefore = $this->storedRows($intact);

        // touches only setups without a system-language row (shared table)
        (new Migration1795440000SetupDefaultTranslation())->update(static::connection());

        static::assertSame([Defaults::LANGUAGE_SYSTEM => null, $german => 'MN-REC T14 alt'], $this->storedHeadings($broken));
        static::assertSame('MN-REC T14 alt', $this->readSetup($broken, $german)['translated']['heading'] ?? null);
        static::assertSame($intactBefore, $this->storedRows($intact));

        // runs again without changes
        $repaired = $this->storedRows($broken);
        (new Migration1795440000SetupDefaultTranslation())->update(static::connection());
        static::assertSame($repaired, $this->storedRows($broken));
    }

    /**
     * @return array<string, mixed>
     */
    private function setupPayload(string $id): array
    {
        return ['id' => $id, 'name' => 'MN-REC T14 ' . $id, 'type' => WidgetFakeType::NAME, 'config' => ['v' => 1, 'ids' => []], 'maxProducts' => 8, 'active' => true];
    }

    private function germanContext(string $languageId): Context
    {
        return new Context(new SystemSource(), [], Defaults::CURRENCY, [$languageId, Defaults::LANGUAGE_SYSTEM]);
    }

    private function germanVisibleProduct(string $germanChannelId): string
    {
        return $this->createProduct([
            'visibilities' => [
                ['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ['salesChannelId' => $germanChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
        ]);
    }

    /**
     * @return array<string, mixed> the setup as the Admin API returns it in the language
     */
    private function readSetup(string $id, string $languageId): array
    {
        $found = static::json(static::adminApi('POST', '/api/search/mn-recommendation-setup', ['ids' => [$id]], ['sw-language-id' => $languageId]));
        static::assertIsArray($found['data'] ?? null);
        $setup = $found['data'][0] ?? null;
        static::assertIsArray($setup, 'setup ' . $id . ' found');

        /** @var array<string, mixed> $setup */
        return $setup;
    }

    /**
     * @return array<string, string|null> heading by language id (hex)
     */
    private function storedHeadings(string $setupId): array
    {
        return array_map(static fn (array $row): ?string => $row['heading'], $this->storedRows($setupId));
    }

    /**
     * @return array<string, array{heading: string|null, created_at: string, updated_at: string|null}> by language id (hex)
     */
    private function storedRows(string $setupId): array
    {
        $rows = static::connection()->fetchAllAssociative(
            'SELECT LOWER(HEX(language_id)) AS language, heading, created_at, updated_at FROM mn_recommendation_setup_translation
             WHERE mn_recommendation_setup_id = :id ORDER BY language_id = :system DESC, language_id',
            ['id' => Uuid::fromHexToBytes($setupId), 'system' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['language']] = [
                'heading' => $row['heading'] === null ? null : (string) $row['heading'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
            ];
        }

        return $result;
    }

    /**
     * @return array{id: string, languageId: string, url: string}
     */
    private static function germanChannel(): array
    {
        $id = self::env('MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_ID', 'tests/ci/seed/cross-cutting.php');
        $url = self::env('MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_URL', 'tests/ci/seed/cross-cutting.php');
        $languageId = static::connection()->fetchOne('SELECT LOWER(HEX(language_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]);
        static::assertIsString($languageId);
        static::assertNotSame(Defaults::LANGUAGE_SYSTEM, $languageId, 'S3 is not in the system language');

        return ['id' => $id, 'languageId' => $languageId, 'url' => $url];
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
