<?php

/**
 *      ****  *  *     *  ****  ****  *    *
 *      *  *  *  * *   *  *  *  *  *   *  *
 *      ****  *  *  *  *  *  *  *  *    *
 *      *     *  *   * *  *  *  *  *   *  *
 *      *     *  *    **  ****  ****  *    *
 * @author   Pinoox
 * @link https://www.pinoox.com/
 * @license  https://opensource.org/licenses/MIT MIT License
 */

namespace Pinoox\Component\Package\Engine;

use Pinoox\Component\Package\PackageName;
use Pinoox\Component\AppEvent\AppBootstrap;
use Pinoox\Component\Cache\AppCacheConfig;
use Pinoox\Component\Date\AppDateConfig;
use Pinoox\Component\Cache\Store\RouteCacheStore;
use Pinoox\Component\File\FileConfig;
use Pinoox\Component\File\FileDispatcher;
use Pinoox\Component\Router\Action\ActionRegistry;
use Pinoox\Component\Package\AppManager;
use Pinoox\Component\Package\Loader\ArrayLoader;
use Pinoox\Component\Package\Loader\ChainLoader;
use Pinoox\Component\Package\Loader\LoaderInterface;
use Pinoox\Component\Package\Loader\PackageLoader;
use Pinoox\Component\Package\Reference\ReferenceInterface;
use Pinoox\Component\Path\Manager\PathManager;
use Pinoox\Component\Kernel\Loader;
use Pinoox\Component\Router\Router;
use Pinoox\Component\Package\AppEnv\AppEnvBridge;
use Pinoox\Component\Store\Config\Config;
use Pinoox\Component\Store\Config\Strategy\FileConfigStrategy;
use Pinoox\Component\Store\Baker\Pinker;
use Exception;
use Pinoox\Component\Translator\Loader\FileLoader;
use Pinoox\Component\Translator\Translator;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\SplFileInfo;
use Pinoox\Component\Store\Config\ConfigInterface;
use Pinoox\Component\Store\Config\LayeredConfig;
use Pinoox\Component\Server\AppDevRegistry;
use Pinoox\Support\DevApp;

class AppEngine implements EngineInterface
{
    private LoaderInterface $loader;
    public PackageLoader $packageLoader;
    public ArrayLoader $arrayLoader;
    /**
     * @var PathManager[]
     */
    private array $pathManager;

    /**
     * @var AppManager[]
     */
    private array $appManager;
    /**
     * @var ConfigInterface[]
     */
    private array $appConfig;

    /**
     * Stack of dynamic config overlays per package.
     * @var array<string, list<array<string, mixed>>>
     */
    private array $configOverlays = [];

    /**
     * @var Translator[]
     */
    private array $appLang;

    /**
     * @var Router[][]
     */
    private array $router;
    private array $defaultData = [];

    /** @var array<string, AppManager>|null */
    private ?array $allCache = null;

    /** @var array<string, string>|null */
    private ?array $packagePathsCache = null;

    /**
     * AppEngine constructor.
     *
     * @param string $pathApp
     * @param array $defaultData
     * @param string $appFile
     * @param string $folderPinker
     */
    public function __construct(
        private string $pathApp,
        private string $appFile,
        private string $folderPinker,
        ?array $defaultData = null,
        array $packages = [],
    )
    {
        $this->arrayLoader = new ArrayLoader($appFile, $packages);
        $this->packageLoader = new PackageLoader($appFile, $pathApp);
        $this->initDefaultData($defaultData);

        $this->loader = new ChainLoader([
            $this->arrayLoader,
            $this->packageLoader,
        ]);
    }

    private function initDefaultData(?array $data): void
    {
        if (is_null($data)) {
            $data = include __DIR__ . '/../data/source.php';
        }

        $this->defaultData = $data;
    }

    public function getDefaultData() : array
    {
        return $this->defaultData;
    }

    public function __portalRebuild(): void
    {
        $this->appConfig = [];
        $this->appLang = [];
        $this->router = [];
        $this->appManager = [];
        $this->pathManager = [];
        $this->allCache = null;
        $this->packagePathsCache = null;
        AppBootstrap::invalidateBootIndex();
    }

    public function stable(string|ReferenceInterface $packageName): bool
    {
        $enable = false;
        $packageName = $this->resolvePackageKey($packageName);

        if ($this->exists($packageName)) {
            try {
                $enable = (bool)$this->config($packageName)->get('enable');
            } catch (Exception $e) {
            }
        }

        return $enable === true;
    }

    public function getAllRouters(ReferenceInterface|string $packageName): array
    {
        $packageName = $this->resolvePackageKey($packageName);
        return !empty($this->router[$packageName]) ? $this->router[$packageName] : [];
    }

    private function buildPath(string $path)
    {
        $path = array_filter(explode('/', $path));
        $path = implode('/', $path);
        return !empty($path) ? '/' . $path : '/';
    }

    public function router(ReferenceInterface|string $packageName, string $path = '/'): Router
    {
        $packageName = $this->resolvePackageKey($packageName);
        $path = $this->buildPath($path);
        $appConfig = $this->config($packageName);
        $configuredRoutes = $this->webRouteFiles($appConfig->get('router.routes'));
        $onlyTags = $appConfig->get('router.only_tags');
        $filePrefix = FileConfig::dispatcherPath($packageName);

        $cacheKey = $path . '|' . $filePrefix . '|' . md5(serialize($configuredRoutes) . ':' . serialize($onlyTags));
        if (empty($this->router[$packageName][$cacheKey])) {
            $routes = $this->withCoreFileRoutes($configuredRoutes, $packageName, $filePrefix);
            $router = \Pinoox\Portal\Router::build($path, $routes);
            AppBootstrap::applyRoutes($packageName, $router, false);
            if (!empty($onlyTags)) {
                $router->filterByTags((array) $onlyTags);
            }
            self::warmRouteCache($packageName);
            $this->router[$packageName][$cacheKey] = $router;
            $this->router[$packageName][$path] ??= $router;
        }
        return $this->router[$packageName][$cacheKey];
    }

    /**
     * @param mixed $routes
     * @return list<string|array|callable>
     */
    private function webRouteFiles(mixed $routes): array
    {
        if (!is_array($routes)) {
            return [];
        }

        return array_values(array_filter(
            $routes,
            static fn (mixed $route): bool => !is_string($route) || !preg_match('~(?:^|[/\\\\])api(?:\.php|-v\d+\.php)$~i', $route),
        ));
    }

    /**
     * Prepend core dispatcher routes (`/{prefix}/{hash}`) so every app can serve locked storage files.
     * Prefix comes from the app's `filesystem.dispatcher` (default: `file`).
     *
     * @param list<string|array|callable> $routes
     * @return list<string|array|callable>
     */
    private function withCoreFileRoutes(array $routes, string $packageName, ?string $prefix = null): array
    {
        $core = dirname(__DIR__, 3) . '/routes/file.php';
        $coreNorm = str_replace('\\', '/', $core);
        $prefix ??= FileConfig::dispatcherPath($packageName);

        foreach ($routes as $route) {
            if (is_string($route) && str_replace('\\', '/', $route) === $coreNorm) {
                // App already includes the default file routes file.
                if ($prefix === FileConfig::DISPATCHER_DEFAULT) {
                    return $routes;
                }
                break;
            }
        }

        array_unshift($routes, static function () use ($prefix): void {
            FileDispatcher::registerRoutes($prefix);
        });

        return $routes;
    }

    private static function warmRouteCache(string $package): void
    {
        if (!AppCacheConfig::storeEnabled('routes', $package)) {
            return;
        }

        $actions = RouteCacheStore::loadActions($package);
        if ($actions !== null) {
            ActionRegistry::importManifest($package, $actions, mergeRuntimeHandlers: true);
        }
    }

    public function manager(ReferenceInterface|string $packageName): AppManager
    {
        $packageName = $this->resolvePackageKey($packageName);

        if (empty($this->appManager[$packageName]))
            $this->appManager[$packageName] = new AppManager($this, $packageName);

        return $this->appManager[$packageName];
    }

    /**
     * @throws Exception
     */
    public function lang(ReferenceInterface|string $packageName): Translator
    {
        $packageName = $this->resolvePackageKey($packageName);

        if (empty($this->appLang[$packageName])) {

            $path = $this->path($packageName, 'lang');
            $locale = $this->config($packageName)->get('lang');
            $loader = new FileLoader($path, '.lang');
            $this->appLang[$packageName] = new Translator($loader, $locale);
        }

        return $this->appLang[$packageName];
    }

    /**
     * Get config app.
     *
     * @param ReferenceInterface|string $packageName
     * @return ConfigInterface
     * @throws \Exception
     */
    public function config(ReferenceInterface|string $packageName): ConfigInterface
    {
        $packageName = $this->resolvePackageKey($packageName);

        if (empty($this->appConfig[$packageName])) {
            $mainFile = $this->path($packageName, $this->appFile);
            $basePath = rtrim(str_replace('\\', '/', (string)Loader::getBasePath()), '/');
            $pinkerPath = rtrim(str_replace('\\', '/', $this->folderPinker), '/');
            if (!preg_match('/^[A-Za-z]:\//', $pinkerPath) && !str_starts_with($pinkerPath, '/')) {
                $pinkerPath = $basePath . '/' . $pinkerPath;
            }

            $bakedFile = $pinkerPath . '/bake/apps/' . $packageName . '/' . $this->appFile;
            $pinker = new Pinker($mainFile, $bakedFile);
            $pinker
                ->dumping(true)
                ->runtimeDefaults($this->defaultData);
            $fileStrategy = new FileConfigStrategy($pinker);
            $config = new Config($fileStrategy);

            $pickup = $pinker->pickup();
            $resolved = AppDateConfig::normalizeManifest(array_replace_recursive(
                $this->defaultData,
                is_array($pickup) ? $pickup : [],
            ));

            $config->setData($resolved);
            $config->set('package', $packageName);
            AppEnvBridge::apply($config, $packageName, $this->path($packageName));
            $this->appConfig[$packageName] = $config;
        }

        $baseConfig = $this->appConfig[$packageName];

        if (!empty($this->configOverlays[$packageName])) {
            return new LayeredConfig($baseConfig, $this->activeConfigOverlay($packageName));
        }

        return $baseConfig;
    }

    public function pushConfig(string|ReferenceInterface $packageName, array $overrides): void
    {
        $packageName = $this->resolvePackageKey($packageName);
        $this->configOverlays[$packageName][] = $overrides;
    }

    public function popConfig(string|ReferenceInterface $packageName): ?array
    {
        $packageName = $this->resolvePackageKey($packageName);
        if (empty($this->configOverlays[$packageName])) {
            return null;
        }

        $popped = array_pop($this->configOverlays[$packageName]);
        if (empty($this->configOverlays[$packageName])) {
            unset($this->configOverlays[$packageName]);
        }

        return $popped;
    }

    public function hasConfigOverlay(string|ReferenceInterface $packageName): bool
    {
        $packageName = $this->resolvePackageKey($packageName);
        return !empty($this->configOverlays[$packageName]);
    }

    public function activeConfigOverlay(string|ReferenceInterface $packageName): array
    {
        $packageName = $this->resolvePackageKey($packageName);
        if (empty($this->configOverlays[$packageName])) {
            return [];
        }

        return array_replace_recursive(...$this->configOverlays[$packageName]);
    }

    /**
     * Exists app.
     *
     * @param ReferenceInterface|string $packageName
     * @return bool
     */
    public function exists(ReferenceInterface|string $packageName): bool
    {
        $packageName = $this->resolvePackageKey($packageName);

        if ($this->loader->exists($packageName)) {
            return true;
        }

        return $this->autoRegisterDevApp($packageName);
    }

    /**
     * add app
     *
     * @param string $packageName
     * @param string $path
     */
    public function add(string $packageName, string $path): void
    {
        $packageName = $this->resolvePackageKey($packageName);
        $this->arrayLoader->add($packageName, $path);
        $this->allCache = null;
        $this->packagePathsCache = null;
        AppBootstrap::invalidateBootIndex();
        unset(
            $this->pathManager[$packageName],
            $this->appConfig[$packageName],
            $this->appLang[$packageName],
            $this->router[$packageName],
            $this->appManager[$packageName]
        );

        $classLoader = Loader::getClassLoader();
        if ($classLoader !== null) {
            $classLoader->addPsr4('App\\' . $packageName . '\\', rtrim(str_replace('\\', '/', $path), '/') . '/', true);
        }
    }

    public function getPathApps(): string
    {
        return $this->pathApp;
    }

    public function getAppFile(): string
    {
        return $this->appFile;
    }

    public function registeredPackages(): array
    {
        return $this->arrayLoader->getPackages();
    }

    /**
     * @return array<string, string> package => absolute app root path
     */
    public function packagePaths(): array
    {
        if ($this->packagePathsCache !== null) {
            return $this->packagePathsCache;
        }

        $paths = [];

        foreach ($this->arrayLoader->getPackages() as $package => $path) {
            if ($this->arrayLoader->exists($package)) {
                $paths[$package] = $path;
            }
        }

        if (is_dir($this->pathApp)) {
            foreach (scandir($this->pathApp) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || isset($paths[$entry])) {
                    continue;
                }

                $dir = $this->pathApp . DIRECTORY_SEPARATOR . $entry;
                if (is_file($dir . DIRECTORY_SEPARATOR . $this->appFile) && $this->checkName($entry)) {
                    $paths[$entry] = $this->packageLoader->path($entry);
                }
            }
        }

        return $this->packagePathsCache = $paths;
    }

    /**
     * Get path app.
     *
     * @param ReferenceInterface|string $packageName
     * @return string
     * @throws \Exception
     */
    private function pathPackage(ReferenceInterface|string $packageName): string
    {
        return $this->loader->path($packageName);
    }

    /**
     * Get path app.
     *
     * @param ReferenceInterface|string $packageName
     * @param string $path
     * @return string
     * @throws \Exception
     */
    public function path(ReferenceInterface|string $packageName, string $path = ''): string
    {
        $packageName = $this->resolvePackageKey($packageName);

        if (empty($this->pathManager[$packageName])) {
            if (!$this->loader->exists($packageName)) {
                $this->autoRegisterDevApp($packageName);
            }
            $basePath = $this->pathPackage($packageName);
            $this->pathManager[$packageName] = new PathManager($basePath);
        }
        return ($this->pathManager[$packageName])->get($path);
    }

    /**
     * Supports app.
     *
     * @param ReferenceInterface|string $packageName
     * @return bool
     */
    public function supports(ReferenceInterface|string $packageName): bool
    {
        return $this->checkName($packageName) && $this->exists($packageName);
    }

    /**
     * Check valid package name
     *
     * @param string $packageName
     * @return bool
     */
    public function checkName(string $packageName): bool
    {
        return PackageName::isValid($packageName);
    }

    private function resolvePackageKey(ReferenceInterface|string $packageName): string
    {
        if (!is_string($packageName)) {
            return $packageName->getPackageName();
        }

        return PackageName::canonical($packageName);
    }

    public function all(): array
    {
        if ($this->allCache !== null) {
            return $this->allCache;
        }

        $result = [];
        foreach (array_keys($this->packagePaths()) as $package) {
            if ($this->supports($package)) {
                $result[$package] = $this->manager($package);
            }
        }

        return $this->allCache = $result;
    }

    /**
     * Auto-register a running dev app if active on pinx dev and not registered locally.
     */
    public function autoRegisterDevApp(string $packageName): bool
    {
        $packageName = $this->resolvePackageKey($packageName);

        // 1. If it already exists in the loader, keep existing
        if ($this->loader->exists($packageName)) {
            return true;
        }

        // 2. If it is the current app package itself, do nothing
        $current = $this->currentAppPackage();
        if ($current !== null && $packageName === $current) {
            return false;
        }

        // 3. Check AppDevRegistry
        if (!class_exists(AppDevRegistry::class)) {
            return false;
        }

        $entry = AppDevRegistry::get($packageName);
        if ($entry === null) {
            return false;
        }

        $path = $entry['path'] ?? null;
        if (!is_string($path) || trim($path) === '' || !is_dir($path)) {
            return false;
        }

        // 4. Temporarily register in memory for this runtime/request
        $this->add($packageName, $path);

        return $this->loader->exists($packageName);
    }

    private function currentAppPackage(): ?string
    {
        if (class_exists(DevApp::class)) {
            $dev = DevApp::package();
            if ($dev !== null && $dev !== '') {
                return $dev;
            }
        }

        $serveApp = getenv('PINOOX_SERVE_APP') ?: getenv('PINX_PACKAGE') ?: null;
        if (is_string($serveApp) && $serveApp !== '') {
            if (str_contains($serveApp, '@')) {
                $serveApp = explode('@', $serveApp, 2)[0];
            }
            return trim($serveApp);
        }

        return null;
    }
}

