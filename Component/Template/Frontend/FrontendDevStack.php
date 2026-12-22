<?php

namespace Pinoox\Component\Template\Frontend;

use Pinoox\Component\Server\DevelopmentServer;
use Pinoox\Component\Server\ServeAppBinding;
use Pinoox\Component\Server\ServerPort;
use Pinoox\Support\ProjectCli;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Runs one shared PHP serve process plus parallel Vite dev servers for multiple app themes.
 */
final class FrontendDevStack
{
    /** @var list<string> */
    private const APP_COLORS = ['cyan', 'green', 'yellow', 'magenta', 'blue'];

    private const MAX_CAPTURED_LINES = 16;

    private string $serveBinding = FrontendDevSession::SERVE_PLATFORM;

    /**
     * @param list<array{package: string, theme: string, config: array<string, mixed>, themePath?: string}> $targets
     * @return list<int>
     */
    public static function allocateVitePorts(array $targets): array
    {
        $used = [];
        $ports = [];

        foreach ($targets as $target) {
            $preferred = self::preferredPort($target);
            $port = $preferred;

            while (in_array($port, $used, true) || ServerPort::isWindowsExcluded($port) || !ServerPort::isAvailable('127.0.0.1', $port)) {
                $port++;

                if ($port > 65535) {
                    throw new \RuntimeException(sprintf(
                        'Could not find a free Vite port (starting at %d).',
                        $preferred,
                    ));
                }
            }

            $used[] = $port;
            $ports[] = $port;
        }

        return $ports;
    }

    /**
     * Parse optional PINOOX_VITE_PORTS env mapping ("pkg1:5172,pkg2:5173").
     *
     * @return array<string, int>
     */
    public static function envPreferredPorts(): array
    {
        $raw = getenv('PINOOX_VITE_PORTS');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $map = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '' || !str_contains($entry, ':')) {
                continue;
            }

            [$pkg, $port] = explode(':', $entry, 2);
            $pkg = trim($pkg);
            $port = trim($port);
            if ($pkg !== '' && ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535) {
                $map[$pkg] = (int) $port;
            }
        }

        return $map;
    }

    /**
     * @param array{package?: string, theme?: string, config?: array<string, mixed>, themePath?: string} $target
     */
    private static function explicitPreferredPort(array $target): ?int
    {
        $package = trim((string) ($target['package'] ?? ''));
        if ($package !== '') {
            $envPorts = self::envPreferredPorts();
            if (isset($envPorts[$package])) {
                return $envPorts[$package];
            }
        }

        $themePath = trim((string) ($target['themePath'] ?? ''));
        if ($themePath !== '') {
            return FrontendConfig::readRawDevPort($themePath);
        }

        $config = is_array($target['config'] ?? null) ? $target['config'] : [];
        $dev = is_array($config['dev'] ?? null) ? $config['dev'] : [];
        if (isset($dev['port']) && is_numeric($dev['port']) && (int) $dev['port'] > 0) {
            return (int) $dev['port'];
        }

        return null;
    }

    /**
     * @param array{package?: string, theme?: string, config?: array<string, mixed>, themePath?: string} $target
     */
    private static function preferredPort(array $target): int
    {
        return self::explicitPreferredPort($target) ?? ServerPort::DEFAULT_VITE_PORT;
    }

    /**
     * @param list<ThemeFrontend> $frontends
     * @param list<FrontendDevSession> $sessions
     * @param list<array{package?: string, theme?: string, context?: ?string}> $stackTargets
     */
    public function run(
        SymfonyStyle $io,
        OutputInterface $output,
        array $frontends,
        array $sessions,
        ?string $serveHost,
        ?int $servePort,
        array $stackTargets = [],
        string $serveBinding = FrontendDevSession::SERVE_PLATFORM,
        ?string $serveDomain = null,
        bool $share = false,
        ?string $sharePassword = null,
        ?string $shareExpire = null,
        string $shareProvider = 'auto',
        ?int $workers = null,
    ): int {
        if ($frontends === [] || $sessions === [] || count($frontends) !== count($sessions)) {
            throw new \InvalidArgumentException('Frontend dev stack requires at least one app.');
        }

        $this->serveBinding = trim($serveBinding) !== '' ? trim($serveBinding) : FrontendDevSession::SERVE_PLATFORM;
        $compactBanner = getenv('PINOOX_DEV_COMPACT_BANNER') === '1';

        if (!$compactBanner) {
            $this->renderBanner($io, $frontends, $sessions, $stackTargets);
        }

        $startedAt = microtime(true);
        $okIcon = $this->okIcon();
        $errIcon = $this->errIcon();

        $io->writeln(sprintf(
            '  <fg=gray>Starting PHP server + %d Vite HMR %s...</>',
            count($frontends),
            count($frontends) === 1 ? 'server' : 'servers',
        ));

        $serveProcess = $this->startServeProcess(
            $output,
            $io,
            $serveHost,
            $servePort,
            $serveDomain,
            $share,
            $sharePassword,
            $shareExpire,
            $shareProvider,
            $workers,
        );

        $primarySession = $sessions[0];
        $gatewayOrigin = $primarySession->phpOrigin();
        $output->writeln(sprintf(
            '  <fg=green>%s</> <fg=cyan;options=bold>%s</> PHP server listening on <fg=white;options=bold>%s</>',
            $okIcon,
            str_pad('[php]', 13),
            $gatewayOrigin,
        ));

        /** @var list<array{label: string, package: string, themePath: string, port: int, color: string, process: Process, buffer: \ArrayObject<int, string>, ready: bool, reported: bool}> $viteProcesses */
        $viteProcesses = [];

        try {
            foreach ($frontends as $index => $frontend) {
                $label = self::stackLabel($frontend->package(), $stackTargets[$index]['context'] ?? null);
                $color = self::APP_COLORS[$index % count(self::APP_COLORS)];
                $session = $sessions[$index] ?? $frontend->devSession();
                $vitePort = $session !== null ? $session->vitePort : ServerPort::DEFAULT_VITE_PORT;
                /** @var \ArrayObject<int, string> $captured */
                $captured = new \ArrayObject();
                $process = $this->startViteProcess($frontend, $label, $color, $output, $session, $captured);

                $viteProcesses[] = [
                    'label' => $label,
                    'package' => $frontend->package(),
                    'themePath' => $frontend->themePath(),
                    'port' => $vitePort,
                    'requestedPort' => self::explicitPreferredPort([
                        'package' => $frontend->package(),
                        'themePath' => $frontend->themePath(),
                        'config' => $frontend->config(),
                    ]),
                    'color' => $color,
                    'process' => $process,
                    'buffer' => $captured,
                    'ready' => false,
                    'reported' => false,
                ];
                usleep(150_000);
            }

            $this->waitForViteStartup($viteProcesses, $serveProcess, $output);

            $readyCount = 0;
            $failedCount = 0;
            foreach ($viteProcesses as $item) {
                if ($item['ready'] || $item['process']->isRunning()) {
                    $readyCount++;
                } else {
                    $failedCount++;
                }
            }

            $elapsed = number_format(max(0.1, microtime(true) - $startedAt), 1);
            $io->writeln('');

            if ($readyCount === 0) {
                $output->writeln(sprintf(
                    '  <fg=red;options=bold>%s All Vite servers stopped before becoming ready.</>',
                    $errIcon,
                ));
                $io->writeln('');

                return 1;
            }

            if ($failedCount === 0) {
                $output->writeln(sprintf(
                    '  <fg=green;options=bold>%s Ready</> <fg=gray>in %ss — open the app URLs above in your browser (Vite ports are internal).</>',
                    $okIcon,
                    $elapsed,
                ));
            } else {
                $output->writeln(sprintf(
                    '  <fg=yellow;options=bold>! Partially ready</> <fg=gray>(%d/%d Vite running in %ss) — fix the failed app(s) above.</>',
                    $readyCount,
                    count($viteProcesses),
                    $elapsed,
                ));
            }

            $output->writeln('  <fg=gray>Press Ctrl+C to stop all servers.</>');
            $io->writeln('');

            return $this->waitUntilStopped($viteProcesses, $serveProcess, $output);
        } finally {
            $this->stopProcesses($viteProcesses, $serveProcess, $io);
        }
    }

    /**
     * @param list<ThemeFrontend> $frontends
     * @param list<FrontendDevSession> $sessions
     * @param list<array{package?: string, theme?: string, context?: ?string}> $stackTargets
     */
    private function renderBanner(SymfonyStyle $io, array $frontends, array $sessions, array $stackTargets = []): void
    {
        FrontendDevPresenter::render($io, $stackTargets, $sessions, $this->serveBinding);
    }

    private function startServeProcess(
        OutputInterface $output,
        SymfonyStyle $io,
        ?string $serveHost,
        ?int $servePort,
        ?string $serveDomain = null,
        bool $share = false,
        ?string $sharePassword = null,
        ?string $shareExpire = null,
        string $shareProvider = 'auto',
        ?int $workers = null,
    ): Process {
        $basePath = ProjectCli::root();

        $command = ProjectCli::processCommand([
            'serve',
            '--no-reload',
        ], $basePath);

        $platformServe = $this->serveBinding === FrontendDevSession::SERVE_PLATFORM;

        if (!$platformServe) {
            $command[] = '--app=' . ServeAppBinding::devServeBinding($this->serveBinding);
        }

        if ($workers !== null && $workers > 0) {
            $command[] = '--workers=' . (int) $workers;
        }

        if (is_string($serveHost) && trim($serveHost) !== '') {
            $command[] = '--host=' . trim($serveHost);
        }

        if ($servePort !== null && $servePort > 0) {
            $command[] = '--port=' . (int) $servePort;
        }

        if (is_string($serveDomain) && trim($serveDomain) !== '') {
            $command[] = '--domain=' . trim($serveDomain);
        }

        if ($share) {
            $command[] = '--share';
            $command[] = '--share-provider=' . ($shareProvider !== '' ? $shareProvider : 'auto');
        }

        if ($sharePassword !== null && $sharePassword !== '') {
            $command[] = '--share-password=' . $sharePassword;
        }

        if ($shareExpire !== null && trim($shareExpire) !== '') {
            $command[] = '--share-expire=' . trim($shareExpire);
        }

        $process = new Process($command, $basePath, DevelopmentServer::feDevServeSubprocessEnv(), null, null);
        $process->setTimeout(null);

        $process->start(function (string $type, string $buffer) use ($output): void {
            $this->forwardServeLines($output, $buffer);
        });

        // Wait up to 4s for the PHP server to start listening or fail early
        $deadline = microtime(true) + 4.0;
        $targetPort = $servePort ?? ServerPort::preferredServePort();
        while (microtime(true) < $deadline) {
            if (!$process->isRunning()) {
                throw new \RuntimeException(trim($process->getErrorOutput() ?: $process->getOutput()) ?: 'Could not start Pinoox server.');
            }

            if ($this->isPortListening('127.0.0.1', $targetPort)) {
                break;
            }

            usleep(120_000);
        }

        if (!$process->isRunning()) {
            throw new \RuntimeException(trim($process->getErrorOutput() ?: $process->getOutput()) ?: 'Could not start Pinoox server.');
        }

        return $process;
    }

    /**
     * @param \ArrayObject<int, string> $captured
     */
    private function startViteProcess(
        ThemeFrontend $frontend,
        string $label,
        string $color,
        OutputInterface $output,
        ?FrontendDevSession $session,
        \ArrayObject $captured,
    ): Process {
        $frontend->prepareDev();

        $themePath = $frontend->themePath();
        $binary = FrontendPackageManager::binary($themePath);

        $env = $frontend->devNpmEnvironment();
        $base = getenv();
        if (!is_array($base)) {
            $base = [];
        }

        foreach ($env as $key => $value) {
            $base[$key] = (string) $value;
        }

        $base['VITE_DEV_STACK'] = 'true';

        if (!isset($base['VITE_DEV_QUIET'])) {
            $base['VITE_DEV_QUIET'] = 'true';
        }

        if (!isset($base['VITE_SERVE_APP']) || trim((string) $base['VITE_SERVE_APP']) === '') {
            $base['VITE_SERVE_APP'] = $this->serveBinding === FrontendDevSession::SERVE_PLATFORM
                ? FrontendDevSession::SERVE_PLATFORM
                : ServeAppBinding::devServeBinding($this->serveBinding);
        }

        $session = $session ?? $frontend->devSession();
        $extraArgs = [];
        if ($session !== null && $session->vitePort > 0) {
            $extraArgs[] = '--port=' . (int) $session->vitePort;
        }
        if ($session !== null && trim((string) $session->viteHost) !== '') {
            $extraArgs[] = '--host=' . trim((string) $session->viteHost);
        }

        $process = new Process(
            array_merge([$binary], FrontendPackageManager::runScriptCommand('dev', $extraArgs)),
            $themePath,
            $base,
            null,
            null,
        );
        $process->setTimeout(null);

        $verboseVite = getenv('PINOOX_VERBOSE_VITE') === '1';

        $process->start(function (string $type, string $buffer) use ($output, $label, $color, $captured, $verboseVite): void {
            $this->captureAndForwardViteLines($output, $label, $color, $buffer, $captured, $verboseVite);
        });

        return $process;
    }

    /**
     * Poll newly spawned Vite servers briefly so we print accurate Ready / Failed statuses.
     *
     * @param list<array{label: string, package: string, themePath: string, port: int, color: string, process: Process, buffer: \ArrayObject<int, string>, ready: bool, reported: bool}> $viteProcesses
     */
    private function waitForViteStartup(array &$viteProcesses, Process $serveProcess, OutputInterface $output): void
    {
        $deadline = microtime(true) + 8.0;
        $okIcon = $this->okIcon();

        while (microtime(true) < $deadline) {
            if (!$serveProcess->isRunning()) {
                break;
            }

            $pending = 0;

            foreach ($viteProcesses as &$item) {
                if ($item['reported']) {
                    continue;
                }

                if (!$item['process']->isRunning()) {
                    $item['reported'] = true;
                    $this->renderViteFailure($output, $item);

                    continue;
                }

                if ($this->isPortListening('127.0.0.1', $item['port'])) {
                    $item['ready'] = true;
                    $item['reported'] = true;
                    $portNote = (isset($item['requestedPort']) && $item['requestedPort'] !== null && $item['requestedPort'] !== $item['port'])
                        ? sprintf(' <fg=gray>(requested :%d reserved/busy)</>', $item['requestedPort'])
                        : '';
                    $output->writeln(sprintf(
                        '  <fg=green>%s</> <fg=%s;options=bold>%s</> Vite HMR ready on <fg=white>:%d</>%s',
                        $okIcon,
                        $item['color'],
                        str_pad('[' . $item['label'] . ']', 13),
                        $item['port'],
                        $portNote,
                    ));

                    continue;
                }

                $pending++;
            }
            unset($item);

            if ($pending === 0) {
                break;
            }

            usleep(150_000);
        }

        // Report any Vite server still warming up after the initial startup window
        foreach ($viteProcesses as &$item) {
            if ($item['reported']) {
                continue;
            }

            if (!$item['process']->isRunning()) {
                $item['reported'] = true;
                $this->renderViteFailure($output, $item);
            } else {
                $item['ready'] = true;
                $item['reported'] = true;
                $output->writeln(sprintf(
                    '  <fg=yellow>~</> <fg=%s;options=bold>%s</> Vite HMR starting on <fg=white>:%d</> <fg=gray>(still warming up)</>',
                    $item['color'],
                    str_pad('[' . $item['label'] . ']', 13),
                    $item['port'],
                ));
            }
        }
        unset($item);
    }

    /**
     * @param list<array{label: string, package: string, themePath: string, port: int, color: string, process: Process, buffer: \ArrayObject<int, string>, ready: bool, reported: bool}> $viteProcesses
     */
    private function waitUntilStopped(array &$viteProcesses, Process $serveProcess, OutputInterface $output): int
    {
        $stop = false;

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function () use (&$stop): void {
                $stop = true;
            });
            pcntl_signal(SIGTERM, static function () use (&$stop): void {
                $stop = true;
            });
        } elseif (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(static function (int $event) use (&$stop): void {
                if ($event === PHP_WINDOWS_EVENT_CTRL_C || $event === PHP_WINDOWS_EVENT_CTRL_BREAK) {
                    $stop = true;
                }
            }, true);
        }

        $anyFailed = false;
        foreach ($viteProcesses as $item) {
            if (!$item['process']->isRunning()) {
                $anyFailed = true;
            }
        }

        while (true) {
            if ($stop) {
                break;
            }

            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            if (!$serveProcess->isRunning()) {
                break;
            }

            $running = 0;

            foreach ($viteProcesses as &$item) {
                if ($item['process']->isRunning()) {
                    $running++;

                    continue;
                }

                if ($item['reported'] && !$item['ready']) {
                    continue;
                }

                $item['ready'] = false;
                $item['reported'] = true;
                $anyFailed = true;
                $this->renderViteFailure($output, $item);
            }
            unset($item);

            if ($running === 0) {
                break;
            }

            usleep(200_000);
        }

        return !$anyFailed || $this->hasRunningVite($viteProcesses) ? 0 : 1;
    }

    /**
     * @param array{label: string, package: string, themePath: string, port: int, color: string, process: Process, buffer: \ArrayObject<int, string>} $item
     */
    private function renderViteFailure(OutputInterface $output, array $item): void
    {
        if (!$item['process']->isRunning()) {
            try {
                $item['process']->wait();
            } catch (\Throwable) {
            }
        }

        $exitCode = $item['process']->getExitCode();
        $errIcon = $this->errIcon();
        $pipe = $this->isAsciiUi() ? '|' : '│';

        $output->writeln(sprintf(
            '  <fg=red>%s</> <fg=red;options=bold>%s</> Vite stopped <fg=gray>(exit %s)</>',
            $errIcon,
            str_pad('[' . $item['label'] . ']', 13),
            $exitCode === null ? '?' : (string) $exitCode,
        ));

        $rawLines = $item['buffer']->getArrayCopy();
        if ($rawLines === []) {
            $combined = trim($item['process']->getErrorOutput() . "\n" . $item['process']->getOutput());
            if ($combined !== '') {
                $rawLines = preg_split("/\r\n|\n|\r/", $combined) ?: [];
            }
        }

        $lines = $this->relevantFailureLines($rawLines);
        foreach (array_slice($lines, -4) as $line) {
            $output->writeln(sprintf('    <fg=gray>%s</> <fg=red>%s</>', $pipe, $line));
        }

        $hint = $this->diagnoseViteFailure(implode("\n", $lines), $item['themePath'], $item['label'], $item['package']);
        $output->writeln(sprintf('    <fg=gray>%s</> <fg=yellow>Hint:</> %s', $pipe, $hint));
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function relevantFailureLines(array $lines): array
    {
        $filtered = [];
        foreach ($lines as $line) {
            $clean = trim(preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $line) ?? $line);
            if ($clean === '') {
                continue;
            }
            if (preg_match('/^>\s+[\w@\/.-]+@[\d.]+|^>\s+vite\b|^npm warn Unknown cli config/i', $clean) === 1) {
                continue;
            }
            $filtered[] = $clean;
        }

        return $filtered;
    }

    private function diagnoseViteFailure(string $errorText, string $themePath, string $label, string $package): string
    {
        if (
            !is_dir($themePath . '/node_modules')
            || preg_match('/is not recognized|vite: not found|command not found|Cannot find package|Cannot find module/i', $errorText) === 1
        ) {
            return sprintf(
                'Frontend dependencies (node_modules) look missing — re-run with <info>--install</info> or run <info>pinx fe:install</info> for %s.',
                $package,
            );
        }

        if (preg_match('/EADDRINUSE|already in use/i', $errorText) === 1) {
            return 'Vite port is already in use — close the conflicting process or change vite_port in pinx.workspace.json.';
        }

        return sprintf(
            'Inspect details with <info>--verbose-vite</info> or run <info>fe info %s</info>.',
            $label,
        );
    }

    /**
     * @param list<array{process: Process}> $viteProcesses
     */
    private function hasRunningVite(array $viteProcesses): bool
    {
        foreach ($viteProcesses as $item) {
            if ($item['process']->isRunning()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{process: Process}> $viteProcesses
     */
    private function stopProcesses(array $viteProcesses, Process $serveProcess, SymfonyStyle $io): void
    {
        $io->writeln('');
        $io->writeln('  <fg=yellow>Stopping development servers...</>');

        foreach ($viteProcesses as $item) {
            if ($item['process']->isRunning()) {
                $item['process']->stop(5, defined('SIGINT') ? SIGINT : null);
            }
        }

        if ($serveProcess->isRunning()) {
            $serveProcess->stop(5, defined('SIGINT') ? SIGINT : null);
        }
    }

    private function forwardServeLines(OutputInterface $output, string $buffer): void
    {
        foreach (preg_split("/\r\n|\n|\r/", $buffer) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || !$this->shouldForwardServeLine($line)) {
                continue;
            }

            $output->writeln(sprintf('  <fg=cyan;options=bold>%s</> %s', str_pad('[php]', 13), $line));
        }
    }

    /**
     * @param \ArrayObject<int, string> $captured
     */
    private function captureAndForwardViteLines(
        OutputInterface $output,
        string $label,
        string $color,
        string $buffer,
        \ArrayObject $captured,
        bool $verboseVite,
    ): void {
        foreach (preg_split("/\r\n|\n|\r/", $buffer) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $captured->append($trimmed);
            while ($captured->count() > self::MAX_CAPTURED_LINES) {
                $arr = $captured->getArrayCopy();
                array_shift($arr);
                $captured->exchangeArray($arr);
            }

            if ($verboseVite) {
                $output->writeln(sprintf('  <fg=%s>%s</> %s', $color, str_pad('[' . $label . ']', 13), $trimmed));
                continue;
            }

            if (!$this->shouldForwardViteLine($trimmed)) {
                continue;
            }

            $output->writeln(sprintf('  <fg=red>%s</> %s', str_pad('[' . $label . ']', 13), $trimmed));
        }
    }

    private function shouldForwardServeLine(string $line): bool
    {
        if (preg_match('/^Pinoox development server running:/i', $line)) {
            return false;
        }

        if (preg_match('/^Press Ctrl\+C to stop$/i', $line)) {
            return false;
        }

        if (preg_match('/^(Share:|Starting public tunnel|Starting Cloudflare tunnel|Password protected|Tunnel expires)/i', $line)) {
            return true;
        }

        return preg_match('/\b(error|failed|fatal|warning)\b/i', $line) === 1;
    }

    private function shouldForwardViteLine(string $line): bool
    {
        if (preg_match('/^\s*➜\s+(Open app|Local|Network|LAN)|Serve App|Vite HMR|Press Ctrl\+C to stop|^Port \d+ is in use|^>\s|\[BABEL\] Note:|^npm warn Unknown cli config/i', $line)) {
            return false;
        }

        return preg_match('/\b(error|failed|ERR!|EADDRINUSE|EACCES|ENOENT|MODULE_NOT_FOUND|SyntaxError|ReferenceError|TypeError|RollupError|cannot find|not found|is not recognized|command not found|failed to resolve)\b/i', $line) === 1;
    }

    private function isPortListening(string $host, int $port): bool
    {
        return ServerPort::isAcceptingConnections($host, $port, 60);
    }

    private function isAsciiUi(): bool
    {
        $flag = strtolower(trim((string) (getenv('PINOOX_CLI_ASCII') ?: getenv('PINX_ASCII_UI'))));

        return in_array($flag, ['1', 'true', 'yes', 'on'], true);
    }

    private function okIcon(): string
    {
        return $this->isAsciiUi() ? 'OK' : '✓';
    }

    private function errIcon(): string
    {
        return $this->isAsciiUi() ? 'ERR' : '✗';
    }

    private static function stackLabel(string $package, ?string $context = null): string
    {
        return ThemeFrontendDevTarget::stackLabel($package, $context);
    }
}
