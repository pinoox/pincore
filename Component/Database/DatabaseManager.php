<?php

/**
 *      ****  *  *     *  ****  ****  *    *
 *      *  *  *  * *   *  *  *  *  *   *  *
 *      ****  *  *  *  *  *  *  *  *    *
 *      *     *  *   * *  *  *  *  *   *  *
 *      *     *  *    **  ****  ****  *    *
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       pinoox.com
 * @copyright  pinoox
 */

namespace Pinoox\Component\Database;

use Illuminate\Contracts\Database\Query\Expression as ObjectPortal4;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Pinoox\Portal\App\App;
use Pinoox\Portal\App\AppEngine;
use Pinoox\Support\PackageContext;
use Pinoox\Support\Platform;
use Pinoox\Support\SystemApp;

/**
 * @mixin Connection
 */
class DatabaseManager extends Capsule
{

    public const DEFAULT_CONNECTION = 'default';

    public const CORE_CONNECTION = Platform::PACKAGE;

    public const DEFAULT_CORE_TABLE_PREFIX = 'pinx_';

    private array $packageConnections = [];

    /** @var array<string, string|false> */
    private array $declaredModelPackageCache = [];

    /** @var array<string, string> */
    private array $packageTablePrefixCache = [];

    public function __construct($container)
    {
        PinooxConnectionFactory::register();

        parent::__construct($container);
    }

    public function registerCoreConnection(array $config): void
    {
        $this->addConnection($config, self::DEFAULT_CONNECTION);
        $this->addConnection($config, self::CORE_CONNECTION);
    }

    /**
     * Drop cached package connections so the next resolve reclones from core
     * (needed after refreshCoreConnection and in isolated tests).
     */
    public function flushPackageConnections(): void
    {
        foreach ($this->packageConnections as $connections) {
            foreach ($connections as $connectionName) {
                if (!is_string($connectionName) || $connectionName === '') {
                    continue;
                }

                try {
                    $this->getDatabaseManager()->purge($connectionName);
                } catch (\Throwable) {
                }
            }
        }

        $this->packageConnections = [];
        $this->declaredModelPackageCache = [];
        $this->packageTablePrefixCache = [];
    }

    public function currentConnection($connection = null): Connection
    {
        return $this->getConnection($connection ?? $this->currentConnectionName());
    }

    public function core(): Connection
    {
        return $this->getConnection(self::CORE_CONNECTION);
    }

    public function app(?string $package = null, string $name = 'default'): Connection
    {
        return $this->getConnection($this->connectionNameForPackage($package, $name));
    }

    public function package(?string $package = null, string $name = 'default'): Connection
    {
        return $this->app($package, $name);
    }

    public function currentSchema($connection = null)
    {
        return $this->currentConnection($connection)->getSchemaBuilder();
    }

    public function currentTable($table, $as = null, $connection = null)
    {
        if ($connection === null && is_string($table)) {
            // PackageContext (migrate/seed CLI) must win over App::package(), which
            // often stays on the default/installer app and corrupts logical names.
            $table = $this->tableName($table);
        }

        return $this->currentConnection($connection)->table($table, $as);
    }

    public function currentConnectionName(): string
    {
        return $this->connectionNameForPackage();
    }

    public function connectionNameForModel(string $class): string
    {
        if ($this->isSystemModel($class)) {
            return self::CORE_CONNECTION;
        }

        $declared = $this->declaredPackageForModel($class);
        if ($declared !== null) {
            return $this->connectionNameForPackage($declared);
        }

        if (preg_match('/^App\\\\([^\\\\]+)\\\\/', $class, $matches)) {
            return $this->connectionNameForPackage($matches[1]);
        }

        return $this->currentConnectionName();
    }

    public function tableName(string $table, ?string $package = null): string
    {
        $table = trim($table);

        if ($table === '' || $this->isQualifiedTable($table)) {
            return $table;
        }

        [$name, $alias] = $this->splitTableAlias($table);
        $prefix = $this->tablePrefixForPackage($package);

        if ($prefix !== '' && !$this->hasTablePrefix($name, $prefix, $package)) {
            $name = $prefix . $name;
        }

        return $alias ? $name . ' AS ' . $alias : $name;
    }

    public function tableNameForModel(string $table, string $class): string
    {
        return $this->tableName($table, $this->packageNameForModel($class));
    }

    public function physicalTableName(string $table, ?string $package = null): string
    {
        $table = $this->tableName($table, $package);

        if ($table === '' || $this->isQualifiedTable($table)) {
            return $table;
        }

        [$name, $alias] = $this->splitTableAlias($table);
        $connection = $this->connectionNameForPackage($package);
        $prefix = $this->connectionPrefix($connection);

        if ($prefix !== '' && !$this->hasTablePrefix($name, $prefix, $package)) {
            $name = $prefix . $name;
        }

        return $alias ? $name . ' AS ' . $alias : $name;
    }

    public function connectionTablePrefix(?string $package = null): string
    {
        $package = $this->resolvePackageName($package);

        if ($package === null) {
            return $this->connectionPrefix(self::DEFAULT_CONNECTION);
        }

        if ($package === self::CORE_CONNECTION || $package === 'platform') {
            return $this->connectionPrefix(self::CORE_CONNECTION);
        }

        return $this->connectionPrefix($this->connectionNameForPackage($package));
    }

    /**
     * SQL table alias unchanged — only physical table names are prefixed in Pinoox.
     */
    public function sqlAlias(string $alias, ?string $package = null): string
    {
        return trim($alias);
    }

    public function sqlCol(string $alias, string $column, ?string $package = null): string
    {
        $alias = trim($alias);
        $column = trim($column);

        if ($column === '') {
            return $alias;
        }

        return $alias . '.' . $column;
    }

    public function tablePrefixForPackage(?string $package = null): string
    {
        $package = $this->resolvePackageName($package);

        // '~' means: no app logical prefix — bare default connection.
        if ($package === null) {
            return '';
        }

        if ($package === self::CORE_CONNECTION) {
            return $this->connectionPrefix(self::CORE_CONNECTION) !== '' ? '' : self::DEFAULT_CORE_TABLE_PREFIX;
        }

        if (isset($this->packageTablePrefixCache[$package])) {
            return $this->packageTablePrefixCache[$package];
        }

        if (!AppEngine::exists($package)) {
            return $this->packageTablePrefixCache[$package] = $this->shortPackagePrefix($package);
        }

        // Prefer explicit table/database.prefix from the package app.php.
        $config = AppEngine::config($package);
        $database = $config->get('database');
        $explicitPrefix = $this->explicitTablePrefix($database, $config->get('table'));

        if ($explicitPrefix !== null) {
            return $this->packageTablePrefixCache[$package] = $this->packageConnectionPrefix($package) === $explicitPrefix ? '' : $explicitPrefix;
        }

        return $this->packageTablePrefixCache[$package] = empty($this->normalizePackageConnections($database))
            ? $this->shortPackagePrefix($package)
            : '';
    }

    public function packageNameForModel(string $class): ?string
    {
        if ($this->isSystemModel($class)) {
            return self::CORE_CONNECTION;
        }

        $declared = $this->declaredPackageForModel($class);
        if ($declared !== null) {
            return $declared;
        }

        if (preg_match('/^App\\\\([^\\\\]+)\\\\/', $class, $matches)) {
            return $matches[1];
        }

        return App::package();
    }

    private function declaredPackageForModel(string $class): ?string
    {
        if (array_key_exists($class, $this->declaredModelPackageCache)) {
            $cached = $this->declaredModelPackageCache[$class];

            return $cached === false ? null : $cached;
        }

        if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
            $this->declaredModelPackageCache[$class] = false;

            return null;
        }

        try {
            $reflection = new \ReflectionClass($class);
            if (!$reflection->hasProperty('package')) {
                $this->declaredModelPackageCache[$class] = false;

                return null;
            }

            $defaults = $reflection->getDefaultProperties();
            $package = $defaults['package'] ?? null;
            $resolved = is_string($package) && trim($package) !== '' ? trim($package) : null;
            $this->declaredModelPackageCache[$class] = $resolved ?? false;

            return $resolved;
        } catch (\Throwable) {
            $this->declaredModelPackageCache[$class] = false;

            return null;
        }
    }

    public function connectionNameForPackage(?string $package = null, string $name = 'default'): string
    {
        $package = $this->resolvePackageName($package);

        if ($package === null) {
            return self::DEFAULT_CONNECTION;
        }

        if ($package === self::CORE_CONNECTION) {
            return self::CORE_CONNECTION;
        }

        $this->registerPackageConnections($package);

        return $this->packageConnections[$package][$name]
            ?? $this->packageConnections[$package]['default']
            ?? self::DEFAULT_CONNECTION;
    }

    /**
     * Resolve package for table/connection helpers from app.php context.
     *
     * Priority: explicit arg → PackageContext (CLI migrate package / runtime) → App::package().
     * Pass '~' to opt out and use the bare default connection with no app prefix.
     */
    private function resolvePackageName(?string $package): ?string
    {
        if ($package === '~') {
            return null;
        }

        if (is_string($package) && $package !== '') {
            return $package;
        }

        return PackageContext::resolve();
    }

    public function registerPackageConnections(string $package): bool
    {
        if (array_key_exists($package, $this->packageConnections)) {
            return !empty($this->packageConnections[$package]);
        }

        $this->packageConnections[$package] = [];

        if (!AppEngine::exists($package)) {
            return false;
        }

        $config = AppEngine::config($package);
        $database = $config->get('database');
        $table = $config->get('table');
        $explicitPrefix = $this->explicitTablePrefix($database, $table);

        if ($this->isPrefixOnlyConfig($database, $table)) {
            $connections = [];
            $cloned = $this->cloneCoreConnectionWithPrefix((string) $explicitPrefix);

            if ($cloned !== null) {
                $connections = ['default' => $cloned];
            }
        } else {
            $connections = $this->normalizePackageConnections($database, $table);
        }

        if (empty($connections)) {
            return false;
        }

        foreach ($connections as $name => $config) {
            $connectionName = $this->buildPackageConnectionName($package, $name);
            // Cloned platform configs often carry name=platform/default. Illuminate's
            // Arr::add() keeps that value, so Connection::getName() stays wrong and
            // Eloquent Model::create() rebinds inserts onto the core pinx_* connection.
            if (is_array($config)) {
                unset($config['name']);
            }
            $this->addConnection($config, $connectionName);
            $this->packageConnections[$package][$name] = $connectionName;
        }

        $default = is_array($database) ? $this->defaultPackageConnectionName($database) : 'default';
        if ($default !== 'default' && isset($this->packageConnections[$package][$default])) {
            $this->packageConnections[$package]['default'] = $this->packageConnections[$package][$default];
        }

        return true;
    }

    private function normalizePackageConnections(mixed $database, ?array $table = null): array
    {
        if (empty($database) || !is_array($database)) {
            $database = [];
        }

        return AppDatabaseResolver::resolve(
            $database === [] ? null : $database,
            is_array($table) ? $table : null,
        );
    }

    private function defaultPackageConnectionName(array $database): string
    {
        return AppDatabaseResolver::defaultConnectionName($database);
    }

    private function explicitTablePrefix(mixed $database, mixed $table): ?string
    {
        return AppDatabaseResolver::tablePrefix(
            is_array($database) ? $database : null,
            is_array($table) ? $table : null,
        ) ?? AppDatabaseResolver::connectionPrefix(is_array($database) ? $database : null);
    }

    private function connectionPrefix(string $connection): string
    {
        try {
            return (string)$this->getConnection($connection)->getTablePrefix();
        } catch (\Throwable) {
            return '';
        }
    }

    private function packageConnectionPrefix(string $package): string
    {
        if (!array_key_exists($package, $this->packageConnections)) {
            $this->registerPackageConnections($package);
        }

        $connection = $this->packageConnections[$package]['default'] ?? null;

        return is_string($connection) ? $this->connectionPrefix($connection) : '';
    }

    private function cloneCoreConnectionWithPrefix(string $prefix): ?array
    {
        try {
            $config = $this->getConnection(self::CORE_CONNECTION)->getConfig();
            $config['prefix'] = $prefix;
            // Illuminate Arr::add() keeps an existing config name; if we leave
            // "platform" here, Eloquent Model::create() calls setConnection()
            // with that name and inserts on the core connection (pinx_*) instead
            // of the app connection (e.g. app_*).
            unset($config['name']);

            return $config;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $database
     * @param array<string, mixed>|null $table
     */
    private function isPrefixOnlyConfig(?array $database, ?array $table): bool
    {
        if ($this->explicitTablePrefix($database, $table) === null) {
            return false;
        }

        if (!is_array($database) || $database === []) {
            return true;
        }

        $keys = array_keys(array_filter(
            $database,
            static fn ($value) => $value !== null && $value !== '',
        ));

        return array_diff($keys, ['prefix', 'table_prefix', 'use', 'connection']) === [];
    }

    private function buildPackageConnectionName(string $package, string $name): string
    {
        $package = preg_replace('/[^A-Za-z0-9_]+/', '_', $package);
        $name = preg_replace('/[^A-Za-z0-9_]+/', '_', $name);

        return 'app_' . $package . '_' . $name;
    }

    private function shortPackagePrefix(string $package): string
    {
        $parts = array_values(array_filter(explode('_', $package)));
        $name = end($parts) ?: $package;
        $name = preg_replace('/[^A-Za-z0-9_]+/', '_', strtolower($name));

        return trim($name, '_') . '_';
    }

    private function isSystemModel(string $class): bool
    {
        return str_starts_with($class, 'Pinoox\\Model\\')
            || str_starts_with($class, 'Pinoox\\System\\Model\\');
    }

    private function isQualifiedTable(string $table): bool
    {
        return str_contains($table, '.')
            || str_contains($table, '(')
            || (str_contains($table, ' ') && !preg_match('/\s+as\s+/i', $table));
    }

    private function splitTableAlias(string $table): array
    {
        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $table, $matches)) {
            return [trim($matches[1]), trim($matches[2])];
        }

        return [$table, null];
    }

    private function hasTablePrefix(string $table, string $prefix, ?string $package): bool
    {
        return str_starts_with($table, $prefix)
            || str_starts_with($table, self::DEFAULT_CORE_TABLE_PREFIX)
            || (!empty($package) && str_starts_with($table, $package . '_'));
    }

    public function setPrefix(string $prefix): void
    {
        $this->currentConnection()->setTablePrefix($prefix);
    }

    public function orderColumn(array|string $field): string|ObjectPortal4
    {
        if (is_array($field)) {
            return $this->raw("CONCAT(" . implode(', \' \', ', $field) . ")");
        }

        return $field;
    }

    public function orderDirection(string $type): string
    {
        return strtolower($type) === 'asc' ? 'asc' : 'desc';
    }

    public function __call($method, $parameters)
    {
        return $this->currentConnection()->$method(...$parameters);
    }
}

