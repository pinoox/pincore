<?php

/**
 * Reusable app test bootstrap for Pinoox apps and multi-app test runs.
 *
 * Usage inside an app's tests/bootstrap.php (optional — also used automatically
 * by `php pinoox test` when an app has no custom bootstrap.php):
 *
 *   require dirname(__DIR__, 3) . '/pincore/tests/app-bootstrap.php';
 *
 * Or pass $appDir explicitly before requiring, or rely on PINOOX_TEST_PACKAGE / caller path.
 */

$includeProjectApps = getenv('PINOOX_TEST_INCLUDE_PROJECT_APPS');
if ($includeProjectApps === false || $includeProjectApps === '') {
    putenv('PINOOX_TEST_INCLUDE_PROJECT_APPS=1');
    $_ENV['PINOOX_TEST_INCLUDE_PROJECT_APPS'] = '1';
    $_SERVER['PINOOX_TEST_INCLUDE_PROJECT_APPS'] = '1';
}

// Single-app projects pass $appDir with their own platform/launcher/core-path.php
// so symlinked vendor/pinoox/pincore resolves PINOOX_BASE_PATH to the app root.
if (
    isset($appDir)
    && is_string($appDir)
    && !defined('PINOOX_BASE_PATH')
    && is_file(rtrim(str_replace('\\', '/', $appDir), '/') . '/platform/launcher/core-path.php')
) {
    define('PINOOX_BASE_PATH', rtrim(str_replace('\\', '/', $appDir), '/'));
}

require_once __DIR__ . '/bootstrap.php';

$platformRoot = defined('PINOOX_BASE_PATH')
    ? rtrim(str_replace('\\', '/', (string) PINOOX_BASE_PATH), '/')
    : dirname(__DIR__, 2);

if (
    class_exists(\Pinoox\Tests\Support\TestRuntime::class)
    && \Pinoox\Tests\Support\TestRuntime::includesProjectApps()
) {
    \Pinoox\Tests\Support\TestRuntime::enableProjectAppsRegistry($platformRoot);
}

$resolvedPackage = getenv('PINOOX_TEST_PACKAGE') ?: ($_ENV['PINOOX_TEST_PACKAGE'] ?? $_SERVER['PINOOX_TEST_PACKAGE'] ?? '');

if ((!is_string($resolvedPackage) || $resolvedPackage === '') && isset($appDir) && is_string($appDir) && is_file($appDir . '/app.php')) {
    $resolvedPackage = \Pinoox\Component\Test\AppTestKit::packageFromAppDir($appDir);
}

if (!is_string($resolvedPackage) || $resolvedPackage === '') {
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
    foreach ($trace as $frame) {
        $file = $frame['file'] ?? '';
        if (!is_string($file) || $file === '') {
            continue;
        }

        $detected = \Pinoox\Component\Test\AppTestKit::detectPackageFromPath($file);
        if ($detected !== null && $detected !== '') {
            $resolvedPackage = $detected;
            break;
        }
    }
}

if (is_string($resolvedPackage) && $resolvedPackage !== '') {
    \Pinoox\Component\Test\AppTestKit::setPackage($resolvedPackage);
}
