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

use Pinoox\Component\Http\Api\ApiResponse;
use Pinoox\Component\Http\Request;
use Pinoox\Component\Router\Route;
use Pinoox\Portal\Auth;

/**
 * Ready-to-use JSON API authentication flow returning the standard {@see ApiResponse} envelope.
 *
 * Use directly via flow alias `api.auth` (or subclass to customize `authorize()` / `exclude()`).
 */
class ApiAuthFlow extends AuthFlow
{
    protected function before(Request $request): void
    {
        Auth::boot();
    }

    protected function exit(Request $request, Route $route)
    {
        return $this->defaultUnauthenticated($request);
    }

    protected function defaultUnauthenticated(Request $request)
    {
        return ApiResponse::error(
            code: 'ACCESS_DENIED',
            message: 'Access denied',
            status: 401,
            translate: false,
        );
    }

    protected function forbidden(Request $request, ?Route $route)
    {
        return ApiResponse::error(
            code: 'FORBIDDEN',
            message: 'Access denied',
            status: 403,
            translate: false,
        );
    }
}
