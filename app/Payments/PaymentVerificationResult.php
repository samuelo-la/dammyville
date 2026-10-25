<?php

namespace App\Payments;

readonly class PaymentVerificationResult
{
    public function __construct(
        public string $status,
        public ?string $providerReference,
        public int $amountCents,
        public string $currency,
        public ?string $message = null,
    ) {}

    public static function successful(string $providerReference, int $amountCents, string $currency): self
    {
        return new self('SUCCESSFUL', $providerReference, $amountCents, $currency);
    }

    public static function failed(string $message = 'The simulated payment failed.'): self
    {
        return new self('FAILED', null, 0, 'NGN', $message);
    }

    public static function abandoned(string $message = 'The simulated payment was abandoned.'): self
    {
        return new self('ABANDONED', null, 0, 'NGN', $message);
    }

    public static function providerError(string $message = 'The simulated provider failed.'): self
    {
        return new self('ERROR', null, 0, 'NGN', $message);
    }
}
