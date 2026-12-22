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

use Pinoox\Component\Migration\Migrator;
use Pinoox\Component\Terminal;
use Pinoox\Component\Database\DatabaseConfig;
use Pinoox\Component\Database\DevDB\DevDbRuntime;
use Pinoox\Portal\Database\DB;
use Pinoox\Support\SystemConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// the "name" and "description" arguments of AsCommand replace the
// static $defaultName and $defaultDescription properties
#[AsCommand(
    name: 'migrate',
    description: 'Run pending database migrations for an app or platform',
    aliases: ['mg'],
)]

class MigrateCommand extends Terminal
{
    use SelectsMigrationPackage;

    /**
     * Configure the command
     */
    protected function configure(): void
    {
        $this
            ->setHelp(
                <<<'HELP'
Runs new migration files from database/migrations/.

Examples:
  php pinoox migrate
  php pinoox migrate com_my_shop
  php pinoox migrate all
  php pinoox migrate --all
  php pinoox migrate --apps=com_app_a,com_app_b
  php pinoox migrate --status
  php pinoox migrate --reset
  php pinoox migrate --fresh
  php pinoox migrate --refresh

Related:
  php pinoox migrate:rollback --step=1
  php pinoox migrate:drop
  php pinoox migrate:fresh
HELP
            )
            ->addArgument('package', InputArgument::OPTIONAL, 'App package, platform, or all. Leave empty to pick from the list.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Run migrations for platform and all installed apps in dependency order')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of packages to migrate in dependency order')
            ->addOption('continue-on-error', null, InputOption::VALUE_NONE, 'Continue migrating remaining packages when one fails (multi-package mode)')
            ->addOption('ignore-fk', 'f', InputOption::VALUE_NONE, 'Disable foreign key checks during migration')
            ->addOption('dbconfig', null, InputOption::VALUE_NONE, 'Print the active database connection settings')
            ->addOption('devdb', null, InputOption::VALUE_NONE, 'Run migrations using Pinoox DevDB in local development')
            ->addOption('preview', null, InputOption::VALUE_NONE, 'Preview DevDB schema metadata without writing project DevDB files')
            ->addOption('status', 's', InputOption::VALUE_NONE, 'Show which migrations ran and which are pending')
            ->addOption('reset', 'r', InputOption::VALUE_NONE, 'Rollback all migration batches via down()')
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Drop package tables, clear history, then migrate')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Rollback all batches via down(), then migrate again')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Run even when tables already exist');
    }

    /**
     * Execute the command
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);
        $io = new SymfonyStyle($input, $output);
        $ignoreFk = $input->getOption('ignore-fk');
        $showStatus = $input->getOption('status');
        $reset = $input->getOption('reset');
        $fresh = $input->getOption('fresh');
        $refresh = $input->getOption('refresh');
        $force = $input->getOption('force');

        if ($input->getOption('devdb') || $input->getOption('preview')) {
            $_ENV['DB_CONNECTION'] = 'devdb';
            $_SERVER['DB_CONNECTION'] = 'devdb';
            putenv('DB_CONNECTION=devdb');

            if ($input->getOption('preview')) {
                $previewPath = sys_get_temp_dir() . '/pinoox_devdb_preview_' . uniqid();
                $_ENV['DEVDB_PATH'] = $previewPath;
                $_SERVER['DEVDB_PATH'] = $previewPath;
                putenv('DEVDB_PATH=' . $previewPath);
            }

            SystemConfig::clearCache();
        }

        if ($input->getOption('dbconfig')) {
            $config = DB::connection()->getConfig();
            unset($config['password']);
            $io->title('Pinoox Database Configuration');
            $io->writeln(json_encode($config, JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $continueOnError = (bool) $input->getOption('continue-on-error');

        try {
            $packages = $this->resolveMigrationPackages(
                $input,
                $output,
                $io,
                reverseOrder: (bool) $reset,
                strictCycles: !$showStatus,
            );
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if (count($packages) === 1) {
            return $this->executeForPackage(
                package: $packages[0],
                input: $input,
                io: $io,
                ignoreFk: (bool) $ignoreFk,
                showStatus: (bool) $showStatus,
                reset: (bool) $reset,
                fresh: (bool) $fresh,
                refresh: (bool) $refresh,
                force: (bool) $force,
            );
        }

        $io->title('Pinoox Migration (Multi-App)');
        $io->definitionList(
            ['Order' => implode(' -> ', $packages)],
            ['Count' => (string) count($packages)],
        );

        $summaryRows = [];
        $failures = 0;

        foreach ($packages as $pkg) {
            $io->section('Package: ' . $pkg);
            $code = $this->executeForPackage(
                package: $pkg,
                input: $input,
                io: $io,
                ignoreFk: (bool) $ignoreFk,
                showStatus: (bool) $showStatus,
                reset: (bool) $reset,
                fresh: (bool) $fresh,
                refresh: (bool) $refresh,
                force: (bool) $force,
                printTitle: false,
            );

            $ok = $code === Command::SUCCESS;
            $summaryRows[] = [$pkg, $ok ? 'OK' : 'FAILED'];

            if (!$ok) {
                $failures++;
                if (!$continueOnError) {
                    break;
                }
            }
        }

        $io->section('Multi-App Migration Summary');
        $io->table(['Package', 'Result'], $summaryRows);

        if ($failures > 0) {
            $io->error(sprintf('%d package(s) failed.', $failures));

            return Command::FAILURE;
        }

        $io->success(sprintf('Completed migrations across %d package(s).', count($summaryRows)));

        return Command::SUCCESS;
    }

    private function executeForPackage(
        string $package,
        InputInterface $input,
        SymfonyStyle $io,
        bool $ignoreFk,
        bool $showStatus,
        bool $reset,
        bool $fresh,
        bool $refresh,
        bool $force,
        bool $printTitle = true,
    ): int {
        $this->printHeader($io, $package, $printTitle);

        if (DatabaseConfig::requestedConnectionName() === 'auto' && DatabaseConfig::isDevDb()) {
            $io->warning('Database not available. Using Pinoox DevDB for local development.');
        } elseif (DatabaseConfig::isDevDb()) {
            $io->note('Using Pinoox DevDB for local development.');
        }

        if ($showStatus) {
            return $this->showStatus($package, $io);
        }

        $foreignKeyChecksDisabled = false;

        try {
            if ($fresh) {
                $result = (new Migrator($package))->fresh();
                $this->printMessages($io, $result);
                return Command::SUCCESS;
            }

            if ($refresh) {
                $result = (new Migrator($package))->refresh();
                $this->printMessages($io, $result);
                return Command::SUCCESS;
            }

            if ($reset) {
                $result = (new Migrator($package))->reset();
                $this->printMessages($io, $result);
                return Command::SUCCESS;
            }

            if ($ignoreFk && $this->supportsMySqlForeignKeyChecks($package)) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                $foreignKeyChecksDisabled = true;
                $io->note('Foreign key checks are disabled for this migration run.');
            } elseif ($ignoreFk) {
                $io->note('Foreign key checks option is ignored for this connection driver.');
            }

            $migrator = new Migrator($package, 'run', ['force' => $force]);
            $result = $migrator->run();

            if ($input->getOption('preview')) {
                $runtime = new DevDbRuntime();
                $io->section('DevDB Preview');
                $io->writeln(json_encode($runtime->export()['schema'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return Command::SUCCESS;
            }

            $this->printResult($io, $result);

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        } finally {
            if ($foreignKeyChecksDisabled) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }
    }

    private function printHeader(SymfonyStyle $io, string $package, bool $printTitle = true): void
    {
        if ($printTitle) {
            $io->title('Pinoox Migration');
        }

        $connectionName = DB::connectionNameForPackage($package);
        $connection = DB::getConnection($connectionName);
        $config = $connection->getConfig();

        $io->definitionList(
            ['Package' => $package],
            ['Connection' => $this->displayConnectionName($package, $connectionName)],
            ['Database' => $config['database'] ?? '-'],
            ['Table prefix' => $connection->getTablePrefix() ?: '(none)']
        );
    }

    private function supportsMySqlForeignKeyChecks(string $package): bool
    {
        try {
            $connectionName = DB::connectionNameForPackage($package);
            $driver = strtolower((string) DB::getConnection($connectionName)->getDriverName());

            return in_array($driver, ['mysql', 'mariadb'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    private function displayConnectionName(string $package, string $connectionName): string
    {
        if ($package === 'platform') {
            return 'default';
        }

        $prefix = 'app_' . preg_replace('/[^A-Za-z0-9_]+/', '_', $package) . '_';

        if (str_starts_with($connectionName, $prefix)) {
            return substr($connectionName, strlen($prefix)) ?: 'default';
        }

        return $connectionName === 'platform' ? 'default' : $connectionName;
    }

    private function printResult(SymfonyStyle $io, array $result): void
    {
        if (isset($result['executed']) || isset($result['skipped'])) {
            $executed = $result['executed'] ?? [];
            $skipped = $result['skipped'] ?? [];

            if (!empty($executed)) {
                $io->section('Executed');
                $io->listing($executed);
            }

            if (!empty($skipped)) {
                $io->section('Skipped');
                $io->listing($skipped);
            }

            if (empty($executed) && empty($skipped)) {
                $io->success('Nothing to migrate.');
                return;
            }

            $io->success(sprintf(
                'Migration completed. Executed: %d, skipped: %d, total: %d.',
                count($executed),
                count($skipped),
                $result['total'] ?? count($executed) + count($skipped)
            ));

            return;
        }

        $this->printMessages($io, $result);
    }

    private function printMessages(SymfonyStyle $io, array $messages): void
    {
        foreach ($messages as $message) {
            if ($message === 'Nothing to migrate.') {
                $io->success($message);
                continue;
            }

            $io->writeln((string)$message);
        }
    }

    /**
     * Show migration status
     */
    private function showStatus(string $app, SymfonyStyle $io): int
    {
        try {
            $records = (new Migrator($app))->status();

            if (empty($records)) {
                $io->success("There are no migrations for package: " . $app);
                return Command::SUCCESS;
            }

            $rows = array_map(static fn($record) => [
                $record['migration'],
                $record['batch'] ?? '-',
                $record['status'] === 'migrated' ? 'Done' : 'Pending',
                $record['created_at'] ?? '-',
            ], $records);

            $io->table(['Migration', 'Batch', 'Status', 'Created at'], $rows);

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }
    }
}

