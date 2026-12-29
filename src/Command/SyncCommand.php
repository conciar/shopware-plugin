<?php declare(strict_types=1);

namespace Conciar\Shopware\Command;

use Conciar\Shopware\Connection\ApiException;
use Conciar\Shopware\Connection\State;
use Conciar\Shopware\Sync\Sync;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('conciar:sync', 'Exchange orders, stock and shipments with Conciar now')]
class SyncCommand extends Command
{
    public function __construct(private readonly Sync $sync, private readonly State $state)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('products', null, InputOption::VALUE_NONE, 'Go through all products too');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            if ($input->getOption('products')) {
                $run = Uuid::randomHex();
                $this->state->set('run', ['id' => $run, 'at' => time(), 'done' => false]);
                for ($after = null; ($after = $this->sync->productsPage($run, $after)) !== null;) {
                    $output->write('.');
                }
            }
            $this->sync->exchange();
        } catch (ApiException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }
        $output->writeln('Done.');

        return self::SUCCESS;
    }
}
