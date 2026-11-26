<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\BoxSettings;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The presentation of a product's assigned setups as the merchant configured
 * it (FEAT-0008 R3, R6): the first `mn-recommendations` element with source
 * `assigned` in the product's effective layout.
 *
 * - Layout: the sales channel product's cmsPageId. Core has already resolved
 *   it: inherited from the parent, else the sales channel's default product
 *   layout (ProductSubscriber::setDefaultLayout()).
 * - Slot config: the slot translation of the first language of the context's
 *   chain that has one (language, parent, system language), as the DAL reads
 *   a translated field.
 * - Then the product's slot config overrides, merged as core's
 *   ProductDetailRoute does (EntityCmsSlotConfigInheritanceBuilder and
 *   SalesChannelCmsPageLoader::overrideArray()): the parent's, then the
 *   variant's translation per language, languages from the parent language
 *   to the request language (the parent read from `language.parent_id`, as
 *   core does), field by field per slot, keyed by slot id or by page id first.
 * - The first slot (sections, blocks and slots in page order) whose resulting
 *   `source` is `assigned` gives `presentation` (`tabs` only with that value)
 *   and `boxSettings` (repaired as the element reads them).
 *
 * Without a layout or such an element: null (the route uses `stacked` and
 * no box settings).
 *
 * @internal
 */
class ProductLayoutElementLookup
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{presentation: string, boxSettings: BoxSettings|null}|null
     */
    public function find(ProductEntity $product, SalesChannelContext $context): ?array
    {
        $pageId = $product->getCmsPageId();
        if ($pageId === null || !Uuid::isValid(strtolower($pageId))) {
            return null;
        }
        $pageId = strtolower($pageId);
        $chain = $context->getContext()->getLanguageIdChain();
        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        // slots of the element in page order with their translations in the language chain
        $rows = $this->connection->fetchAllAssociative(
            '# mn-recommendations::product-layout-element
            SELECT LOWER(HEX(slot.id)) AS slot_id, LOWER(HEX(translation.language_id)) AS language_id, translation.config
            FROM cms_section section
            INNER JOIN cms_block block ON block.cms_section_id = section.id AND block.cms_section_version_id = section.version_id
            INNER JOIN cms_slot slot ON slot.cms_block_id = block.id AND slot.cms_block_version_id = block.version_id
            LEFT JOIN cms_slot_translation translation ON translation.cms_slot_id = slot.id AND translation.cms_slot_version_id = slot.version_id
                AND translation.language_id IN (:languages)
            WHERE section.cms_page_id = :page AND section.cms_page_version_id = :version AND section.version_id = :version
              AND slot.type = :type
            ORDER BY section.position, block.position, slot.slot, slot.id',
            [
                'languages' => array_map(Uuid::fromHexToBytes(...), $chain),
                'page' => Uuid::fromHexToBytes($pageId),
                'version' => $live,
                'type' => RecommendationsCmsElementResolver::TYPE,
            ],
            ['languages' => ArrayParameterType::BINARY],
        );
        if ($rows === []) {
            return null;
        }

        /** @var array<string, array<string, array<string, mixed>>> $bySlot slot id => language id => config */
        $bySlot = [];
        foreach ($rows as $row) {
            $slotId = (string) $row['slot_id'];
            $bySlot[$slotId] ??= [];
            if ($row['language_id'] !== null && \is_string($row['config'])) {
                $config = json_decode($row['config'], true);
                if (\is_array($config)) {
                    $bySlot[$slotId][(string) $row['language_id']] = $config;
                }
            }
        }

        $overrides = $this->productOverrides($product, $pageId, $context);

        foreach ($bySlot as $slotId => $translations) {
            $config = [];
            // the DAL's translated field: the first language of the chain with a value
            foreach ($chain as $languageId) {
                if (isset($translations[$languageId])) {
                    $config = $translations[$languageId];
                    break;
                }
            }
            if (\is_array($overrides[$slotId] ?? null)) {
                $config = self::overrideArray($config, $overrides[$slotId]);
            }

            if (self::value($config, 'source') !== RecommendationsCmsElementResolver::SOURCE_ASSIGNED) {
                continue;
            }

            return [
                'presentation' => self::value($config, 'presentation') === StoreApiConventions::PRESENTATION_TABS
                    ? StoreApiConventions::PRESENTATION_TABS
                    : StoreApiConventions::PRESENTATION_STACKED,
                'boxSettings' => BoxSettings::fromArray(self::value($config, 'boxSettings')),
            ];
        }

        return null;
    }

    /**
     * The product's merged slot config overrides for the page, as core's
     * ProductDetailRoute builds them.
     *
     * @return array<array-key, mixed>
     */
    private function productOverrides(ProductEntity $product, string $pageId, SalesChannelContext $context): array
    {
        $productIds = array_values(array_filter([$product->getParentId(), $product->getId()]));
        $languageId = $context->getLanguageId();

        // the request language and its parent (read like core's
        // EntityCmsSlotConfigInheritanceBuilder, not from the context's
        // chain, whose system language is a fallback, not necessarily a parent)
        $rows = $this->connection->fetchAllAssociative(
            '# mn-recommendations::product-slot-config
            SELECT LOWER(HEX(translation.product_id)) AS product_id, LOWER(HEX(translation.language_id)) AS language_id,
                   translation.slot_config, LOWER(HEX(language.parent_id)) AS parent_language_id
            FROM language
            LEFT JOIN product_translation translation ON translation.product_id IN (:products)
                AND translation.product_version_id = :version
                AND translation.language_id IN (language.id, language.parent_id)
                AND translation.slot_config IS NOT NULL
            WHERE language.id = :language',
            [
                'products' => array_map(Uuid::fromHexToBytes(...), $productIds),
                'version' => Uuid::fromHexToBytes($context->getVersionId()),
                'language' => Uuid::fromHexToBytes($languageId),
            ],
            ['products' => ArrayParameterType::BINARY],
        );
        $parentLanguageId = $rows[0]['parent_language_id'] ?? null;
        // from the parent language to the request language, as core merges them
        $languages = \is_string($parentLanguageId) && $parentLanguageId !== '' ? [$parentLanguageId, $languageId] : [$languageId];

        // per language the variant's own translation wins over the parent's (core's buildInheritedProductTranslations())
        $byLanguage = [];
        foreach ($rows as $row) {
            $slotConfig = \is_string($row['slot_config']) ? json_decode($row['slot_config'], true) : null;
            if (!\is_array($slotConfig) || !\is_string($row['language_id'])) {
                continue;
            }
            $rowLanguageId = $row['language_id'];
            if ($row['product_id'] === $product->getParentId()) {
                $byLanguage[$rowLanguageId] ??= $slotConfig;
            } else {
                $byLanguage[$rowLanguageId] = $slotConfig;
            }
        }

        // field by field per slot, from the parent language to the request language
        $merged = [];
        foreach ($languages as $chainLanguageId) {
            foreach ($byLanguage[$chainLanguageId] ?? [] as $slotId => $fields) {
                if (\is_array($fields) && $fields !== []) {
                    $merged[$slotId] = array_replace(\is_array($merged[$slotId] ?? null) ? $merged[$slotId] : [], $fields);
                }
            }
        }

        // SalesChannelCmsPageLoader: overrides may be keyed by the page id
        return \is_array($merged[$pageId] ?? null) ? $merged[$pageId] : $merged;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function value(array $config, string $key): mixed
    {
        $field = $config[$key] ?? null;

        return \is_array($field) ? ($field['value'] ?? null) : null;
    }

    /**
     * SalesChannelCmsPageLoader::overrideArray(): maps merge recursively, lists and scalars replace.
     *
     * @param array<array-key, mixed> $original
     * @param array<array-key, mixed> $override
     *
     * @return array<array-key, mixed>
     */
    private static function overrideArray(array $original, array $override): array
    {
        foreach ($override as $key => $value) {
            $originalValue = $original[$key] ?? null;
            if (\is_array($originalValue) && \is_array($value) && !array_is_list($originalValue) && !array_is_list($value)) {
                $original[$key] = self::overrideArray($originalValue, $value);

                continue;
            }
            $original[$key] = $value;
        }

        return $original;
    }
}
