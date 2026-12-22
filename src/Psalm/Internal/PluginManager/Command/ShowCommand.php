<?php

declare(strict_types=1);

namespace Psalm\Internal\PluginManager\Command;

use Override;
use Psalm\Internal\PluginManager\PluginListFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function getcwd;
use function strtolower;

/**
 * @internal
 */
final class ShowCommand extends Command
{
    public function __construct(
        private readonly PluginListFactory $plugin_list_factory,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->setName('show')
            ->setDescription('Lists enabled and available plugins')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to Psalm config file')
            ->addUsage('[-c path/to/psalm.xml]');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $current_dir = (string) getcwd();

        $config_file_path = $input->getOption('config');

        $plugin_list = ($this->plugin_list_factory)($current_dir, $config_file_path);

        $plugins_by_status = [
            'Enabled' => $plugin_list->getEnabled(),
            'Available' => $plugin_list->getAvailable(),
        ];

        foreach ($plugins_by_status as $status => $plugins) {
            $io->section($status);

            if ($plugins === []) {
                $io->note('No plugins ' . strtolower($status));
                continue;
            }

            $rows = [];
            foreach ($plugins as $class => $package) {
                $rows[] = [$package, $class];
            }

            $io->table(['Package', 'Class'], $rows);
        }

        return 0;
    }
}
