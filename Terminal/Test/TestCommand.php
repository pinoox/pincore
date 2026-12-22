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

namespace Pinoox\Terminal\Test;

use Pinoox\Component\Package\AppDependency;
use Pinoox\Component\Terminal;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Portal\Config;
use Pinoox\Support\SystemConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'test',
    description: 'Run Pest/PHPUnit tests for an app or platform',
    aliases: ['pest'],
)]

class TestCommand extends Terminal
{
    use SelectsTestPackage;

    /** @var list<string> */
    private const PLATFORM_SUITES = [
        'Pinoox',
        'Server',
        'Routing',
        'Http',
        'App',
        'Portal',
        'Installer',
        'Theme',
        'Config',
        'Database',
        'Cli',
        'Integration',
        'Unit',
    ];

    protected function configure(): void
    {
        $this
            ->setHelp(<<<'HELP'
Run platform or app tests with Pest.

Examples:
  php pinoox test
  php pinoox test all
  php pinoox test --all
  php pinoox test --all --apps-only
  php pinoox test --apps=com_app_a,com_app_b
  php pinoox test platform --suite=Database
  php pinoox test com_my_shop --feature
  php pinoox test all --exclude-group=non-isolated
  php pinoox test --list-suites

Isolation:
  Most tests use com_test_* apps and pincore/tests/Fixtures/sandbox (auto-cleaned).
  Tests tagged @group non-isolated may read local pinker/state or need MySQL/Redis.
  Use --exclude-group=non-isolated for a fast isolated CI run.
  Add --with-non-isolated to include monorepo-only tests (read-only project apps).
HELP)
            ->addArgument('package', InputArgument::OPTIONAL, 'App package, platform, or all. Leave empty to pick from the list.')
            ->addOption('with-non-isolated', null, InputOption::VALUE_NONE, 'Include @group non-isolated tests (read-only project apps)')
            ->addOption('filter', 'f', InputOption::VALUE_REQUIRED, 'Run tests matching a name pattern')
            ->addOption('unit', 'u', InputOption::VALUE_NONE, 'Run only Unit tests')
            ->addOption('feature', null, InputOption::VALUE_NONE, 'Run only Feature tests')
            ->addOption('suite', 's', InputOption::VALUE_REQUIRED, 'Run a phpunit.xml testsuite (platform only)')
            ->addOption('group', 'g', InputOption::VALUE_REQUIRED, 'Run tests in a @group')
            ->addOption('exclude-group', null, InputOption::VALUE_REQUIRED, 'Skip tests in a @group (e.g. non-isolated)')
            ->addOption('coverage', 'c', InputOption::VALUE_NONE, 'Generate a code coverage report')
            ->addOption('app', 'a', InputOption::VALUE_REQUIRED, 'Same as package (alias)')
            ->addOption('apps', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of app packages to test in dependency order')
            ->addOption('apps-only', null, InputOption::VALUE_NONE, 'With --all/all, run only app tests and skip platform tests')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Run platform tests and every app that has a tests/ folder')
            ->addOption('list-suites', null, InputOption::VALUE_NONE, 'List platform test suites and exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);
        $io = new SymfonyStyle($input, $output);

        $this->primeIsolatedRuntimePaths();
        Config::name('~pinoox')->set('mode', 'test');

        if ($input->getOption('list-suites')) {
            $io->title('Platform test suites');
            $io->listing(self::PLATFORM_SUITES);
            $io->note('Run: php pinoox test platform --suite=Server');

            return Command::SUCCESS;
        }

        try {
            $appsOption = trim((string) ($input->getOption('apps') ?? ''));
            if ($appsOption !== '') {
                return $this->runSelectedApps($appsOption, $input, $io);
            }

            $package = $this->resolvePackage($input, $output, $io);
            $suite = (string) ($input->getOption('suite') ?? '');
            $appsOnly = (bool) $input->getOption('apps-only');

            if ($suite !== '' && $package !== 'platform' && $package !== 'all') {
                $io->warning('The --suite option applies to platform tests only. Running app test path instead.');
                $suite = '';
            }

            if ($suite !== '' && !in_array($suite, self::PLATFORM_SUITES, true)) {
                throw new \InvalidArgumentException(sprintf(
                    "Unknown testsuite '%s'. Run php pinoox test --list-suites.",
                    $suite,
                ));
            }

            if ($package === 'all') {
                if ($appsOnly) {
                    return $this->runAllAppsOnly($input, $io);
                }

                $testPaths = $this->allTestPaths($input, $suite);

                if ($testPaths === [] && $suite === '') {
                    $io->warning('No test directories found (platform or apps).');

                    return Command::SUCCESS;
                }

                $io->title('Pinoox Tests');
                $io->definitionList(
                    ['Package' => 'all'],
                    ['Target' => $suite !== '' ? "testsuite:{$suite} + app tests" : implode(', ', $testPaths)],
                );

                $this->primeAppTestPackage('platform');
                $command = $this->buildPestCommand($testPaths, $input, $suite, 'all');
                passthru($command, $exitCode);

                return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
            }

            $testPath = $this->resolveTestPath($package, $input, $suite);

            if ($suite === '' && !is_dir($testPath)) {
                $io->warning("No tests found for package '{$package}' at {$testPath}.");
                $io->section('Suggestions');
                $io->listing([
                    "Scaffold tests: php pinoox test:create AppBootTest {$package} --feature",
                    'Or create a new app with tests: php pinoox app:create ' . $package,
                    "Expected folder: apps/{$package}/tests/ (with bootstrap.php; package from app.php)",
                ]);

                return Command::SUCCESS;
            }

            $io->title('Pinoox Tests');
            $io->definitionList(
                ['Package' => $package],
                ['Target' => $suite !== '' ? "testsuite:{$suite}" : $testPath],
            );

            $this->primeAppTestPackage($package);
            $command = $this->buildPestCommand([$testPath], $input, $suite, $package);
            passthru($command, $exitCode);

            if ($exitCode !== 0) {
                $this->printAppTestHints($io, $package, $testPath);
            }

            return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
        } catch (\Exception $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function pestBinary(): string
    {
        $corePest = SystemConfig::corePath('vendor/bin/pest');

        return is_file($corePest) ? $corePest : path('~/vendor/bin/pest');
    }

    private function resolveTestPath(string $package, InputInterface $input, string $suite): string
    {
        if ($suite !== '') {
            return $this->testPath('platform');
        }

        if ($input->getOption('unit')) {
            $unitPath = $this->testPath($package, 'Unit');

            return is_dir($unitPath) ? $unitPath : $this->testPath($package);
        }

        if ($input->getOption('feature')) {
            $featurePath = $this->testPath($package, 'Feature');

            return is_dir($featurePath) ? $featurePath : $this->testPath($package);
        }

        return $this->testPath($package);
    }

    /**
     * @param list<string> $testPaths
     */
    private function buildPestCommand(array $testPaths, InputInterface $input, string $suite, ?string $package = null): string
    {
        $parts = [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->pestBinary()),
            '--configuration=' . escapeshellarg(SystemConfig::corePath('phpunit.xml')),
            '--colors=always',
        ];

        if ($package !== null && $package !== 'platform' && $package !== 'all') {
            $bootstrap = $this->testPath($package) . '/bootstrap.php';
            if (is_file($bootstrap)) {
                $parts[] = '--bootstrap=' . escapeshellarg($bootstrap);
            } else {
                $sharedBootstrap = SystemConfig::corePath('tests/app-bootstrap.php');
                if (is_file($sharedBootstrap)) {
                    $parts[] = '--bootstrap=' . escapeshellarg($sharedBootstrap);
                }
            }
        }

        $platformRoot = $this->testPath('platform');

        if ($suite !== '') {
            $parts[] = '--testsuite=' . escapeshellarg($suite);
        }

        foreach ($testPaths as $testPath) {
            if ($suite !== '' && $testPath === $platformRoot) {
                continue;
            }

            $parts[] = escapeshellarg($testPath);
        }

        if ($input->getOption('filter')) {
            $parts[] = '--filter=' . escapeshellarg((string) $input->getOption('filter'));
        }

        if ($input->getOption('group')) {
            $parts[] = '--group=' . escapeshellarg((string) $input->getOption('group'));
        }

        if ($input->getOption('exclude-group')) {
            $parts[] = '--exclude-group=' . escapeshellarg((string) $input->getOption('exclude-group'));
        } elseif (
            ($package === 'platform' || $package === 'all')
            && !$input->getOption('group')
            && !$input->getOption('with-non-isolated')
        ) {
            $parts[] = '--exclude-group=' . escapeshellarg('non-isolated');
        }

        if ($input->getOption('coverage')) {
            $parts[] = '--coverage';
        }

        $command = implode(' ', $parts);

        return $command;
    }

    private function primeAppTestPackage(string $package): void
    {
        if ($package === 'platform' || $package === 'all') {
            putenv('PINOOX_TEST_PACKAGE');
            unset($_ENV['PINOOX_TEST_PACKAGE'], $_SERVER['PINOOX_TEST_PACKAGE']);

            return;
        }

        putenv('PINOOX_TEST_PACKAGE=' . $package);
        $_ENV['PINOOX_TEST_PACKAGE'] = $package;
        $_SERVER['PINOOX_TEST_PACKAGE'] = $package;
    }

    private function primeIsolatedRuntimePaths(): void
    {
        $useProjectPaths = $this->envValue('PINOOX_TEST_USE_PROJECT_PATHS');
        if ($useProjectPaths === '1' || strtolower($useProjectPaths) === 'true') {
            return;
        }

        $runtime = rtrim(SystemConfig::corePath('tests/Fixtures/runtime'), '/\\');

        $this->setEnv('PINOOX_TEST_RUNTIME_PATH', $this->projectRelative($runtime));
        $this->setEnv('PINOOX_APPS_PATH', $this->projectRelative($runtime . '/apps'));
        $this->setEnv('PINOOX_PINKER_PATH', $this->projectRelative($runtime . '/pinker'));
        $this->setEnv('PINOOX_STORAGE_PATH', $this->projectRelative($runtime . '/storage'));
        $this->setEnv('PINOOX_PROJECT_REGISTRY_PATH', $this->projectRelative($runtime . '/project-apps.registry.php'));

        foreach ([
            $runtime,
            $runtime . '/apps',
            $runtime . '/pinker',
            $runtime . '/pinker/apps',
            $runtime . '/pinker/platform',
            $runtime . '/pinker/state',
            $runtime . '/pinker/state/platform',
            $runtime . '/pinker/wizard_tmp',
            $runtime . '/storage',
            $runtime . '/storage/pinion',
            $runtime . '/devdb',
        ] as $directory) {
            if (!is_dir($directory)) {
                @mkdir($directory, 0777, true);
            }
        }

        SystemConfig::clearCache();
    }

    private function setEnv(string $key, string $value): void
    {
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function envValue(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? $value : '';
    }

    private function projectRelative(string $path): string
    {
        $root = rtrim(str_replace('\\', '/', SystemConfig::rootPath()), '/');
        $path = str_replace('\\', '/', $path);

        if (str_starts_with($path, $root . '/')) {
            return substr($path, strlen($root) + 1);
        }

        return $path;
    }

    private function runSelectedApps(string $appsOption, InputInterface $input, SymfonyStyle $io): int
    {
        $packages = array_values(array_unique(array_filter(
            array_map(fn (string $pkg): string => $this->normalizePackageInput($pkg), explode(',', $appsOption)),
            static fn (string $pkg): bool => $pkg !== '',
        )));

        if ($packages === []) {
            throw new \InvalidArgumentException('No valid packages were provided to --apps.');
        }

        foreach ($packages as $pkg) {
            if (!AppEngine::exists($pkg)) {
                throw new \InvalidArgumentException(sprintf("Package '%s' was not found.", $pkg));
            }
        }

        return $this->runAppsBatch($packages, $input, $io);
    }

    private function runAllAppsOnly(InputInterface $input, SymfonyStyle $io): int
    {
        $packages = [];
        foreach (array_keys(AppEngine::all()) as $pkg) {
            if (is_dir($this->resolveTestPath((string) $pkg, $input, ''))) {
                $packages[] = (string) $pkg;
            }
        }

        if ($packages === []) {
            $io->warning('No app test directories found.');

            return Command::SUCCESS;
        }

        return $this->runAppsBatch($packages, $input, $io);
    }

    /**
     * @param list<string> $packages
     */
    private function runAppsBatch(array $packages, InputInterface $input, SymfonyStyle $io): int
    {
        try {
            $packages = AppDependency::sortForInstall($packages, AppEngine::___());
        } catch (\Throwable) {
            sort($packages);
        }

        $io->title('Pinoox App Tests (' . count($packages) . ')');
        $io->definitionList(['Packages' => implode(', ', $packages)]);

        $rows = [];
        $failures = 0;

        foreach ($packages as $pkg) {
            $testPath = $this->resolveTestPath($pkg, $input, '');
            if (!is_dir($testPath)) {
                $rows[] = [$pkg, 'SKIPPED (no tests/)'];
                continue;
            }

            $io->section('Testing: ' . $pkg);
            $this->primeAppTestPackage($pkg);
            $command = $this->buildPestCommand([$testPath], $input, '', $pkg);
            passthru($command, $exitCode);

            $ok = $exitCode === 0;
            $rows[] = [$pkg, $ok ? 'PASS' : 'FAIL'];
            if (!$ok) {
                $failures++;
            }
        }

        $io->section('App Test Summary');
        $io->table(['Package', 'Result'], $rows);

        return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function printAppTestHints(SymfonyStyle $io, string $package, string $testPath): void
    {
        if ($package === 'platform' || $package === 'all') {
            return;
        }

        $readme = $testPath . '/README.md';
        $io->section('App test hints');
        $io->listing([
            'Use helpers: appUnderTest(), inMyApp(), myAppGet() — see pincore/tests/README.md or app tests/README.md',
            "Re-run: php pinoox test {$package}",
            "Add tests: php pinoox test:create MyFeatureTest {$package} --feature",
            is_file($readme) ? "Docs: {$readme}" : "Add apps/{$package}/tests/README.md (scaffold via app:create)",
        ]);
    }
}
