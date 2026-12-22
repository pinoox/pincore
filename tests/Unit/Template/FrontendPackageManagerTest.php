<?php

use Pinoox\Component\Template\Frontend\FrontendPackageManager;

beforeEach(function () {
    putenv(FrontendPackageManager::ENV);
    unset($_ENV[FrontendPackageManager::ENV], $_SERVER[FrontendPackageManager::ENV]);
});

afterEach(function () {
    putenv(FrontendPackageManager::ENV);
    unset($_ENV[FrontendPackageManager::ENV], $_SERVER[FrontendPackageManager::ENV]);
});

test('FrontendPackageManager defaults to npm', function () {
    expect(FrontendPackageManager::name())->toBe('npm')
        ->and(FrontendPackageManager::binary())->toBe(PHP_OS_FAMILY === 'Windows' ? 'npm.cmd' : 'npm');
});

test('FrontendPackageManager reads PINOOX_JS_PACKAGE_MANAGER from env', function () {
    putenv(FrontendPackageManager::ENV . '=bun');

    expect(FrontendPackageManager::name())->toBe('bun')
        ->and(FrontendPackageManager::binary())->toBe(PHP_OS_FAMILY === 'Windows' ? 'bun.exe' : 'bun')
        ->and(FrontendPackageManager::runScriptCommand('dev'))->toBe(['run', 'dev'])
        ->and(FrontendPackageManager::runScriptCommand('dev', ['--port=5175']))->toBe(['run', 'dev', '--', '--port=5175']);
});

test('FrontendPackageManager detects bun from lockfiles', function () {
    $dir = sys_get_temp_dir() . '/pinoox-pm-' . uniqid('', true);
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/bun.lock', '{}');

    try {
        expect(FrontendPackageManager::name($dir))->toBe('bun')
            ->and(FrontendPackageManager::installCommand($dir))->toBe(['install', '--frozen-lockfile']);
    } finally {
        @unlink($dir . '/bun.lock');
        @rmdir($dir);
    }
});

test('FrontendPackageManager bun install without lockfile', function () {
    putenv(FrontendPackageManager::ENV . '=bun');
    $dir = sys_get_temp_dir() . '/pinoox-pm-' . uniqid('', true);
    mkdir($dir, 0777, true);

    try {
        expect(FrontendPackageManager::installCommand($dir))->toBe(['install']);
    } finally {
        @rmdir($dir);
    }
});

test('FrontendPackageManager detects pnpm workspace from ancestor pnpm-workspace.yaml', function () {
    $root = sys_get_temp_dir() . '/pinoox-ws-' . uniqid('', true);
    $theme = $root . '/com_demo/theme/default';
    mkdir($theme, 0777, true);
    file_put_contents($root . '/pnpm-workspace.yaml', "packages:\n  - '*/theme/*'\n");
    file_put_contents($root . '/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
    file_put_contents($theme . '/package.json', '{"name":"demo-theme"}');

    try {
        expect(FrontendPackageManager::workspaceRoot($theme))->toBe(str_replace('\\', '/', $root))
            ->and(FrontendPackageManager::name($theme))->toBe('pnpm')
            ->and(FrontendPackageManager::installCommand($theme))->toBe(['install', '--frozen-lockfile']);
    } finally {
        @unlink($theme . '/package.json');
        @rmdir($theme);
        @rmdir($root . '/com_demo/theme');
        @rmdir($root . '/com_demo');
        @unlink($root . '/pnpm-lock.yaml');
        @unlink($root . '/pnpm-workspace.yaml');
        @rmdir($root);
    }
});

test('FrontendPackageManager detects yarn workspace from ancestor package.json workspaces', function () {
    $root = sys_get_temp_dir() . '/pinoox-yarn-ws-' . uniqid('', true);
    $theme = $root . '/apps/com_demo/theme/default';
    mkdir($theme, 0777, true);
    file_put_contents($root . '/package.json', json_encode(['private' => true, 'workspaces' => ['apps/*/theme/*']]));
    file_put_contents($root . '/yarn.lock', "# yarn lockfile v1\n");
    file_put_contents($theme . '/package.json', '{"name":"demo-theme"}');

    try {
        expect(FrontendPackageManager::workspaceRoot($theme))->toBe(str_replace('\\', '/', $root))
            ->and(FrontendPackageManager::name($theme))->toBe('yarn')
            ->and(FrontendPackageManager::installCommand($theme))->toBe(['install', '--frozen-lockfile']);
    } finally {
        @unlink($theme . '/package.json');
        @rmdir($theme);
        @rmdir($root . '/apps/com_demo/theme');
        @rmdir($root . '/apps/com_demo');
        @rmdir($root . '/apps');
        @unlink($root . '/yarn.lock');
        @unlink($root . '/package.json');
        @rmdir($root);
    }
});
