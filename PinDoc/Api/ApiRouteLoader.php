<?php

namespace Pinoox\PinDoc\Api;

use Pinoox\Component\Router\RouteManifest;
use Pinoox\Component\Router\Router;

class ApiRouteLoader
{
    /** @var array<string, true> Track loaded router+package+version tuples across instances */
    private static array $loadedOnRouters = [];

    public static function resetLoaded(): void
    {
        self::$loadedOnRouters = [];
    }

    public function __construct(private readonly AppApiRegistry $registry = new AppApiRegistry())
    {
    }

    public function load(Router $router, ?string $app = null, ?string $version = null): array
    {
        $entries = $this->registry->all($app, $version);
        $routerId = spl_object_id($router);

        foreach ($entries as $entry) {
            $package = (string)$entry['app'];
            $key = $routerId . ':' . $package . ':' . $entry['version'];
            if (isset(self::$loadedOnRouters[$key])) {
                continue;
            }

            foreach ($entry['routes'] as $route) {
                $flows = RouteManifest::withPermissionFlow(
                    is_array($route['flow'] ?? null) ? $route['flow'] : [],
                    !empty($route['permission']) ? (string) $route['permission'] : null,
                );

                $router->add(
                    path: $route['full_uri'],
                    action: $route['action'],
                    name: $this->routeName($package, $route),
                    methods: [$route['method']],
                    defaults: [
                        '_api' => true,
                        '_api_app' => $package,
                        '_api_version' => $route['version'],
                        '_api_permission' => $route['permission'],
                        '_api_auth' => $route['auth'],
                        '_api_rate_limit' => $route['rate_limit'],
                        '_api_request' => $route['request'],
                        '_api_resource' => $route['resource'],
                    ],
                    filters: is_array($route['filters'] ?? null) ? $route['filters'] : [],
                    property: isset($route['priority']) ? (int) $route['priority'] : null,
                    data: ['api' => $route] + (!empty($route['permission']) ? ['permission' => $route['permission']] : []),
                    flows: $flows,
                    tags: ['api', 'app-api', $package, $route['version']],
                );
            }

            self::$loadedOnRouters[$key] = true;
        }

        return $entries;
    }

    private function routeName(string $package, array $route): string
    {
        $name = trim((string)($route['name'] ?? ''));

        return 'api.' . $route['version'] . '.' . $package . ($name !== '' ? '.' . $name : '');
    }
}

