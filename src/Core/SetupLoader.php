<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Loads setups in the sales channel's language, memoized per request
 * (several placements and elements on one page often share setups).
 *
 * @internal
 */
class SetupLoader implements ResetInterface
{
    /** @var array<string, ?SetupEntity> language chain + setup id => setup (null: doesn't exist) */
    private array $setups = [];

    /**
     * @param EntityRepository<SetupCollection> $setupRepository
     */
    public function __construct(private readonly EntityRepository $setupRepository)
    {
    }

    public function load(string $setupId, SalesChannelContext $context): ?SetupEntity
    {
        return $this->loadMany([$setupId], $context)->get(strtolower($setupId));
    }

    /**
     * The existing setups among the ids, in the order of the ids. Inactive setups are included.
     *
     * @param array<string> $setupIds
     */
    public function loadMany(array $setupIds, SalesChannelContext $context): SetupCollection
    {
        $language = implode('|', $context->getContext()->getLanguageIdChain());
        $ids = array_values(array_unique(array_map(strtolower(...), $setupIds)));

        $missing = [];
        foreach ($ids as $id) {
            if (!\array_key_exists($language . $id, $this->setups)) {
                if (Uuid::isValid($id)) {
                    $missing[] = $id;
                } else {
                    $this->setups[$language . $id] = null;
                }
            }
        }

        if ($missing !== []) {
            $criteria = new Criteria($missing);
            $criteria->setTitle('mn-recommendations::setup-loader');
            $loaded = $this->setupRepository->search($criteria, $context->getContext())->getEntities();
            foreach ($missing as $id) {
                $this->setups[$language . $id] = $loaded->get($id);
            }
        }

        $setups = new SetupCollection();
        foreach ($ids as $id) {
            $setup = $this->setups[$language . $id];
            if ($setup !== null) {
                $setups->add($setup);
            }
        }

        return $setups;
    }

    public function reset(): void
    {
        $this->setups = [];
    }
}
