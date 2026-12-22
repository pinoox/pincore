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

namespace Pinoox\Flow;

use Pinoox\Component\Flow\Flow;
use Pinoox\Component\Helpers\PinooxScriptHelper;
use Pinoox\Component\Http\Request;
use Pinoox\Portal\App\App;
use Pinoox\Portal\Auth;
use Pinoox\Portal\View;

/**
 * Reusable global bootstrap flow for hybrid/SPA Pinoox apps.
 *
 * Boots authentication for the current request and populates the `bootstrap`
 * Twig view variable (`window.__PINOOX__`) with URL, auth, and locale metadata.
 *
 * Use directly in `app.php` (`'flow' => [\Pinoox\Flow\BootstrapFlow::class]`)
 * or extend and override {@see bootstrapProps()} to add custom page properties.
 */
class BootstrapFlow extends Flow
{
    protected function before(Request $request): void
    {
        if ($this->resetAuthBeforeBoot()) {
            Auth::reset();
        }

        Auth::boot();

        View::set(
            $this->viewVariable(),
            PinooxScriptHelper::bootstrap($this->bootstrapProps($request)),
        );
    }

    protected function resetAuthBeforeBoot(): bool
    {
        return true;
    }

    protected function viewVariable(): string
    {
        return 'bootstrap';
    }

    /**
     * Extra properties merged into {@see PinooxScriptHelper::bootstrap()}.
     *
     * @return array<string, mixed>
     */
    protected function bootstrapProps(Request $request): array
    {
        $locale = App::get('lang');

        return [
            'locale' => is_string($locale) && $locale !== '' ? $locale : 'en',
        ];
    }
}
