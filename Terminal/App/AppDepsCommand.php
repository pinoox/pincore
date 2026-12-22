<?php

/**
 *      ****  *  *     *  ****  ****  *    *
 *      *  *  *  * *   *  *  *  *  *   *  *
 *      ****  *  *  *  *  *  *  *  *    *
 *      *     *  *   * *  *  *  *  *   *  *
 *      *     *  *    **  ****  ****  *    *
 * @author   Pinoox
 * @link https://www.pinoox.com/
 * @license  https://opensource.org/licenses/MIT MIT License
 */

namespace Pinoox\Terminal\App;

use Pinoox\Component\Package\AppDependency;
use Pinoox\Component\Package\AppManifest;
use Pinoox\Component\Terminal;
use Pinoox\Component\Transport\TransportConfig;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Support\SystemApp;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:deps',
    description: 'Inspect app dependencies, transport links, and topological order',
    aliases: ['apps:deps', 'app:graph'],
)]
class AppDepsCommand extends Terminal
{
    protected function configure(): void
    {
        $this
            ->setHelp(
                <<<'HELP'
Shows declared `depends`, reverse dependents, `transport` targets, and resolved topological install order.

Examples:
  php pinoox app:deps
  php pinoox app:deps com_my_shop
  php pinoox app:deps --json
  php pinoox app:deps --include-system
HELP
            )
            ->addArgument('package', InputArgument::OPTIONAL, 'Optional single app package to inspect')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON')
            ->addOption('include-system', null, InputOption::VALUE_NONE, 'Include bundled system apps');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);

        $io = new SymfonyStyle($input, $output);
        $engine = AppEngine::___();
        $filter = trim((string) ($input->getArgument('package') ?? ''));
        $includeSystem = (bool) $input->getOption('include-system');
        $asJson = (bool) $input->getOption('json');

        if ($filter !== '' && !AppEngine::exists($filter)) {
            $io->error(sprintf("Package '%s' was not found.", $filter));

            return Command::FAILURE;
        }

        $packages = $filter !== ''
            ? [$filter]
            : $this->collectPackages($includeSystem);

        $issues = [];
        $order = [];
        $cycleError = null;

        try {
            $order = AppDependency::sortForInstall($packages, $engine);
        } catch (\Throwable $e) {
            $cycleError = $e->getMessage();
            $issues[] = $cycleError;
            $order = $packages;
            sort($order);
        }

        $items = [];

        foreach ($order as $package) {
            $manifest = AppManifest::load($package);
            $rules = AppDependency::fromAppConfig($manifest);
            $inspected = AppDependency::inspect($rules, $engine);
            $dependents = AppDependency::dependents($package, $engine);
            $transport = $this->inspectTransport($manifest);

            foreach ($inspected as $dep) {
                if (!$dep['satisfied'] && !$dep['optional']) {
                    $issues[] = sprintf(
                        '%s requires %s%s (%s)',
                        $package,
                        $dep['package'],
                        $dep['min_code'] !== null ? ' >=' . $dep['min_code'] : '',
                        $dep['installed'] ? 'version_code ' . $dep['version_code'] : 'not installed',
                    );
                }
            }

            foreach ($transport as $entry) {
                if (!$entry['valid']) {
                    $issues[] = sprintf(
                        '%s transport.%s points to missing package "%s"',
                        $package,
                        $entry['key'],
                        $entry['target'],
                    );
                }
            }

            $items[] = [
                'package' => $package,
                'name' => AppManifest::displayName($package),
                'depends' => $inspected,
                'dependents' => $dependents,
                'transport' => $transport,
            ];
        }

        $payload = [
            'healthy' => $issues === [],
            'order' => $order,
            'cycle_error' => $cycleError,
            'issues' => $issues,
            'apps' => $items,
        ];

        if ($asJson) {
            $output->writeln((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $issues === [] ? Command::SUCCESS : Command::FAILURE;
        }

        $io->title('App Dependencies & Transport Graph');

        if ($items === []) {
            $io->note('No apps found.');

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($items as $item) {
            $depLabels = array_map(static function (array $dep): string {
                $label = $dep['package'];
                if ($dep['min_code'] !== null) {
                    $label .= ' (>=' . $dep['min_code'] . ')';
                }
                if ($dep['optional']) {
                    $label .= ' [opt]';
                }
                if (!$dep['satisfied']) {
                    $label .= ' !';
                }

                return $label;
            }, $item['depends']);

            $transportLabels = array_map(static function (array $entry): string {
                return $entry['key'] . ' -> ' . $entry['target'] . ($entry['valid'] ? '' : ' !');
            }, $item['transport']);

            $rows[] = [
                $item['package'],
                $depLabels !== [] ? implode(', ', $depLabels) : '-',
                $item['dependents'] !== [] ? implode(', ', $item['dependents']) : '-',
                $transportLabels !== [] ? implode(', ', $transportLabels) : '-',
            ];
        }

        $io->table(['Package', 'Depends on', 'Required by', 'Transport'], $rows);

        if ($cycleError === null && count($order) > 1) {
            $io->section('Install / Migration Order');
            $io->writeln('  ' . implode(' -> ', $order));
            $io->newLine();
        }

        if ($issues !== []) {
            $io->error($issues);

            return Command::FAILURE;
        }

        $io->success('All declared dependencies and transport links are valid.');

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function collectPackages(bool $includeSystem): array
    {
        $packages = [];

        foreach (AppEngine::all() as $package => $manager) {
            if (!$manager->exists()) {
                continue;
            }

            if (!$includeSystem && in_array($package, [SystemApp::PACKAGE, SystemApp::LEGACY_PACKAGE], true)) {
                continue;
            }

            $packages[] = (string) $package;
        }

        sort($packages);

        return $packages;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array{key: string, target: string, valid: bool}>
     */
    private function inspectTransport(array $manifest): array
    {
        $transport = $manifest['transport'] ?? null;
        if (!is_array($transport)) {
            return [];
        }

        $entries = [];
        $reserved = [TransportConfig::LOCAL, TransportConfig::PLATFORM, TransportConfig::HOST];

        foreach ($transport as $key => $target) {
            if (!is_string($key) || !is_string($target) || trim($target) === '') {
                continue;
            }

            $target = trim($target);
            $valid = in_array($target, $reserved, true) || AppEngine::exists($target);

            $entries[] = [
                'key' => $key,
                'target' => $target,
                'valid' => $valid,
            ];
        }

        return $entries;
    }
}
