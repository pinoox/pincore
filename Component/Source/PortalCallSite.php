<?php

namespace Pinoox\Component\Source;

use Pinoox\Component\Router\RouteSourceRegistry;

/**
 * Remembers the userland call site of the most recent Portal static dispatch.
 */
class PortalCallSite
{
    private static ?array $last = null;

    /** @var array{portal: string, method: string, args: array, trace: array}|null */
    private static ?array $pending = null;

    private static ?bool $enabledOverride = null;

    public static function isEnabled(): bool
    {
        if (self::$enabledOverride !== null) {
            return self::$enabledOverride;
        }

        $debug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? null;
        if ($debug !== null) {
            $normalized = strtolower((string) $debug);
            if ($normalized === 'false' || $normalized === '0' || $normalized === '') {
                return false;
            }
            if ($normalized === 'true' || $normalized === '1') {
                return true;
            }
        }

        $env = strtolower((string) ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? $_ENV['MODE'] ?? $_SERVER['MODE'] ?? ''));
        if ($env === 'production' || $env === 'prod' || $env === 'staging') {
            return false;
        }

        return true;
    }

    public static function setEnabled(?bool $enabled): void
    {
        self::$enabledOverride = $enabled;
    }

    public static function capture(string $portalClass, string $method, array $args, array $trace): void
    {
        self::$last = null;
        self::$pending = [
            'portal' => $portalClass,
            'method' => $method,
            'args' => $args,
            'trace' => $trace,
        ];
    }

    public static function last(): ?array
    {
        if (self::$last !== null) {
            return self::$last;
        }

        if (self::$pending === null) {
            return null;
        }

        $pending = self::$pending;
        self::$pending = null;

        $frame = self::callerFrame($pending['trace']);
        if ($frame === null) {
            return null;
        }

        $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
        $line = (int) ($frame['line'] ?? 0);
        $shortName = self::shortClassName($pending['portal']);
        $formattedArgs = self::formatArgs($pending['args']);

        return self::$last = [
            'portal' => $pending['portal'],
            'portal_short' => $shortName,
            'method' => $pending['method'],
            'args' => $formattedArgs,
            'call' => $shortName . '::' . $pending['method'] . '(' . $formattedArgs . ')',
            'target' => self::resolveTargetClass($pending['portal']),
            'file' => $file,
            'line' => $line,
            'relative_file' => RouteSourceRegistry::relativePath($file),
            'snippet' => RouteSourceRegistry::readSnippet($file, $line),
        ];
    }

    public static function reset(): void
    {
        self::$last = null;
        self::$pending = null;
    }

    private static function callerFrame(array $trace): ?array
    {
        foreach ($trace as $frame) {
            $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));

            if ($file === '' || str_contains($file, '/vendor/')) {
                continue;
            }

            if (str_contains($file, '/Component/Source/Portal.php')) {
                continue;
            }

            if (preg_match('#/Portal/[^/]+\.php$#', $file)) {
                continue;
            }

            if (str_contains($file, '/Component/Kernel/')) {
                continue;
            }

            return $frame;
        }

        return null;
    }

    private static function shortClassName(string $class): string
    {
        $parts = explode('\\', $class);

        return (string) end($parts);
    }

    private static function resolveTargetClass(string $portalClass): ?string
    {
        if (!is_subclass_of($portalClass, Portal::class)) {
            return null;
        }

        try {
            if (method_exists($portalClass, '__class')) {
                $target = $portalClass::__class();

                return is_string($target) && $target !== '' ? $target : null;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private static function formatArgs(array $args, int $limit = 4): string
    {
        if ($args === []) {
            return '';
        }

        $parts = [];
        foreach (array_slice($args, 0, $limit) as $arg) {
            $parts[] = self::formatArg($arg);
        }

        if (count($args) > $limit) {
            $parts[] = '…';
        }

        return implode(', ', $parts);
    }

    private static function formatArg(mixed $arg): string
    {
        if (is_string($arg)) {
            $value = strlen($arg) > 48 ? substr($arg, 0, 48) . '…' : $arg;

            return "'" . str_replace("'", "\\'", $value) . "'";
        }

        if (is_int($arg) || is_float($arg)) {
            return (string) $arg;
        }

        if (is_bool($arg)) {
            return $arg ? 'true' : 'false';
        }

        if ($arg === null) {
            return 'null';
        }

        if (is_array($arg)) {
            return 'array(' . count($arg) . ')';
        }

        if (is_object($arg)) {
            return 'new ' . self::shortClassName($arg::class) . '()';
        }

        return get_debug_type($arg);
    }
}

