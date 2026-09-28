<?php

namespace App\Logging;

class SafeLogContextProcessor
{
    /**
     * @var list<string>
     */
    private const ALLOWED_KEYS = [
        'request_id',
        'route',
        'method',
        'status_code',
        'user_id',
        'exception',
        'invoice_number',
        'payment_reference',
        'paystack_reference',
        'student_id',
        'application',
    ];

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function __invoke(array $record): array
    {
        if (array_key_exists('exception', $record['context'] ?? [])) {
            $record['message'] = 'Unhandled exception';
        }

        $record['context'] = $this->sanitize($record['context'] ?? []);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function sanitize(array $context): array
    {
        $filtered = [];

        foreach ($context as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (! in_array($normalizedKey, self::ALLOWED_KEYS, true) || $this->isSensitiveKey($normalizedKey)) {
                continue;
            }

            $filtered[$normalizedKey] = $this->sanitizeValue($normalizedKey, $value);
        }

        return $filtered;
    }

    protected function sanitizeValue(string $key, mixed $value): mixed
    {
        if ($key === 'exception' && is_object($value)) {
            return $value::class;
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return null;
    }

    protected function isSensitiveKey(string $key): bool
    {
        $sensitivePatterns = [
            'password',
            'secret',
            'token',
            'cookie',
            'session',
            'authorization',
            'csrf',
            'payload',
            'body',
            'card',
            'cvv',
            'api_key',
            'access_key',
            'private_key',
        ];

        foreach ($sensitivePatterns as $pattern) {
            if (str_contains($key, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
