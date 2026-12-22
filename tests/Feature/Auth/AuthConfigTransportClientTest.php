<?php

use Pinoox\Component\Http\Request;
use Pinoox\Component\Test\AppTestKit;
use Pinoox\Component\User\AuthConfig;
use Pinoox\Flow\ApiAuthFlow;
use Pinoox\Flow\BootstrapFlow;
use Pinoox\Portal\App\App;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Portal\Auth;
use Pinoox\Portal\View;

beforeEach(function () {
    AppTestKit::boot();
    Auth::reset();
    AuthConfig::reset();
    AppTestKit::deleteFakeApp('com_test_auth_provider');
    AppTestKit::deleteFakeApp('com_test_auth_consumer');
    AppTestKit::deleteFakeApp('com_test_auth_disabled');
    AppTestKit::deleteFakeApp('com_test_bootstrap_flow');
});

afterEach(function () {
    Auth::reset();
    AuthConfig::reset();
    AppTestKit::deleteFakeApp('com_test_auth_provider');
    AppTestKit::deleteFakeApp('com_test_auth_consumer');
    AppTestKit::deleteFakeApp('com_test_auth_disabled');
    AppTestKit::deleteFakeApp('com_test_bootstrap_flow');
});

it('inherits auth.client defaults from transport auth provider and sets remote strategy', function () {
    AppTestKit::fakeApp('com_test_auth_provider', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_auth_provider',
    'enable' => true,
    'name' => 'Auth Provider',
    'auth' => [
        'mode' => 'jwt',
        'key' => 'shared_ecosystem',
        'client' => [
            'loginUrl' => '/account/login',
            'baseUrl' => '/account/api/v1/auth',
            'endpoints' => [
                'login' => 'login',
                'logout' => 'logout',
                'me' => 'get',
            ],
        ],
    ],
];
PHP,
    ]);

    AppTestKit::fakeApp('com_test_auth_consumer', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_auth_consumer',
    'enable' => true,
    'name' => 'Auth Consumer',
    'transport' => [
        'user' => 'com_test_auth_provider',
    ],
    'auth' => [
        'client' => [
            'loginUrl' => '/custom/login',
        ],
    ],
];
PHP,
    ]);

    AppTestKit::fakeApp('com_test_auth_disabled', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_auth_disabled',
    'enable' => true,
    'name' => 'Auth Disabled',
    'transport' => [
        'user' => 'com_test_auth_provider',
    ],
    'auth' => [
        'client' => false,
    ],
];
PHP,
    ]);

    AppEngine::__rebuild();

    $consumerClient = AppTestKit::inApp('com_test_auth_consumer', function () {
        AuthConfig::reset();

        return AuthConfig::forClient();
    });

    expect($consumerClient)->toBeArray()
        ->and($consumerClient['mode'])->toBe('jwt')
        ->and($consumerClient['key'])->toBe('shared_ecosystem')
        ->and($consumerClient['source'])->toBe('com_test_auth_provider')
        ->and($consumerClient['strategy'])->toBe('remote')
        ->and($consumerClient['baseUrl'])->toBe('/account/api/v1/auth')
        ->and($consumerClient['loginUrl'])->toBe('/custom/login')
        ->and($consumerClient['endpoints'])->toBe([
            'login' => 'login',
            'logout' => 'logout',
            'me' => 'get',
        ]);

    $disabledClient = AppTestKit::inApp('com_test_auth_disabled', function () {
        AuthConfig::reset();

        return AuthConfig::forClient();
    });

    expect($disabledClient)->toBeNull();
});

it('returns standard 401 ApiResponse from ApiAuthFlow for guests', function () {
    AppTestKit::fakeApp('com_test_auth_provider', [
        'app.php' => "<?php\nreturn ['package' => 'com_test_auth_provider', 'enable' => true, 'lang' => 'en'];\n",
    ]);
    AppEngine::__rebuild();

    $response = AppTestKit::inApp('com_test_auth_provider', function () {
        Auth::reset();
        $flow = new ApiAuthFlow();
        $request = Request::create('/api/v1/private', 'GET');

        return $flow->response($request, fn () => response('ok'));
    });

    $payload = json_decode((string) $response->getContent(), true);

    expect($response->getStatusCode())->toBe(401)
        ->and($payload['success'])->toBeFalse()
        ->and($payload['error']['code'])->toBe('ACCESS_DENIED');
});

it('populates view bootstrap payload via BootstrapFlow', function () {
    AppTestKit::fakeApp('com_test_bootstrap_flow', [
        'app.php' => <<<'PHP'
<?php
return [
    'package' => 'com_test_bootstrap_flow',
    'enable' => true,
    'lang' => 'fa',
    'theme' => 'default',
    'flow' => [
        \Pinoox\Flow\BootstrapFlow::class,
    ],
    'router' => [
        'routes' => ['routes/web.php'],
    ],
];
PHP,
        'theme/default/theme.php' => "<?php\nreturn ['name' => 'default', 'package' => 'com_test_bootstrap_flow'];\n",
        'routes/web.php' => <<<'PHP'
<?php
use Pinoox\Portal\View;
use function Pinoox\Router\get;

get('/', fn () => response()->json(View::get('bootstrap')));
PHP,
    ]);
    AppEngine::__rebuild();

    $response = AppTestKit::get('com_test_bootstrap_flow', '/');
    $bootstrap = $response->json();

    expect($response->status())->toBe(200)
        ->and($bootstrap)->toBeArray()
        ->and($bootstrap['locale'])->toBe('fa')
        ->and($bootstrap['url'])->toBeArray();
});
