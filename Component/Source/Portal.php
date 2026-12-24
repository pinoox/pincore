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

namespace Pinoox\Component\Source;

use Composer\Autoload\ClassLoader;
use Pinoox\Component\Helpers\Str;
use Pinoox\Component\Kernel\Container;
use Pinoox\Component\Kernel\ContainerBuilder;
use Pinoox\Component\Kernel\Loader;
use Pinoox\Component\Kernel\LoaderManager;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

abstract class Portal
{
    protected static mixed $__lastHistory = null;

    protected static array $__history = [];

    protected static string $__method = '';

    protected static array $__args = [];

    protected static array $__watcher = [];

    protected static array $__subNameClasses = [];

    protected static array $__registered = [];

    protected static array $__booted = [];

    /** @var array<string, object> Fast instance cache keyed by containerKey|serviceId */
    protected static array $__instances = [];

    /** @var array<string, array<string, \Closure>> Cached compiled replace methods per portal class */
    protected static array $__compiledReplacesCache = [];

    /** @var array<string, array{exclude: array<string, true>, include: array<string, true>, callback: array<string, true>, isCallback: bool, isHistory: bool, isAppNs: bool, appPackage: ?string}> */
    protected static array $__metaCache = [];

    protected static ClassLoader $__classLoader;

    protected static string $__vendorDir;

    protected static string $__baseDir;

    /**
     * Check the builder method call
     *
     * @return bool
     */
    public static function __isCallBack(): bool
    {
        return true;
    }

    final protected function __method(): string
    {
        return self::$__method;
    }

    final public static function __rebuild()
    {
        $ids = static::__ids();
        $container = static::__container();
        $containerHash = spl_object_id($container);
        foreach ($ids as $id) {
            static::__rebuildService($id);
            $container->removeDefinition($id);
            unset(self::$__instances[$containerHash . '|' . $id]);
        }

        // Also purge any cached instances for this portal class across scopes
        $prefix = $containerHash . '|' . static::__id();
        foreach (array_keys(self::$__instances) as $cacheKey) {
            if ($cacheKey === $prefix || str_starts_with($cacheKey, $prefix . '.')) {
                unset(self::$__instances[$cacheKey]);
            }
        }

        unset(
            static::$__registered[static::__lifecycleKey()],
            static::$__booted[static::__lifecycleKey()],
            self::$__compiledReplacesCache[static::class],
            self::$__metaCache[static::class],
        );
        static::__registerLifecycle();
    }

    /**
     * Clear fast instance cache (e.g. when a container is destroyed).
     */
    final public static function __clearInstanceCache(?int $containerObjectId = null): void
    {
        if ($containerObjectId === null) {
            self::$__instances = [];

            return;
        }

        $prefix = $containerObjectId . '|';
        foreach (array_keys(self::$__instances) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset(self::$__instances[$key]);
            }
        }
    }

    private static function __rebuildService(string $id): void
    {
        $container = static::__container();

        if (!$container->has($id)) {
            return;
        }

        try {
            $service = $container->get($id);

            if (is_object($service) && method_exists($service, '__portalRebuild')) {
                $service->__portalRebuild();
            }
        } catch (\Throwable) {
        }
    }

    final protected function __args($index = null): array
    {
        return is_null($index) ? self::$__args : @self::$__args[$index];
    }

    /**
     * Check the builder method call
     *
     * @return bool
     */
    public static function __isHistory(): bool
    {
        return false;
    }

    /**
     * register in container
     */
    public static function __register(): void
    {
    }

    /**
     * Boot the portal after its services are registered.
     */
    public static function __boot(): void
    {
    }

    final public static function __registerLifecycle(): void
    {
        static::__ensureRegistered();
        static::__ensureBooted();
    }

    /**
     * Lifecycle cache key. App-scoped portals ({@see __app()}) register once per package id.
     */
    final protected static function __lifecycleKey(): string
    {
        $app = static::__app() ?? static::__package();

        if ($app !== null && $app !== '' && $app !== '~') {
            return $app . ':' . static::__id();
        }

        return static::class;
    }

    final protected static function __ensureRegistered(): void
    {
        $key = static::__lifecycleKey();

        if (!empty(static::$__registered[$key])) {
            return;
        }

        static::$__registered[$key] = true;
        static::__register();
    }

    final protected static function __ensureBooted(): void
    {
        $key = static::__lifecycleKey();

        if (!empty(static::$__booted[$key])) {
            return;
        }

        static::$__booted[$key] = true;
        static::__boot();
    }

    /**
     * Get the registered name of the component.
     * @return string
     */
    abstract public static function __name(): string;

    /**
     * Get method list names for callback object.
     * @return string[]
     */
    public static function __callback(): array
    {
        return [];
    }

    /**
     * Get exclude method names.
     * @return string[]
     */
    public static function __exclude(): array
    {
        return [];
    }

    /**
     * Get include method names.
     * @return string[]
     */
    public static function __include(): array
    {
        return [];
    }

    /**
     * Get replace methods.
     * @return array
     */
    public static function __replace(): array
    {
        return [];
    }

    /**
     * Get compiled replace methods (cached per portal class).
     * @return array
     */
    final public static function __compileReplaces(): array
    {
        $class = static::class;
        if (isset(self::$__compiledReplacesCache[$class])) {
            return self::$__compiledReplacesCache[$class];
        }

        $replaceItems = static::__replace();
        if ($replaceItems === []) {
            return self::$__compiledReplacesCache[$class] = [];
        }

        $result = [];
        $hasStringCallable = false;
        foreach ($replaceItems as $methods => $closure) {

            $methods = Str::multiExplode(['|', ','], $methods);
            foreach ($methods as $method) {
                if (is_string($closure)) {
                    $hasStringCallable = true;
                    if (self::__has())
                        $closure = \Closure::fromCallable([static::__instance(), 'add']);
                    else
                        continue;
                }

                $method = trim($method);
                $result[$method] = $closure;
            }
        }

        if (!$hasStringCallable) {
            self::$__compiledReplacesCache[$class] = $result;
        }

        return $result;
    }

    /**
     * Cached static metadata for a portal class.
     *
     * @return array{exclude: array<string, true>, include: array<string, true>, callback: array<string, true>, isCallback: bool, isHistory: bool, isAppNs: bool, appPackage: ?string}
     */
    private static function __meta(): array
    {
        $class = static::class;
        if (isset(self::$__metaCache[$class])) {
            return self::$__metaCache[$class];
        }

        $isAppNs = str_starts_with($class, 'App\\');
        $appPackage = null;
        if ($isAppNs) {
            $secondSlash = strpos($class, '\\', 4);
            $pkg = $secondSlash !== false ? substr($class, 4, $secondSlash - 4) : '';
            if ($pkg !== '') {
                $appPackage = $pkg;
            }
        }

        return self::$__metaCache[$class] = [
            'exclude' => array_fill_keys(static::__exclude(), true),
            'include' => array_fill_keys(static::__include(), true),
            'callback' => array_fill_keys(static::__callback(), true),
            'isCallback' => static::__isCallBack(),
            'isHistory' => static::__isHistory(),
            'isAppNs' => $isAppNs,
            'appPackage' => $appPackage,
        ];
    }

    /**
     * call method
     *
     * @param string $method
     * @param array $args
     * @return mixed
     */
    /**
     * Check if a method is available on a portal class or its underlying service.
     */
    public static function hasMethod(string|object $portalOrMethod, ?string $method = null): bool
    {
        if ($method === null) {
            return static::__hasMethod((string) $portalOrMethod);
        }

        $portal = is_object($portalOrMethod) ? get_class($portalOrMethod) : (string) $portalOrMethod;
        if (!class_exists($portal)) {
            $parts = explode('\\', $portal);
            if (count($parts) >= 3 && $parts[0] === 'App' && class_exists(\Pinoox\Portal\App\App::class)) {
                try {
                    \Pinoox\Portal\App\App::autoloader($parts[1]);
                } catch (\Throwable) {
                }
            }
        }

        if (!class_exists($portal) || !is_subclass_of($portal, self::class)) {
            return method_exists($portal, $method) || is_callable([$portal, $method]);
        }

        return $portal::__hasMethod($method);
    }

    /**
     * Check if a method is available on this portal (direct, replacement, or underlying service instance).
     */
    final public static function __hasMethod(string $method): bool
    {
        if (method_exists(static::class, $method)) {
            $ref = new \ReflectionMethod(static::class, $method);
            if ($ref->isPublic() && !$ref->isConstructor()) {
                return true;
            }
        }

        $replaces = static::__compileReplaces();
        if (isset($replaces[$method])) {
            return true;
        }

        if (static::checkMethodHasExclude($method)) {
            return false;
        }

        try {
            $class = static::__class();
            if ($class && class_exists($class) && method_exists($class, $method)) {
                $ref = new \ReflectionMethod($class, $method);
                if ($ref->isPublic() && !$ref->isConstructor()) {
                    return true;
                }
            }

            $instance = static::__instance();
            if ($instance !== null && method_exists($instance, $method)) {
                $ref = new \ReflectionMethod($instance, $method);
                if ($ref->isPublic() && !$ref->isConstructor()) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    /**
     * Get all callable public methods on this portal.
     *
     * @return string[]
     */
    final public static function __methods(): array
    {
        $methods = [];

        try {
            $refClass = new \ReflectionClass(static::class);
            foreach ($refClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                if (!str_starts_with($m->getName(), '__')) {
                    $methods[] = $m->getName();
                }
            }
        } catch (\Throwable) {
        }

        foreach (array_keys(static::__compileReplaces()) as $m) {
            $methods[] = $m;
        }

        try {
            $targetClass = static::__class();
            if ($targetClass && class_exists($targetClass)) {
                $refTarget = new \ReflectionClass($targetClass);
                foreach ($refTarget->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                    if (!str_starts_with($m->getName(), '__')) {
                        $methods[] = $m->getName();
                    }
                }
            }
        } catch (\Throwable) {
        }

        $excludes = static::__exclude();
        $methods = array_diff(array_unique($methods), $excludes);

        return array_values($methods);
    }

    /**
     * Get the package name this portal belongs to, if it is an app-scoped portal.
     */
    public static function __package(): ?string
    {
        $meta = self::__meta();
        if ($meta['appPackage'] !== null) {
            return $meta['appPackage'];
        }

        $app = static::__app();

        return $app !== '~' ? $app : null;
    }

    protected static function callMethod(string $method, array $args): mixed
    {
        if (PortalCallSite::isEnabled()) {
            PortalCallSite::capture(static::class, $method, $args, debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 18));
        }

        $meta = self::__meta();

        // Cross-package auto-meeting only applies to App\{pkg}\Portal\* classes
        $targetPackage = $meta['appPackage'] ?? (static::__app() !== '~' ? static::__app() : null);
        if ($targetPackage !== null && class_exists(\Pinoox\Portal\App\App::class)) {
            $currentPackage = \Pinoox\Portal\App\App::package();
            if ($currentPackage !== null && $currentPackage !== $targetPackage) {
                if (!\Pinoox\Portal\App\App::exists($targetPackage)) {
                    try {
                        $ref = new \ReflectionClass(static::class);
                        $file = $ref->getFileName();
                        if ($file) {
                            $dir = dirname($file, 2);
                            if (is_file($dir . '/app.php')) {
                                \Pinoox\Portal\App\App::addPackage($targetPackage, $dir);
                            }
                        }
                    } catch (\Throwable) {
                    }
                }

                if (\Pinoox\Portal\App\App::exists($targetPackage)) {
                    return \Pinoox\Portal\App\App::meeting($targetPackage, function () use ($method, $args) {
                        return static::callMethod($method, $args);
                    });
                }
            }
        }

        $instance = static::__instance();

        if (
            $instance === null
            || isset($meta['exclude'][$method])
            || ($meta['include'] !== [] && !isset($meta['include'][$method]))
        ) {
            throw new \RuntimeException(static::__id() . ' Portal root has not been set.');
        }

        if (static::$__watcher !== []) {
            self::callWatch($method, $args);
        }
        self::$__method = $method;

        $isCallBack = $meta['isCallback'] && isset($meta['callback'][$method]);

        $methods = static::__compileReplaces();
        if (isset($methods[$method])) {
            $result = $methods[$method](...$args);
        } elseif (str_starts_with($method, '___')) {
            $result = self::callSubClasses($method, $args);
        } else {
            $result = $instance->$method(...$args);
        }

        static::$__lastHistory = $result;
        if ($meta['isHistory']) {
            static::$__history[] = [
                'method' => $method,
                'arguments' => $args,
                'result' => $result,
                'isCallback' => $isCallBack,
            ];
        }

        return $isCallBack ? new static() : $result;
    }

    final public static function __watch(string $method, \Closure $func)
    {
        static::$__watcher[static::__id()][$method][] = $func;
    }

    private static function callWatch($method, array $parameters)
    {
        if (isset(static::$__watcher[static::__id()][$method])) {
            foreach (static::$__watcher[static::__id()][$method] as $func) {
                $func(...$parameters);
            }
        }
    }

    private static function callSubClasses(string $method, array $args): mixed
    {
        $methodName = str_replace('___', '', $method);
        $instance = static::__instance();

        if (empty($methodName))
            return $instance;
        if (static::__has($methodName))
            return static::__instance($methodName);

        $name = Str::camelToUnderscore($methodName, '_');
        if (static::__has($name))
            return static::__instance($name);

        $name = Str::camelToUnderscore($methodName, '.');
        if (static::__has($name))
            return static::__instance($name);

        $name = Str::camelToUnderscore($methodName, '-');
        if (static::__has($name))
            return static::__instance($name);

        return $instance->$method(...$args);
    }

    /**
     * set history result
     *
     * @param string $method
     * @param array $args
     * @param mixed $result
     * @param bool $isCallBack
     */
    private static function addHistory(string $method, array $args, mixed $result, bool $isCallBack)
    {
        static::$__lastHistory = $result;
        if (static::__isHistory()) {
            static::$__history[] = [
                'method' => $method,
                'arguments' => $args,
                'result' => $result,
                'isCallback' => $isCallBack,
            ];
        }
    }

    /**
     * Handle dynamic, static calls to the object.
     *
     * @param string $method
     * @param array $args
     * @return mixed
     *
     * @throws \RuntimeException
     */
    public static function __callStatic(string $method, array $args): mixed
    {
        return static::callMethod($method, $args);
    }

    /**
     * Handle dynamic, calls to the object.
     *
     * @param string $method
     * @param array $args
     * @return mixed
     *
     * @throws \RuntimeException
     */
    public function __call(string $method, array $args): mixed
    {
        return static::callMethod($method, $args);
    }

    /**
     * Get the last result of calls to the object.
     *
     * @return mixed
     */
    final public static function __result(): mixed
    {
        return static::$__lastHistory;
    }

    /**
     * Get the result history of calls to the object.
     *
     * @param string|int|null $index
     * @return mixed
     */
    final public static function __history(string|int|null $index = null): mixed
    {
        return empty($index) ? static::$__history : static::$__history[$index];
    }

    /**
     * instance object in container
     *
     * @param string|null $name
     * @return object|null
     */
    final public static function __instance(?string $name = null): ?object
    {
        if (Loader::getClassLoader() === null) {
            Loader::init();
        }

        $meta = self::__meta();
        $pkg = $meta['appPackage'] ?? (static::__app() !== '~' ? static::__app() : null);
        if ($pkg !== null && $pkg !== '' && $pkg !== '~' && class_exists(\Pinoox\Component\Kernel\Container\ServiceContainerBootstrap::class)) {
            \Pinoox\Component\Kernel\Container\ServiceContainerBootstrap::boot($pkg);
        }

        $serviceId = !empty($name) ? static::__name() . '.' . $name : static::__name();
        if ($pkg !== null && $pkg !== '' && $pkg !== '~') {
            $serviceId = $pkg . '.' . $serviceId;
        }

        $container = $meta['isAppNs'] ? Container::app($pkg) : Container::platform();
        $cacheKey = spl_object_id($container) . '|' . $serviceId;

        if (isset(self::$__instances[$cacheKey])) {
            static::__before($serviceId);
            $cached = self::$__instances[$cacheKey];
            static::__after($serviceId, $cached);

            return $cached;
        }

        $result = null;
        static::__before($serviceId);

        if (!$container->has($serviceId)) {
            static::__registerLifecycle();
        } else {
            static::__ensureBooted();
        }

        if ($serviceId !== '' && $container->has($serviceId)) {
            try {
                $result = $container->get($serviceId);
            } catch (\Exception $e) {
                throw new \RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
            }

            if (is_object($result)) {
                self::$__instances[$cacheKey] = $result;
            }
        }

        static::__after($serviceId, $result);

        return $result;
    }

    public static function __before(string $name)
    {
    }

    public static function __after(string $name, $obj)
    {
    }

    /**
     * instance object in container
     *
     * @param string|null $name
     * @return bool
     */
    final public static function __has(?string $name = null): bool
    {
        $name = static::__id($name);
        $container = self::__container();
        return !empty($name) && $container->has($name);
    }

    /**
     * instance object in container
     *
     * @param string|null $name
     * @return Definition|null
     */
    final public static function __definition(?string $name = null): ?Definition
    {
        $name = static::__id($name);
        $container = self::__container();
        if (!empty($name) && $container->hasDefinition($name)) {
            try {
                return $container->getDefinition($name);
            } catch (\Exception $e) {
            }
        }

        return null;
    }

    /**
     * get reference class (ensures target portal is registered in its container)
     * @param string|null $name
     * @return Reference
     */
    final public static function __ref(?string $name = null): Reference
    {
        $serviceId = static::__id($name);
        $container = static::__container();
        if (!$container->has($serviceId)) {
            static::__ensureRegistered();
        }

        return Container::ref($serviceId);
    }

    /**
     * Check method has in callback list
     *
     * @param string $method
     * @return bool
     */
    private static function checkMethodHasCallback(string $method): bool
    {
        $methods = static::__callback();
        return in_array($method, $methods);
    }

    /**
     * Check method has in callback list
     *
     * @param string $method
     * @return bool
     */
    private static function checkMethodHasExclude(string $method): bool
    {
        $methods = static::__exclude();
        return in_array($method, $methods);
    }

    /**
     * Check method has in callback list
     *
     * @param string $method
     * @return bool
     */
    private static function checkMethodHasInclude(string $method): bool
    {
        $methods = static::__include();
        return empty($methods) || in_array($method, $methods);
    }

    /**
     * get container
     *
     * @return ContainerBuilder
     */
    final public static function __container(): ContainerBuilder
    {
        $meta = self::__meta();
        if ($meta['isAppNs']) {
            return Container::app($meta['appPackage'] ?? static::__app());
        }

        return Container::platform();
    }

    /**
     * bind service
     *
     * @param string|object|null $class class object or class name
     * @param string|null $name
     * @return Definition|null
     */
    final public static function __bind(string|object|null $class = null, ?string $name = null): ?Definition
    {
        if (!empty($name) && !empty($class)) {
            static::$__subNameClasses[] = $name;
        }
        $id = static::__id($name);
        $container = static::__container();
        unset(self::$__instances[spl_object_id($container) . '|' . $id]);
        if (is_object($class)) {
            $container->set($id, $class);
        } else {
            return $container->register($id, $class);
        }
        return null;
    }

    /**
     * set parameter
     *
     * @param string $name
     * @param array|bool|string|int|float|null $value
     * @return void
     */
    final public static function __param(string $name, array|bool|string|int|float|null $value): void
    {
        self::__container()->setParameter($name, $value);
    }

    /**
     * get id
     *
     * @param string|null $name
     * @return string
     */
    final public static function __id(?string $name = null): string
    {
        $name = !empty($name) ? static::__name() . '.' . $name : static::__name();
        $app = static::__package() ?? static::__app();
        if ($app !== null && $app !== '~') {
            $name = $app . '.' . $name;
        }

        return $name;
    }

    public static function __app(): ?string
    {
        return '~';
    }

    /**
     * Returns an array of unique identifiers for the current class and its sub classes.
     *
     * @return string[] An array of unique identifiers.
     */
    final public static function __ids(): array
    {
        $ids = [static::__name()];
        foreach (static::$__subNameClasses as $name) {
            if (self::__has($name))
                $ids[] = static::__id($name);
        }

        return $ids;
    }

    final public static function __class(): ?string
    {
        return static::__definition()->getClass();
    }

    final public static function __getSubNameClasses(): array
    {
        $names = [];
        foreach (static::$__subNameClasses as $name) {
            if (self::__has($name))
                $names[] = $name;
        }

        return $names;
    }
}

