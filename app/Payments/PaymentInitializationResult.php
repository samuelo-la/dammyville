<?php

namespace App\Payments;

readonly class PaymentInitializationResult
{
    public function __construct(
        public bool $successful,
        public ?string $providerReference,
        public int $amountCents,
        public string $currency,
        public ?string $message = null,
    ) {}

    public static function successful(string $providerReference, int $amountCents, string $currency): self
    {
        return new self(true, $providerReference, $amountCents, $currency);
    }

    public static function failed(string $message): self
    {
        return new self(false, null, 0, 'NGN', $message);
    }
}
