<?php

namespace App\Payments;

use LogicException;

readonly class PaymentInitializationResult
{
    public const string SUCCESSFUL = 'SUCCESSFUL';

    public const string DEFINITIVE_FAILURE = 'DEFINITIVE_FAILURE';

    public const string INDETERMINATE = 'INDETERMINATE';

    private function __construct(
        public string $status,
        public ?string $providerReference,
        public int $amountCents,
        public string $currency,
        public ?string $message = null,
    ) {}

    public static function successful(string $providerReference, int $amountCents, string $currency): self
    {
        self::assertValidProviderReference($providerReference);

        if ($amountCents <= 0) {
            throw new LogicException('A successful initialization requires a positive amount.');
        }

        return new self(self::SUCCESSFUL, $providerReference, $amountCents, $currency);
    }

    public static function definitiveFailure(string $message): self
    {
        return new self(self::DEFINITIVE_FAILURE, null, 0, 'NGN', $message);
    }

    public static function indeterminate(string $message, ?string $providerReference = null): self
    {
        if ($providerReference !== null) {
            self::assertValidProviderReference($providerReference);
        }

        return new self(self::INDETERMINATE, $providerReference, 0, 'NGN', $message);
    }

    /**
     * @deprecated Use definitiveFailure() to make the provider guarantee explicit.
     */
    public static function failed(string $message): self
    {
        return self::definitiveFailure($message);
    }

    private static function assertValidProviderReference(string $providerReference): void
    {
        if (preg_match('/^[^\s[:cntrl:]]{1,255}$/u', $providerReference) !== 1) {
            throw new LogicException('A payment initialization result requires a valid provider reference.');
        }
    }
}
