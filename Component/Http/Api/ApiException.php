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

namespace Pinoox\Component\Http\Api;

use Pinoox\Component\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * Standard structured exception for JSON APIs.
 *
 * Handled automatically by {@see \Pinoox\Component\Kernel\Listener\ExceptionListener}
 * and serialized using {@see ApiResponse::error()}.
 */
class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        private readonly string $errorCode,
        string $message = '',
        private readonly int $httpStatus = 400,
        private readonly array $details = [],
        private readonly bool $translate = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    public function shouldTranslate(): bool
    {
        return $this->translate;
    }

    public function toResponse(): JsonResponse
    {
        return ApiResponse::error(
            code: $this->errorCode,
            message: $this->getMessage(),
            details: $this->details,
            status: $this->httpStatus,
            translate: $this->translate,
        );
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function badRequest(
        string $message = 'Bad request',
        string $code = 'BAD_REQUEST',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 400, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function unauthorized(
        string $message = 'Unauthorized',
        string $code = 'UNAUTHORIZED',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 401, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function forbidden(
        string $message = 'Access denied',
        string $code = 'ACCESS_DENIED',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 403, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function notFound(
        string $message = 'Resource not found',
        string $code = 'NOT_FOUND',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 404, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function conflict(
        string $message = 'Conflict',
        string $code = 'CONFLICT',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 409, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function unprocessable(
        string $message = 'Unprocessable entity',
        string $code = 'UNPROCESSABLE_ENTITY',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 422, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function tooManyRequests(
        string $message = 'Too many requests',
        string $code = 'TOO_MANY_REQUESTS',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 429, $details, $translate);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function serverError(
        string $message = 'Internal server error',
        string $code = 'SERVER_ERROR',
        array $details = [],
        bool $translate = false,
    ): static {
        return new static($code, $message, 500, $details, $translate);
    }
}
