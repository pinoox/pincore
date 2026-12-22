<?php

namespace Pinoox\Terminal\Migrate;

use Pinoox\Component\Package\AppDependency;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Support\SystemApp;
use Pinoox\Terminal\Concerns\SelectsPackage;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

trait SelectsMigrationPackage
{
    use SelectsPackage;

    protected function resolvePackage(InputInterface $input, OutputInterface $output, SymfonyStyle $io): string
    {
        return $this->resolvePackageRequired($input, $output, $io, [
            'excludeSystem' => true,
            'sectionTitle' => 'Packages with migrations',
        ]);
    }

    /**
     * Resolve one or more migration target packages in dependency order.
     *
     * Supports:
     * - `--all` or positional `all`: `platform` + all non-system apps ordered via {@see AppDependency::sortForInstall()}
     * - `--apps=pkg1,pkg2`: explicit comma-separated packages ordered via {@see AppDependency::sortForInstall()}
     * - single package (interactive or explicit)
     *
     * @return list<string>
     */
    protected function resolveMigrationPackages(
        InputInterface $input,
        OutputInterface $output,
        SymfonyStyle $io,
        bool $reverseOrder = false,
        bool $strictCycles = true,
    ): array {
        $appsOption = $input->hasOption('apps') ? trim((string) ($input->getOption('apps') ?? '')) : '';
        $allOption = $input->hasOption('all') && (bool) $input->getOption('all');
        $rawPackage = $input->hasArgument('package')
            ? strtolower(trim((string) ($input->getArgument('package') ?? '')))
            : '';

        if ($appsOption !== '') {
            $requested = array_values(array_unique(array_filter(
                array_map(fn (string $item): string => $this->normalizePackageInput($item), explode(',', $appsOption)),
                static fn (string $item): bool => $item !== '',
            )));

            if ($requested === []) {
                throw new \InvalidArgumentException('No valid packages were provided to --apps.');
            }

            $includePlatform = in_array('platform', $requested, true);
            $apps = [];

            foreach ($requested as $pkg) {
                if ($pkg === 'platform') {
                    continue;
                }

                if (!AppEngine::exists($pkg)) {
                    throw new \InvalidArgumentException(sprintf("Package '%s' was not found.", $pkg));
                }

                $apps[] = $pkg;
            }

            return $this->orderMigrationPackages($apps, $includePlatform, $reverseOrder, $strictCycles, $io);
        }

        if ($allOption || $rawPackage === 'all') {
            $apps = [];
            foreach (array_keys(AppEngine::all()) as $pkg) {
                if (in_array($pkg, [SystemApp::PACKAGE, SystemApp::LEGACY_PACKAGE], true)) {
                    continue;
                }

                if (AppEngine::exists($pkg)) {
                    $apps[] = $pkg;
                }
            }

            return $this->orderMigrationPackages($apps, includePlatform: true, reverseOrder: $reverseOrder, strictCycles: $strictCycles, io: $io);
        }

        $package = $this->resolvePackageRequired($input, $output, $io, [
            'excludeSystem' => true,
            'allowAll' => true,
            'sectionTitle' => 'Packages with migrations',
        ]);

        if ($package === 'all') {
            $apps = [];
            foreach (array_keys(AppEngine::all()) as $pkg) {
                if (in_array($pkg, [SystemApp::PACKAGE, SystemApp::LEGACY_PACKAGE], true)) {
                    continue;
                }

                if (AppEngine::exists($pkg)) {
                    $apps[] = $pkg;
                }
            }

            return $this->orderMigrationPackages($apps, includePlatform: true, reverseOrder: $reverseOrder, strictCycles: $strictCycles, io: $io);
        }

        return [$package];
    }

    /**
     * @param list<string> $apps
     * @return list<string>
     */
    private function orderMigrationPackages(
        array $apps,
        bool $includePlatform,
        bool $reverseOrder,
        bool $strictCycles,
        SymfonyStyle $io,
    ): array {
        $orderedApps = $apps;

        if ($orderedApps !== []) {
            try {
                $orderedApps = AppDependency::sortForInstall($orderedApps, AppEngine::___());
            } catch (\Throwable $e) {
                if ($strictCycles) {
                    throw $e;
                }

                $io->warning($e->getMessage() . ' Falling back to alphabetical order.');
                sort($orderedApps);
            }
        }

        $ordered = $includePlatform ? array_merge(['platform'], $orderedApps) : $orderedApps;

        return $reverseOrder ? array_reverse($ordered) : $ordered;
    }
}
