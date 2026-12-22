<?php

use Pinoox\Component\Http\Api\ApiException;
use Pinoox\Component\Http\Request;
use Pinoox\Component\Kernel\Listener\ExceptionListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

it('serializes ApiException factories into the standard ApiResponse envelope', function () {
    $exception = ApiException::notFound('Item missing', 'ITEM_NOT_FOUND', ['id' => 42]);
    $response = $exception->toResponse();
    $payload = json_decode((string) $response->getContent(), true);

    expect($exception->errorCode())->toBe('ITEM_NOT_FOUND')
        ->and($exception->httpStatus())->toBe(404)
        ->and($exception->details())->toBe(['id' => 42])
        ->and($response->getStatusCode())->toBe(404)
        ->and($payload)->toBe([
            'success' => false,
            'error' => [
                'code' => 'ITEM_NOT_FOUND',
                'message' => 'Item missing',
                'details' => ['id' => 42],
            ],
        ]);
});

it('handles ApiException automatically in ExceptionListener', function () {
    $kernel = new class implements HttpKernelInterface {
        public function handle(\Symfony\Component\HttpFoundation\Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
        {
            return new \Symfony\Component\HttpFoundation\Response();
        }
    };

    $event = new ExceptionEvent(
        $kernel,
        Request::create('/api/v1/items', 'GET'),
        HttpKernelInterface::MAIN_REQUEST,
        ApiException::conflict('Already exists', 'DUPLICATE_ITEM', ['field' => 'slug']),
    );

    (new ExceptionListener())->onException($event);

    expect($event->hasResponse())->toBeTrue()
        ->and($event->isAllowingCustomResponseCode())->toBeTrue()
        ->and($event->getResponse()?->getStatusCode())->toBe(409);

    $payload = json_decode((string) $event->getResponse()?->getContent(), true);
    expect($payload['success'])->toBeFalse()
        ->and($payload['error']['code'])->toBe('DUPLICATE_ITEM')
        ->and($payload['error']['message'])->toBe('Already exists')
        ->and($payload['error']['details'])->toBe(['field' => 'slug']);
});
