<?php

use Pinoox\Component\Flow\Flow;
use Pinoox\Component\Flow\FlowManager;
use Pinoox\Component\Helpers\HelperAnnotations;
use Pinoox\Component\Http\Request;
use Pinoox\Component\Kernel\Container;
use Pinoox\Component\Kernel\Resolver\ModelValueResolver;
use Pinoox\Component\Router\RouteName;
use Pinoox\Component\Router\Router;
use Pinoox\Component\Router\UrlMatcher;
use Pinoox\Component\Server\AppDevRegistry;
use Pinoox\Component\Server\WebServerFix;
use Pinoox\Component\Server\WebServerFixCache;
use Pinoox\Component\Source\PortalCallSite;
use Pinoox\Component\Store\Config\Config;
use Pinoox\Component\Store\Config\Strategy\ConfigStrategyInterface;
use Pinoox\Component\Template\Engine\TwigEngine;
use Pinoox\Component\Template\Parser\TemplateNameParser;
use Pinoox\Flow\ThemeContextFlow;
use Pinoox\Support\IlluminateConfigRepository;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;
use Twig\Loader\ArrayLoader;

afterEach(function () {
    PortalCallSite::setEnabled(null);
    PortalCallSite::reset();
    WebServerFixCache::resetRuntimeCache();
    AppDevRegistry::setFilePath(null);
});

it('defers PortalCallSite formatting and snippet reading until last() is accessed', function () {
    $tmp = sys_get_temp_dir() . '/pinoox_lazy_callsite_' . uniqid('', true) . '.php';
    file_put_contents($tmp, "<?php\n// line 2\n\$x = 42;\n");

    try {
        PortalCallSite::capture(
            \Pinoox\Portal\App\App::class,
            'package',
            ['demo'],
            [['file' => $tmp, 'line' => 3, 'function' => 'test']],
        );

        // Overwrite the file AFTER capture to prove snippet was NOT read eagerly during capture()
        file_put_contents($tmp, "<?php\n// line 2\n\$x = 999;\n");

        $last = PortalCallSite::last();
        expect($last)->toBeArray()
            ->and($last['call'])->toBe("App::package('demo')")
            ->and(implode("\n", array_column($last['snippet'], 'content')))->toContain('$x = 999;');
    } finally {
        @unlink($tmp);
    }
});

it('disables PortalCallSite automatically when APP_DEBUG is false', function () {
    $prevDebug = $_ENV['APP_DEBUG'] ?? null;
    $prevServerDebug = $_SERVER['APP_DEBUG'] ?? null;

    try {
        $_ENV['APP_DEBUG'] = 'false';
        $_SERVER['APP_DEBUG'] = 'false';
        PortalCallSite::setEnabled(null);

        expect(PortalCallSite::isEnabled())->toBeFalse();

        $_ENV['APP_DEBUG'] = 'true';
        $_SERVER['APP_DEBUG'] = 'true';

        expect(PortalCallSite::isEnabled())->toBeTrue();
    } finally {
        if ($prevDebug === null) {
            unset($_ENV['APP_DEBUG']);
        } else {
            $_ENV['APP_DEBUG'] = $prevDebug;
        }
        if ($prevServerDebug === null) {
            unset($_SERVER['APP_DEBUG']);
        } else {
            $_SERVER['APP_DEBUG'] = $prevServerDebug;
        }
        PortalCallSite::setEnabled(null);
    }
});

it('pre-binds unified IlluminateConfigRepository in Container::Illuminate()', function () {
    $container = Container::Illuminate();
    expect($container->bound('config'))->toBeTrue()
        ->and($container->make('config'))->toBeInstanceOf(IlluminateConfigRepository::class);
});

it('deep-merges nested FlowManager alias maps without clobbering host aliases', function () {
    $manager = new FlowManager([], [
        'theme' => [
            'front' => ThemeContextFlow::for('front'),
            'panel' => ThemeContextFlow::for('panel'),
        ],
        'auth' => 'HostAuthFlow',
    ]);

    $manager->addAliases([
        'theme' => [
            'site' => ThemeContextFlow::for('site'),
        ],
    ]);

    expect($manager->getAliasNestedValue('theme.front'))->toBeInstanceOf(ThemeContextFlow::class)
        ->and($manager->getAliasNestedValue('theme.panel'))->toBeInstanceOf(ThemeContextFlow::class)
        ->and($manager->getAliasNestedValue('theme.site'))->toBeInstanceOf(ThemeContextFlow::class)
        ->and($manager->getAliasNestedValue('auth'))->toBe('HostAuthFlow');
});

it('deduplicates FlowManager flows safely when FlowInterface instances are mixed with strings', function () {
    $instance = ThemeContextFlow::for('front');
    $manager = new FlowManager(['cors', $instance]);
    $manager->addFlows(['cors', $instance, 'auth']);

    $flows = $manager->getFlows();
    expect($flows)->toHaveCount(3)
        ->and($flows)->toContain('cors', 'auth', $instance);
});

it('parses Pinker header annotations quickly without full PHP tokenization', function () {
    $tmp = sys_get_temp_dir() . '/pinoox_header_tags_' . uniqid('', true) . '.php';
    file_put_contents($tmp, <<<'PHP'
<?php
/**
 * Pinoox Baker
 * @time 1700000000
 * @schema 2
 * @source /tmp/app.php
 * @source_hash abc123
 * @source_mtime 1699999999
 * @source_size 42
 * @env_sensitive no
 */

return ['name' => 'Fast'];
PHP);

    try {
        $tags = HelperAnnotations::getTagsCurrentBlockInFile($tmp);
        expect($tags)->toMatchArray([
            'time' => '1700000000',
            'schema' => '2',
            'source' => '/tmp/app.php',
            'source_hash' => 'abc123',
            'source_mtime' => '1699999999',
            'source_size' => '42',
            'env_sensitive' => 'no',
        ]);
    } finally {
        HelperAnnotations::clearHeaderTagCache($tmp);
        @unlink($tmp);
    }
});

it('exposes Config::cached() so repeated lookups skip strategy construction', function () {
    $key = 'unit_test_cached_config_' . uniqid('', true);
    $strategy = $this->createMock(ConfigStrategyInterface::class);
    $strategy->method('name')->willReturn($key);

    expect(Config::cached($key))->toBeNull();

    $created = Config::create($strategy);

    expect(Config::cached($key))->toBe($created);

    Config::clearCache($key);
    expect(Config::cached($key))->toBeNull();
});

it('skips disk write in WebServerFixCache::merge() when entries are unchanged', function () {
    $package = 'com_unit_wsf_' . substr(md5(uniqid('', true)), 0, 8);
    $path = WebServerFixCache::path($package);

    try {
        $entries = [['relative' => '/robots.txt', 'name' => 'robots', 'full' => '/robots.txt']];
        WebServerFixCache::merge($package, $entries);
        expect(is_file($path))->toBeTrue();

        touch($path, time() - 120);
        clearstatcache(true, $path);
        $mtimeBefore = filemtime($path);

        // Merging identical entries must NOT rewrite the cache file
        WebServerFixCache::merge($package, $entries);
        clearstatcache(true, $path);
        $mtimeAfter = filemtime($path);

        expect($mtimeAfter)->toBe($mtimeBefore);
    } finally {
        @unlink($path);
        @rmdir(dirname($path));
    }
});

it('short-circuits WebServerFix::isRootFixPath() for extensionless paths', function () {
    expect(WebServerFix::isRootFixPath('/'))->toBeFalse()
        ->and(WebServerFix::isRootFixPath('/dashboard/orders'))->toBeFalse()
        ->and(WebServerFix::isRootFixPath('/api/v1/users'))->toBeFalse();
});

it('checks Model subclass before touching DB in ModelValueResolver::supports()', function () {
    $resolver = new ModelValueResolver();
    $request = Request::create('/items/123', 'GET');

    $intArg = new ArgumentMetadata('id', 'int', false, false, null);
    $strArg = new ArgumentMetadata('slug', 'string', false, false, null);
    $reqArg = new ArgumentMetadata('request', Request::class, false, false, null);

    expect($resolver->supports($request, $intArg))->toBeFalse()
        ->and($resolver->supports($request, $strArg))->toBeFalse()
        ->and($resolver->supports($request, $reqArg))->toBeFalse();
});

it('matches static, dynamic, optional, and 405 routes accurately with pre-filtered UrlMatcher', function () {
    $routes = new SymfonyRouteCollection();
    $routes->add('home', new SymfonyRoute('/', ['_controller' => 'Home::index'], [], [], '', [], ['GET']));
    $routes->add('about', new SymfonyRoute('/about', ['_controller' => 'Page::about'], [], [], '', [], ['GET']));
    $routes->add('post_only', new SymfonyRoute('/submit', ['_controller' => 'Form::submit'], [], [], '', [], ['POST']));
    $routes->add('user_show', new SymfonyRoute('/users/{id}', ['_controller' => 'User::show'], ['id' => '\d+'], [], '', [], ['GET']));
    $routes->add('blog_opt', new SymfonyRoute('/blog/{page}', ['_controller' => 'Blog::index', 'page' => '1'], [], [], '', [], ['GET']));

    $matcher = new UrlMatcher($routes, new RequestContext('', 'GET'));

    expect($matcher->match('/'))->_route->toBe('home')
        ->and($matcher->match('/about'))->_route->toBe('about')
        ->and($matcher->match('/users/42'))->toMatchArray(['_route' => 'user_show', 'id' => '42'])
        ->and($matcher->match('/blog'))->toMatchArray(['_route' => 'blog_opt', 'page' => '1'])
        ->and($matcher->match('/blog/3'))->toMatchArray(['_route' => 'blog_opt', 'page' => '3']);

    expect(fn () => $matcher->match('/submit'))->toThrow(MethodNotAllowedException::class);
});

it('checks Twig template existence via loader without compiling templates', function () {
    $loader = new ArrayLoader(['hello.twig' => 'Hello {{ name }}']);
    $engine = new TwigEngine(new TemplateNameParser(), $loader);

    expect($engine->exists('hello.twig'))->toBeTrue()
        ->and($engine->exists('missing.twig'))->toBeFalse();
});

it('disables AppDevRegistry lookup in production mode when no override file is set', function () {
    $prevEnv = $_ENV['APP_ENV'] ?? null;
    $prevServerEnv = $_SERVER['APP_ENV'] ?? null;
    $prevReg = getenv('PINOOX_DEV_REGISTRY_FILE');

    try {
        putenv('PINOOX_DEV_REGISTRY_FILE');
        AppDevRegistry::setFilePath(null);
        $_ENV['APP_ENV'] = 'production';
        $_SERVER['APP_ENV'] = 'production';

        expect(AppDevRegistry::isEnabledForRuntime())->toBeFalse()
            ->and(AppDevRegistry::registeredPaths())->toBe([]);
    } finally {
        if ($prevEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $prevEnv;
        }
        if ($prevServerEnv === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $prevServerEnv;
        }
        if ($prevReg !== false) {
            putenv('PINOOX_DEV_REGISTRY_FILE=' . $prevReg);
        }
    }
});

it('ensures DB and Eloquent event dispatcher are registered before a Model boots its lifecycle events', function () {
    $model = new class extends \Pinoox\Component\Database\Model {
        public static bool $creatingListenerRegistered = false;

        protected static function booted(): void
        {
            static::creating(function () {
            });
            self::$creatingListenerRegistered = static::getEventDispatcher() !== null;
        }
    };

    expect($model::$creatingListenerRegistered)->toBeTrue()
        ->and(\Pinoox\Portal\Database\DB::isRegistered())->toBeTrue();
});
