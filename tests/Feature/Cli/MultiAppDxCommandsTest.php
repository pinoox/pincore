<?php

use Pinoox\Component\Doctor\CheckStatus;
use Pinoox\Component\Doctor\DoctorRunner;
use Pinoox\Component\Test\AppTestKit;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Terminal\App\AppDepsCommand;
use Pinoox\Terminal\Migrate\MigrateCommand;
use Pinoox\Terminal\Migrate\MigrateStatusCommand;
use Pinoox\Terminal\Test\TestCommand;
use Pinoox\Terminal\Theme\FeBuildCommand;
use Pinoox\Terminal\Theme\FeInstallCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    AppTestKit::boot();
    foreach (['com_test_dx_base', 'com_test_dx_child', 'com_test_dx_broken'] as $pkg) {
        AppTestKit::deleteFakeApp($pkg);
    }
});

afterEach(function () {
    foreach (['com_test_dx_base', 'com_test_dx_child', 'com_test_dx_broken'] as $pkg) {
        AppTestKit::deleteFakeApp($pkg);
    }
});

it('reports topological dependency order and transport links via app:deps --json', function () {
    AppTestKit::fakeApp('com_test_dx_base', [
        'app.php' => "<?php\nreturn ['package' => 'com_test_dx_base', 'enable' => true, 'name' => 'Base', 'version-code' => 2];\n",
    ]);

    AppTestKit::fakeApp('com_test_dx_child', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_dx_child',
    'enable' => true,
    'name' => 'Child',
    'depends' => ['com_test_dx_base' => '>=2'],
    'transport' => ['user' => 'com_test_dx_base'],
];
PHP,
    ]);
    AppEngine::__rebuild();

    $singleTester = new CommandTester(new AppDepsCommand());
    $singleExit = $singleTester->execute(['package' => 'com_test_dx_child', '--json' => true]);
    $singlePayload = json_decode($singleTester->getDisplay(), true);

    expect($singleExit)->toBe(Command::SUCCESS)
        ->and($singlePayload['healthy'])->toBeTrue()
        ->and($singlePayload['issues'])->toBe([]);

    $tester = new CommandTester(new AppDepsCommand());
    $tester->execute(['--json' => true]);
    $payload = json_decode($tester->getDisplay(), true);

    $testIssues = array_values(array_filter(
        $payload['issues'] ?? [],
        static fn (string $issue): bool => str_contains($issue, 'com_test_dx_'),
    ));

    expect($testIssues)->toBe([]);

    $baseIndex = array_search('com_test_dx_base', $payload['order'], true);
    $childIndex = array_search('com_test_dx_child', $payload['order'], true);
    expect($baseIndex)->toBeLessThan($childIndex);
});

it('flags missing dependency and broken transport in DoctorRunner and app:deps', function () {
    AppTestKit::fakeApp('com_test_dx_broken', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_dx_broken',
    'enable' => true,
    'name' => 'Broken',
    'depends' => ['com_test_nonexistent_app'],
    'transport' => ['user' => 'com_test_missing_auth'],
    'auth' => [
        'client' => [
            'baseUrl' => '/account/api/v1/auth',
            'endpoints' => ['me' => '/get'],
        ],
    ],
];
PHP,
    ]);
    AppEngine::__rebuild();

    $tester = new CommandTester(new AppDepsCommand());
    $exitCode = $tester->execute(['package' => 'com_test_dx_broken', '--json' => true]);
    $payload = json_decode($tester->getDisplay(), true);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($payload['healthy'])->toBeFalse()
        ->and(count($payload['issues']))->toBeGreaterThanOrEqual(2);

    $runner = new DoctorRunner(skipDatabase: true, skipFrontend: true);
    $report = $runner->run(AppTestKit::projectRoot(), 'com_test_dx_broken');

    $byId = [];
    foreach ($report->all() as $item) {
        $byId[$item->id] = $item;
    }

    expect($byId['app_depends']->status)->toBe(CheckStatus::Fail)
        ->and($byId['app_transport']->status)->toBe(CheckStatus::Fail)
        ->and($byId['auth_client_endpoints']->status)->toBe(CheckStatus::Warn);
});

it('exposes multi-app options on migrate, test, and frontend commands', function () {
    $migrateDef = (new MigrateCommand())->getDefinition();
    $migrateStatusDef = (new MigrateStatusCommand())->getDefinition();
    $testDef = (new TestCommand())->getDefinition();
    $feBuildDef = (new FeBuildCommand())->getDefinition();
    $feInstallDef = (new FeInstallCommand())->getDefinition();

    expect($migrateDef->hasOption('all'))->toBeTrue()
        ->and($migrateDef->hasOption('apps'))->toBeTrue()
        ->and($migrateDef->hasOption('continue-on-error'))->toBeTrue()
        ->and($migrateStatusDef->hasOption('all'))->toBeTrue()
        ->and($migrateStatusDef->hasOption('apps'))->toBeTrue()
        ->and($testDef->hasOption('apps'))->toBeTrue()
        ->and($testDef->hasOption('apps-only'))->toBeTrue()
        ->and($feBuildDef->hasOption('all'))->toBeTrue()
        ->and($feBuildDef->hasOption('apps'))->toBeTrue()
        ->and($feInstallDef->hasOption('all'))->toBeTrue()
        ->and($feInstallDef->hasOption('apps'))->toBeTrue();
});
