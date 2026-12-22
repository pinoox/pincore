<?php

/**
 *      ****  *  *     *  ****  ****  *    *
 *      *  *  *  * *   *  *  *  *  *   *  *
 *      ****  *  *  *  *  *  *  *  *    *
 *      *     *  *   * *  *  *  *  *   *  *
 *      *     *  *    **  ****  ****  *    *
 * @author   Pinoox
 * @link https://www.pinoox.com/
 * @link https://www.pinoox.com/
 * @license  https://opensource.org/licenses/MIT MIT License
 */

namespace Pinoox\Terminal\Migrate;

use Pinoox\Component\Migration\MigrationToolkit;
use Pinoox\Component\Terminal;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'migrate:status',
    description: 'Show migration status for an app or platform',
    aliases: ['mg:status'],
)]

class MigrateStatusCommand extends Terminal
{
    use SelectsMigrationPackage;

    private string $package;

    private $mig = null;

    protected function configure(): void
    {
        $this
            ->setHelp("Examples:\n  php pinoox migrate:status com_my_shop\n  php pinoox migrate:status all\n  php pinoox migrate:status --all\n  php pinoox migrate:status --apps=com_app_a,com_app_b")
            ->addArgument('package', InputArgument::OPTIONAL, 'App package, platform, or all. Leave empty to pick from the list.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Show migration status for platform and all installed apps')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of packages to inspect');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);

        $io = new SymfonyStyle($input, $output);

        try {
            $packages = $this->resolveMigrationPackages($input, $output, $io, strictCycles: false);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if (count($packages) === 1) {
            $this->package = $packages[0];
            $this->init();
            $this->status();

            return Command::SUCCESS;
        }

        $allRows = [];
        $hasErrors = false;

        foreach ($packages as $pkg) {
            $toolkit = new MigrationToolkit();
            $toolkit->package($pkg)->action('status')->load();

            if (!$toolkit->isSuccess()) {
                $hasErrors = true;
                $io->warning(sprintf('%s: %s', $pkg, implode('; ', $toolkit->getErrors())));
                continue;
            }

            $migrations = $toolkit->getMigrations();
            if (empty($migrations)) {
                continue;
            }

            $this->package = $pkg;
            $allRows = array_merge($allRows, $this->getRows($migrations));
        }

        if ($allRows === []) {
            $io->success('There are no migrations across the selected packages.');

            return $hasErrors ? Command::FAILURE : Command::SUCCESS;
        }

        $io->title('Migration status (' . count($packages) . ' packages)');
        $io->table(['App', 'Migration', 'Batch', 'Status', 'Created at'], $allRows);

        return $hasErrors ? Command::FAILURE : Command::SUCCESS;
    }

    private function init()
    {
        $this->mig = new  MigrationToolkit();
        $this->mig->package($this->package)
            ->action('status')
            ->load();

        if (!$this->mig->isSuccess()) {
            $this->error($this->mig->getErrors());
        }
    }

    private function status()
    {
        $migrations = $this->mig->getMigrations();

        if (empty($migrations)) {
            $this->success('There are no migrations!');
            $this->stop();
        }

        $this->success('Migration status for app: ');
        $this->info($this->package);
        $this->newLine();
        $this->table(['App', 'Migration', 'Batch', 'Status', 'Created at'], $this->getRows($migrations));
    }

    private function getRows($migrations): array
    {
        $rows = [];
        foreach ($migrations as $m) {
            $status = !empty($m['sync']) ? 'Done' : 'Pending';
            $batch = $m['sync']['batch'] ?? null;
            $rows[] = [
                $this->package,
                $m['fileName'],
                $batch,
                $status,
                $this->createdAt($m['fileName'], $m['migrationFile'] ?? null),
            ];
        }
        return $rows;
    }

    private function createdAt(string $fileName, ?string $file): string
    {
        if (preg_match('/^(\d{4})_(\d{2})_(\d{2})_(\d{2})(\d{2})(\d{2})_/', $fileName, $matches)) {
            return sprintf(
                '%s-%s-%s %s:%s:%s',
                $matches[1],
                $matches[2],
                $matches[3],
                $matches[4],
                $matches[5],
                $matches[6]
            );
        }

        return is_string($file) && is_file($file) ? date('Y-m-d H:i:s', filemtime($file)) : '-';
    }

}

