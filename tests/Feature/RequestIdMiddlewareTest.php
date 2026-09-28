<?php

use App\Http\Middleware\RequestIdMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('generates and exposes a server-controlled request id on each request', function () {
    Route::get('/request-id-test', function () {
        return response()->json([
            'request_id' => Context::get('request_id'),
            'route' => Context::get('route'),
            'method' => Context::get('method'),
        ]);
    });

    $response = $this->get('/request-id-test', [
        'X-Request-Id' => 'client-chosen-request-id',
        'X-Correlation-Id' => 'external-correlation-id',
    ]);

    $response->assertOk();
    $requestId = $response->headers->get('X-Request-Id');
    expect($requestId)->not->toBe('client-chosen-request-id')
        ->and($requestId)->toMatch('/^[A-Za-z0-9-_.]{12,128}$/')
        ->and(Str::isUuid($requestId))->toBeTrue();
    $response->assertHeader('X-Correlation-Id', $requestId);
    $response->assertJsonPath('request_id', $requestId);
    $response->assertJsonPath('route', null);
    $response->assertJsonPath('method', 'GET');
});

it('generates a new request id even when the client sends an unsafe value', function () {
    Route::get('/request-id-unsafe', function () {
        return response()->json(['request_id' => Context::get('request_id')]);
    });

    $response = $this->get('/request-id-unsafe', ['X-Request-Id' => 'DROP TABLE users; --']);

    $response->assertOk();
    $requestId = $response->headers->get('X-Request-Id');
    expect($requestId)->not->toBe('DROP TABLE users; --')
        ->and($requestId)->toMatch('/^[A-Za-z0-9-_.]{12,128}$/')
        ->and(Str::isUuid($requestId))->toBeTrue();
    $response->assertJsonPath('request_id', $requestId);
});

it('does not add an unresolved raw path to logging context', function () {
    Context::forget('route');

    app(RequestIdMiddleware::class)->handle(
        Request::create('/reset/password-secret-value'),
        fn () => response()->json(['ok' => true]),
    );

    expect(Context::get('route'))->toBeNull();
});
