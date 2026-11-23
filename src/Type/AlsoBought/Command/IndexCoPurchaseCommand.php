<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought\Command;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rebuilds the "customers also bought" pairs now, instead of waiting for the
 * daily scheduled task, and prints the number of pairs per sales channel.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Rebuilds the "customers also bought" co-purchase pairs')]
class IndexCoPurchaseCommand extends Command
{
    public const NAME = 'mn:recommendations:index-co-purchase';

    public function __construct(
        private readonly CoPurchaseIndexer $indexer,
        private readonly Connection $connection,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->setDescription('Rebuilds the "customers also bought" co-purchase pairs')
            ->addOption('sales-channel-id', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these sales channels (default: all)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $ids = array_values(array_map('strval', (array) $input->getOption('sales-channel-id')));
        try {
            $pairs = $this->indexer->rebuild($ids === [] ? null : $ids);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::INVALID;
        }

        $names = $this->names(array_map('strval', array_keys($pairs)));
        $rows = [];
        foreach ($pairs as $salesChannelId => $count) {
            $rows[] = [$salesChannelId, $names[$salesChannelId] ?? '', $count];
        }
        $io->table(['Sales channel', 'Name', 'Pairs'], $rows);
        $io->success(\sprintf('Co-purchase pairs rebuilt for %d sales channel(s).', \count($pairs)));

        return self::SUCCESS;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(sales_channel_id)) AS id, name FROM sales_channel_translation
             WHERE sales_channel_id IN (:ids) AND language_id = :language',
            ['ids' => Uuid::fromHexToBytesList($ids), 'language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
            ['ids' => ArrayParameterType::BINARY],
        ) as $row) {
            $names[(string) $row['id']] = (string) $row['name'];
        }

        return $names;
    }
}
