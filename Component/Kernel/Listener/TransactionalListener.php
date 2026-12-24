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

namespace Pinoox\Component\Kernel\Listener;

use Pinoox\Component\Database\DatabaseManager;
use Pinoox\Component\Database\Transactional;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class TransactionalListener implements EventSubscriberInterface
{
    private ?DatabaseManager $db;
    private static array $transactionalCache = [];

    public function __construct(?DatabaseManager $db = null)
    {
        $this->db = $db;
    }

    private function db(): ?DatabaseManager
    {
        return $this->db ?? \Pinoox\Portal\Database\DB::___();
    }

    public function onController(ControllerEvent $event): void
    {
        $controller = $event->getController();
        if ($this->hasTransactional($controller)) {
            $this->db()?->currentConnection()->beginTransaction();
            $event->getRequest()->attributes->set('transactional', true);
        }
    }

    private function hasTransactional($controller): bool
    {
        if ($controller instanceof \Closure) {
            return $this->hasTransactionalAttribute(new \ReflectionFunction($controller));
        }

        if (is_array($controller)) {
            $class = $controller[0] ?? $controller;
            $className = is_object($class) ? get_class($class) : (string) $class;
            $method = $controller[1] ?? null;
            $cacheKey = $className . '@' . ($method ?? '');

            if (isset(self::$transactionalCache[$cacheKey])) {
                return self::$transactionalCache[$cacheKey];
            }

            if ($this->hasTransactionalAttribute(new \ReflectionClass($className))) {
                return self::$transactionalCache[$cacheKey] = true;
            }

            if ($method && $this->hasTransactionalAttribute(new \ReflectionMethod($className, $method))) {
                return self::$transactionalCache[$cacheKey] = true;
            }

            return self::$transactionalCache[$cacheKey] = false;
        }

        return false;
    }

    private function hasTransactionalAttribute(\ReflectionClass|\ReflectionFunction|\ReflectionMethod $reflection): bool
    {
        return (bool)$reflection->getAttributes(Transactional::class);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->get('transactional')) {
            $response = $event->getResponse();
            if ($response && $response->getStatusCode() >= 400) {
                $this->db()?->currentConnection()->rollBack();
            } else {
                $this->db()?->currentConnection()->commit();
            }
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        if ($event->getRequest()->attributes->get('transactional')) {
            $this->db()?->currentConnection()->rollBack();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return array(
            KernelEvents::CONTROLLER => 'onController',
            KernelEvents::RESPONSE => 'onResponse',
            KernelEvents::EXCEPTION => 'onException',
        );
    }
}