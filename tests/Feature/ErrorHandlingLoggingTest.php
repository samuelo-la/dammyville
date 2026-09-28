<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('returns safe responses with a request id for representative client errors', function (int $status) {
    Route::get("/error-{$status}", function () use ($status) {
        if ($status === 422) {
            throw ValidationException::withMessages(['field' => 'The field is invalid.']);
        }

        abort($status);
    });

    $response = $this->getJson("/error-{$status}");
    $requestId = $response->headers->get('X-Request-Id');

    $response->assertStatus($status)
        ->assertHeader('X-Request-Id', $requestId)
        ->assertHeader('X-Correlation-Id', $requestId)
        ->assertJsonMissing(['trace' => true]);

    expect($requestId)->not->toBeEmpty()
        ->and($response->getContent())->not->toContain('vendor\\laravel\\framework');
})->with([400, 401, 403, 404, 419, 422, 429]);

it('returns a safe production response and logs the request id for server errors', function () {
    config(['app.debug' => false]);
    $loggedContexts = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$loggedContexts): void {
        $loggedContexts[] = $event->context;
    });

    Route::get('/error-500', function () {
        Log::error('Server failure', [
            'request_id' => Context::get('request_id'),
            'password' => 'must-not-be-logged',
        ]);

        throw new RuntimeException('internal implementation details');
    });

    $response = $this->getJson('/error-500');
    $requestId = $response->headers->get('X-Request-Id');

    $response->assertStatus(500)
        ->assertHeader('X-Request-Id', $requestId)
        ->assertHeader('X-Correlation-Id', $requestId);

    expect($response->getContent())->not->toContain('internal implementation details')
        ->and($response->getContent())->not->toContain('RuntimeException')
        ->and($response->getContent())->not->toContain('vendor\\laravel\\framework')
        ->and(collect($loggedContexts)->contains(
            fn (array $context): bool => ($context['request_id'] ?? null) === $requestId,
        ))->toBeTrue();
});
