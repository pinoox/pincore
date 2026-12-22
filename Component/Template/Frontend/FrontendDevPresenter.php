<?php

namespace Pinoox\Component\Template\Frontend;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shared CLI banner for theme frontend dev (single stack or multi-context).
 */
final class FrontendDevPresenter
{
    /**
     * @param list<array{context?: ?string, theme?: string}> $stackTargets
     * @param list<FrontendDevSession> $sessions
     */
    public static function render(
        SymfonyStyle $io,
        array $stackTargets,
        array $sessions,
        string $serveBinding,
        bool $withServe = true,
    ): void {
        if ($sessions === []) {
            return;
        }

        $primary = $sessions[0];
        $network = $primary->serveHost === '0.0.0.0' || $primary->serveHost === '[::]';
        $platformServe = $serveBinding === FrontendDevSession::SERVE_PLATFORM;
        $multipleStacks = count($sessions) > 1;
        $uniquePackages = array_values(array_unique(array_map(
            static fn (FrontendDevSession $session): string => $session->package,
            $sessions,
        )));
        $multipleApps = count($uniquePackages) > 1;
        $contextNames = $multipleStacks
            ? array_values(array_filter(
                array_map(static fn (array $target): string => (string) ($target['context'] ?? ''), $stackTargets),
                static fn (string $name): bool => trim($name) !== '',
            ))
            : [];
        $appUrls = self::appUrlsByPackage($sessions, $withServe, $serveBinding);
        $modeTag = $platformServe ? 'multi-app gateway' : 'single app';

        $io->writeln('');
        $io->writeln(sprintf(
            '  <bg=cyan;fg=black;options=bold> PINOOX DEV </>  <fg=white;options=bold>Frontend development</> <fg=gray>- %s</>',
            $modeTag,
        ));
        $io->writeln('');

        if ($multipleStacks) {
            $io->writeln(sprintf('  <fg=gray>Vite      </>  <fg=magenta>%d dev servers</>', count($sessions)));
        } else {
            $io->writeln(sprintf('  <fg=gray>Vite port </>  <fg=magenta>%s</> <fg=gray>(internal HMR)</>', $sessions[0]->viteDevPortLabel()));
        }

        if ($contextNames !== []) {
            $io->writeln(sprintf('  <fg=gray>Contexts  </>  <fg=white>%s</>', implode(', ', $contextNames)));
        }

        if ($withServe && $network) {
            $lan = FrontendDevSession::detectLanIp();
            if ($lan !== null) {
                $io->writeln(sprintf('  <fg=gray>LAN       </>  <fg=cyan>http://%s:%d</>', $lan, $primary->servePort));
            }
        }

        if ($multipleStacks) {
            $rows = [];
            foreach ($sessions as $index => $session) {
                $context = trim((string) ($stackTargets[$index]['context'] ?? ''));
                $themeFolder = trim((string) ($stackTargets[$index]['theme'] ?? ''));
                $label = $context !== ''
                    ? $context
                    : ThemeFrontendDevTarget::stackLabel($session->package, null);

                $rows[] = [
                    '<fg=white;options=bold>' . $label . '</>',
                    '<fg=gray>' . ($themeFolder !== '' ? $themeFolder : '-') . '</>',
                    '<fg=magenta>:' . $session->viteDevPortLabel() . '</>',
                ];
            }

            $io->writeln('');
            $io->writeln('  <fg=cyan;options=bold>Vite stacks</>');
            $io->table(['Context', 'Theme', 'Vite port'], $rows);
        }

        if ($withServe) {
            if ($multipleApps) {
                $rows = [];
                foreach ($uniquePackages as $package) {
                    $rows[] = [
                        '<fg=white;options=bold>' . $package . '</>',
                        '<fg=cyan>' . ($appUrls[$package] ?? rtrim($primary->phpOrigin(), '/')) . '</>',
                    ];
                }

                $io->writeln('  <fg=cyan;options=bold>Open in browser</>');
                $io->table(['App', 'URL'], $rows);
            } else {
                $url = $appUrls[$uniquePackages[0]] ?? rtrim($primary->phpOrigin(), '/');
                $hint = $multipleStacks
                    ? 'in your browser (HMR follows the route theme)'
                    : 'in your browser';
                $io->writeln('  <fg=gray>Open</>  ' . $url . '  <fg=gray>' . $hint . '</>');
            }
        }

        $io->writeln('  <fg=gray>Vite ports are internal — do not open them in the browser</>');
        $io->writeln('');
    }

    /**
     * @param list<FrontendDevSession> $sessions
     * @return array<string, string>
     */
    private static function appUrlsByPackage(array $sessions, bool $withServe, string $serveBinding): array
    {
        $urls = [];
        $platformServe = $serveBinding === FrontendDevSession::SERVE_PLATFORM;

        foreach ($sessions as $session) {
            $package = $session->package;

            if (isset($urls[$package])) {
                continue;
            }

            if (!$withServe) {
                continue;
            }

            if ($platformServe || $session->platformServe) {
                $routerUrls = FrontendDevSession::appRouterUrlsForPackage(
                    $package,
                    $session->serveHost,
                    $session->servePort,
                    $session->serveDomain,
                );
                $urls[$package] = $routerUrls[0]
                    ?? FrontendDevSession::resolvePublicAppUrl(
                        $package,
                        $session->serveHost,
                        $session->servePort,
                        $session->serveDomain,
                    );

                continue;
            }

            $displayUrls = $session->displayAppUrls();
            $urls[$package] = $displayUrls[0] ?? rtrim($session->phpOrigin(), '/');
        }

        return $urls;
    }
}
