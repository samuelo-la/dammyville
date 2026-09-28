<?php

use App\Logging\SafeLogContextProcessor;

it('keeps only approved log context fields', function () {
    $record = (new SafeLogContextProcessor)([
        'message' => 'internal details with password-value',
        'context' => [
            'request_id' => 'request-123',
            'route' => 'errors.test',
            'method' => 'GET',
            'status_code' => 500,
            'exception' => new RuntimeException('internal details'),
            'application' => 'dammyville',
            'unknown_field' => 'must be removed',
            'password' => 'password-value',
            'token' => 'token-value',
            'authorization' => 'Bearer secret',
            'cookie' => 'cookie-value',
            'session' => ['user_id' => 7],
            'csrf_token' => 'csrf-value',
            'api_key' => 'api-key-value',
            'secret' => 'secret-value',
            'card_number' => '4111111111111111',
            'cvv' => '123',
            'body' => ['password' => 'body-password'],
            'payload' => ['token' => 'body-token'],
        ],
    ]);

    expect($record['message'])->toBe('Unhandled exception')
        ->and($record['context'])->toBe([
            'request_id' => 'request-123',
            'route' => 'errors.test',
            'method' => 'GET',
            'status_code' => 500,
            'exception' => RuntimeException::class,
            'application' => 'dammyville',
        ]);
});
