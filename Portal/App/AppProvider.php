<?php

/**
 * ***  *  *     *  ****  ****  *    *
 *   *  *  * *   *  *  *  *  *   *  *
 * ***  *  *  *  *  *  *  *  *    *
 *      *  *   * *  *  *  *  *   *  *
 *      *  *    **  ****  ****  *    *
 *
 * @author   Pinoox
 * @link https://www.pinoox.com
 * @license  https://opensource.org/licenses/MIT MIT License
 */

namespace Pinoox\Portal\App;

use Pinoox\Component\Http\Request;
use Pinoox\Component\Http\Response as ObjectPortal2;
use Pinoox\Component\Kernel\Kernel as ObjectPortal3;
use Pinoox\Component\Kernel\SessionStarter;
use Pinoox\Component\Package\App as ObjectPortal1;
use Pinoox\Component\Source\Portal;
use Pinoox\Portal\Database\DB;
use Pinoox\Portal\Dumper;
use Pinoox\Portal\Env;
use Pinoox\Portal\Event;
use Pinoox\Portal\Kernel\HttpKernel;
use Pinoox\Portal\Kernel\Terminal;
use Pinoox\Portal\Session;
use Pinoox\Component\Identity\Identity;
use Pinoox\Component\Kernel\Debug\PinooxDebug;
use Pinoox\Component\Runtime\RuntimeMode;
use Pinoox\Component\Store\Config\Config as ConfigStore;
use Pinoox\Support\SystemConfig;

/**
 * @method static AppProvider prerequisite()
 * @method static Request getRequest()
 * @method static ObjectPortal1 getApp()
 * @method static AppProvider run(string $package = '', string $path = '/')
 * @method static meetingHandle(string $package, string $path, ?\Pinoox\Component\Http\Request $request = NULL, array $attributes = [])
 * @method static \Symfony\Component\HttpFoundation\Response handle(?\Pinoox\Component\Http\Request $request = NULL, int $type = 1)
 * @method static handleByRoute(string $package, ?\Pinoox\Component\Http\Request $request = NULL)
 * @method static ObjectPortal3 getKernel()
 * @method static AppProvider terminate(\Pinoox\Component\Http\Request $request, \Symfony\Component\HttpFoundation\Response $response)
 * @method static AppProvider boot()
 * @method static \Pinoox\Component\Package\AppProvider ___()
 *
 * @see \Pinoox\Component\Package\AppProvider
 */
class AppProvider extends Portal
{
    public static function __register(): void
    {
        self::__bind(\Pinoox\Component\Package\AppProvider::class)->setArguments([
            App::__ref(),
            HttpKernel::__ref(),
            null,
            Session::__ref(),
            Event::__ref(),
        ]);
    }

    public static function __boot(): void
    {
        self::require();
    }

    private static function require(): void
    {
        SessionStarter::configureSavePath();

        $appDebug = (bool) (RuntimeMode::readGlobal()['debug'] ?? false);
        if ($appDebug) {
            Dumper::register();
        }

        if (!\Pinoox\Component\Helpers\EnvBootstrap::loaded()) {
            Env::register();
            SystemConfig::clearCache();
            ConfigStore::reloadEnvSensitive();
        }

        try {
            Identity::boot();
        } catch (\Throwable) {
            // Retry on the next request if pinker/state is not writable yet.
        }

        // Always register the handler so production gets a friendly page (not PHP display_errors).
        // PINOOX_EXCEPTION controls rich vs generic rendering inside the handler.
        if (!PinooxDebug::isEnabled()) {
            PinooxDebug::enable(RuntimeMode::bootDebugEnabled(), $appDebug);
        }
    }

    /**
     * Get the registered name of the component.
     * @return string
     */
    public static function __name(): string
    {
        return 'app.provider';
    }
}

