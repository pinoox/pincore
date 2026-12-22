<?php

namespace Pinoox\Component\Template\Frontend;

/**
 * Resolves the JS package manager for theme frontend CLI (dev, build, deps).
 *
 * Set PINOOX_JS_PACKAGE_MANAGER in project .env, or auto-detect from lockfiles in the theme folder.
 */
final class FrontendPackageManager
{
    public const ENV = 'PINOOX_JS_PACKAGE_MANAGER';

    public const NPM = 'npm';

    public const BUN = 'bun';

    public const PNPM = 'pnpm';

    public const YARN = 'yarn';

    public static function name(?string $projectPath = null): string
    {
        $fromEnv = self::envValue();

        if ($fromEnv !== '') {
            return self::normalizeName($fromEnv);
        }

        if ($projectPath !== null && trim($projectPath) !== '') {
            return self::detectFromPath($projectPath);
        }

        return self::NPM;
    }

    public static function binary(?string $projectPath = null): string
    {
        return match (self::name($projectPath)) {
            self::BUN => PHP_OS_FAMILY === 'Windows' ? 'bun.exe' : 'bun',
            self::PNPM => PHP_OS_FAMILY === 'Windows' ? 'pnpm.cmd' : 'pnpm',
            self::YARN => PHP_OS_FAMILY === 'Windows' ? 'yarn.cmd' : 'yarn',
            default => PHP_OS_FAMILY === 'Windows' ? 'npm.cmd' : 'npm',
        };
    }

    /**
     * @param list<string> $extraArgs
     * @return list<string>
     */
    public static function runScriptCommand(string $script, array $extraArgs = []): array
    {
        if ($extraArgs === []) {
            return ['run', $script];
        }

        return ['run', $script, '--', ...array_values($extraArgs)];
    }

    /**
     * @return list<string>
     */
    public static function installCommand(string $projectPath, bool $preferCi = true): array
    {
        $path = rtrim(str_replace('\\', '/', $projectPath), '/');
        $workspace = self::workspaceRoot($path);

        return match (self::name($projectPath)) {
            self::BUN => self::bunInstallArgs($path, $workspace, $preferCi),
            self::PNPM => self::pnpmInstallArgs($path, $workspace, $preferCi),
            self::YARN => (is_file($path . '/yarn.lock') || ($workspace !== null && is_file($workspace . '/yarn.lock'))) && $preferCi
                ? ['install', '--frozen-lockfile']
                : ['install'],
            default => self::npmInstallArgs($path, $workspace, $preferCi),
        };
    }

    /**
     * Lock/manifest files that invalidate node_modules when newer.
     *
     * @return list<string>
     */
    public static function installStampFiles(?string $projectPath = null): array
    {
        return match (self::name($projectPath)) {
            self::BUN => ['bun.lock', 'bun.lockb', 'package.json'],
            self::PNPM => ['pnpm-lock.yaml', 'package.json'],
            self::YARN => ['yarn.lock', 'package.json'],
            default => ['package-lock.json', 'npm-shrinkwrap.json', 'package.json'],
        };
    }

    public static function detectFromPath(string $projectPath): string
    {
        $path = rtrim(str_replace('\\', '/', $projectPath), '/');

        if (is_file($path . '/bun.lock') || is_file($path . '/bun.lockb')) {
            return self::BUN;
        }

        if (is_file($path . '/pnpm-lock.yaml') || is_file($path . '/pnpm-workspace.yaml')) {
            return self::PNPM;
        }

        if (is_file($path . '/yarn.lock')) {
            return self::YARN;
        }

        if (is_file($path . '/package-lock.json') || is_file($path . '/npm-shrinkwrap.json')) {
            return self::NPM;
        }

        $workspace = self::workspaceRoot($path);
        if ($workspace !== null) {
            if (is_file($workspace . '/pnpm-workspace.yaml') || is_file($workspace . '/pnpm-lock.yaml')) {
                return self::PNPM;
            }

            if (is_file($workspace . '/bun.lock') || is_file($workspace . '/bun.lockb')) {
                return self::BUN;
            }

            if (is_file($workspace . '/yarn.lock')) {
                return self::YARN;
            }
        }

        return self::NPM;
    }

    /**
     * Detect an enclosing JS monorepo workspace root (pnpm-workspace.yaml or package.json#workspaces).
     */
    public static function workspaceRoot(string $projectPath): ?string
    {
        $dir = rtrim(str_replace('\\', '/', $projectPath), '/');
        if ($dir === '') {
            return null;
        }

        $current = $dir;
        for ($depth = 0; $depth < 8; $depth++) {
            if (is_file($current . '/pnpm-workspace.yaml')) {
                return $current;
            }

            if ($depth > 0 && self::packageJsonHasWorkspaces($current . '/package.json')) {
                return $current;
            }

            $parent = dirname($current);
            if ($parent === $current || $parent === '' || $parent === '.') {
                break;
            }

            $current = rtrim(str_replace('\\', '/', $parent), '/');
        }

        return null;
    }

    private static function packageJsonHasWorkspaces(string $packageJsonFile): bool
    {
        if (!is_file($packageJsonFile)) {
            return false;
        }

        $raw = @file_get_contents($packageJsonFile);
        if (!is_string($raw) || $raw === '' || !str_contains($raw, 'workspaces')) {
            return false;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) && !empty($decoded['workspaces']);
    }

    private static function envValue(): string
    {
        $value = getenv(self::ENV);

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (isset($_ENV[self::ENV]) && is_string($_ENV[self::ENV]) && trim($_ENV[self::ENV]) !== '') {
            return trim($_ENV[self::ENV]);
        }

        if (isset($_SERVER[self::ENV]) && is_string($_SERVER[self::ENV]) && trim($_SERVER[self::ENV]) !== '') {
            return trim($_SERVER[self::ENV]);
        }

        return '';
    }

    private static function normalizeName(string $value): string
    {
        $value = strtolower(trim($value));

        return match ($value) {
            self::BUN => self::BUN,
            self::PNPM => self::PNPM,
            self::YARN => self::YARN,
            self::NPM => self::NPM,
            default => self::NPM,
        };
    }

    /**
     * @return list<string>
     */
    private static function npmInstallArgs(string $path, ?string $workspace, bool $preferCi): array
    {
        if ($preferCi && (is_file($path . '/package-lock.json') || ($workspace !== null && is_file($workspace . '/package-lock.json')))) {
            return ['ci'];
        }

        return ['install'];
    }

    /**
     * @return list<string>
     */
    private static function bunInstallArgs(string $path, ?string $workspace, bool $preferCi): array
    {
        $hasLock = is_file($path . '/bun.lock')
            || is_file($path . '/bun.lockb')
            || ($workspace !== null && (is_file($workspace . '/bun.lock') || is_file($workspace . '/bun.lockb')));

        if ($preferCi && $hasLock) {
            return ['install', '--frozen-lockfile'];
        }

        return ['install'];
    }

    /**
     * @return list<string>
     */
    private static function pnpmInstallArgs(string $path, ?string $workspace, bool $preferCi): array
    {
        $hasLock = is_file($path . '/pnpm-lock.yaml')
            || ($workspace !== null && is_file($workspace . '/pnpm-lock.yaml'));

        if ($preferCi && $hasLock) {
            return ['install', '--frozen-lockfile'];
        }

        return ['install'];
    }
}
