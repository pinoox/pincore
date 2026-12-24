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

namespace Pinoox\Component\Router;

use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher as BaseUrlMatcher;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;

class UrlMatcher extends BaseUrlMatcher
{
    public function match(string $pathinfo): array
    {
        $pathinfo = rtrim($pathinfo, '/'); // remove trailing slash
        return parent::match($pathinfo);
    }

    /**
     * Fast pre-filtered route matching: avoids calling $route->compile() and preg_match()
     * on routes whose static path or literal prefix cannot match $pathinfo.
     */
    protected function matchCollection(string $pathinfo, SymfonyRouteCollection $routes): array
    {
        if ('HEAD' === $method = $this->context->getMethod()) {
            $method = 'GET';
        }
        $supportsTrailingSlash = 'GET' === $method && $this instanceof RedirectableUrlMatcherInterface;
        $trimmedPathinfo = '' === ($trimmedPathinfo = rtrim($pathinfo, '/')) ? '/' : $trimmedPathinfo;

        foreach ($routes as $name => $route) {
            $rawPath = $route->getPath();
            $bracePos = strpos($rawPath, '{');

            if ($bracePos === false) {
                $trimmedRaw = '' === ($trimmedRaw = rtrim($rawPath, '/')) ? '/' : $trimmedRaw;
                if ($trimmedRaw !== $trimmedPathinfo) {
                    continue;
                }

                // Fast-path for static routes without host regexes
                if ($route->getHost() === '') {
                    $attributes = $this->getAttributes($route, $name, []);
                    $status = $this->handleRouteRequirements($pathinfo, $name, $route, $attributes);
                    if (self::REQUIREMENT_MISMATCH === $status[0]) {
                        continue;
                    }

                    if ($route->getSchemes() && !$route->hasScheme($this->context->getScheme())) {
                        $this->allowSchemes = array_merge($this->allowSchemes, $route->getSchemes());
                        continue;
                    }

                    $requiredMethods = $route->getMethods();
                    if ($requiredMethods && !\in_array($method, $requiredMethods, true)) {
                        $this->allow = array_merge($this->allow, $requiredMethods);
                        continue;
                    }

                    return array_replace($attributes, $status[1] ?? []);
                }
            } else {
                // Skip compiling dynamic routes whose mandatory leading segments cannot match
                $slashPos = strrpos(substr($rawPath, 0, $bracePos), '/');
                if ($slashPos !== false && $slashPos > 0) {
                    $safePrefix = substr($rawPath, 0, $slashPos);
                    if (!str_starts_with($trimmedPathinfo, $safePrefix)) {
                        continue;
                    }
                }
            }

            $compiledRoute = $route->compile();
            $staticPrefix = rtrim($compiledRoute->getStaticPrefix(), '/');
            $requiredMethods = $route->getMethods();

            if ('' !== $staticPrefix && !str_starts_with($trimmedPathinfo, $staticPrefix)) {
                continue;
            }
            $regex = $compiledRoute->getRegex();

            $pos = strrpos($regex, '$');
            $hasTrailingSlash = '/' === $regex[$pos - 1];
            $regex = substr_replace($regex, '/?$', $pos - $hasTrailingSlash, 1 + $hasTrailingSlash);

            if (!preg_match($regex, $pathinfo, $matches)) {
                continue;
            }

            $hasTrailingVar = $trimmedPathinfo !== $pathinfo && preg_match('#\{[\w\x80-\xFF]+\}/?$#', $rawPath);

            if ($hasTrailingVar && ($hasTrailingSlash || (null === $m = $matches[\count($compiledRoute->getPathVariables())] ?? null) || '/' !== ($m[-1] ?? '/')) && preg_match($regex, $trimmedPathinfo, $m)) {
                if ($hasTrailingSlash) {
                    $matches = $m;
                } else {
                    $hasTrailingVar = false;
                }
            }

            $hostMatches = [];
            if ($compiledRoute->getHostRegex() && !preg_match($compiledRoute->getHostRegex(), $this->context->getHost(), $hostMatches)) {
                continue;
            }

            $attributes = $this->getAttributes($route, $name, array_replace($matches, $hostMatches));

            $status = $this->handleRouteRequirements($pathinfo, $name, $route, $attributes);

            if (self::REQUIREMENT_MISMATCH === $status[0]) {
                continue;
            }

            if ('/' !== $pathinfo && !$hasTrailingVar && $hasTrailingSlash === ($trimmedPathinfo === $pathinfo)) {
                if ($supportsTrailingSlash && (!$requiredMethods || \in_array('GET', $requiredMethods, true))) {
                    return $this->allow = $this->allowSchemes = [];
                }
                continue;
            }

            if ($route->getSchemes() && !$route->hasScheme($this->context->getScheme())) {
                $this->allowSchemes = array_merge($this->allowSchemes, $route->getSchemes());
                continue;
            }

            if ($requiredMethods && !\in_array($method, $requiredMethods, true)) {
                $this->allow = array_merge($this->allow, $requiredMethods);
                continue;
            }

            return array_replace($attributes, $status[1] ?? []);
        }

        return [];
    }
}