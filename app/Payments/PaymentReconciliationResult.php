<?php

namespace App\Payments;

use LogicException;

readonly class PaymentReconciliationResult
{
    public const string SUCCESSFUL = 'SUCCESSFUL';

    public const string DEFINITIVE_FAILURE = 'DEFINITIVE_FAILURE';

    public const string INDETERMINATE = 'INDETERMINATE';

    private function __construct(
        public string $paymentReference,
        public string $status,
        public ?string $providerReference,
        public ?PaymentReconciliationEvidence $failureEvidence,
        public int $amountCents,
        public string $currency,
        public ?string $message = null,
    ) {}

    public static function successful(
        string $paymentReference,
        string $providerReference,
        int $amountCents,
        string $currency,
    ): self {
        self::assertValidPaymentReference($paymentReference);
        self::assertValidProviderReference($providerReference);

        if ($amountCents <= 0) {
            throw new LogicException('A successful reconciliation requires a positive amount.');
        }

        return new self($paymentReference, self::SUCCESSFUL, $providerReference, null, $amountCents, $currency);
    }

    public static function definitiveFailure(
        string $paymentReference,
        ?string $providerReference,
        ?PaymentReconciliationEvidence $failureEvidence,
        string $message,
    ): self {
        self::assertValidPaymentReference($paymentReference);

        if ($providerReference !== null && ! self::isValidProviderReference($providerReference)) {
            throw new LogicException('A reconciliation provider reference is invalid.');
        }

        return new self($paymentReference, self::DEFINITIVE_FAILURE, $providerReference, $failureEvidence, 0, 'NGN', $message);
    }

    public static function indeterminate(
        string $paymentReference,
        string $message,
        ?string $providerReference = null,
    ): self {
        self::assertValidPaymentReference($paymentReference);

        if ($providerReference !== null) {
            self::assertValidProviderReference($providerReference);
        }

        return new self($paymentReference, self::INDETERMINATE, $providerReference, null, 0, 'NGN', $message);
    }

    private static function assertValidPaymentReference(string $paymentReference): void
    {
        if (preg_match('/^[^\s[:cntrl:]]{1,255}$/u', $paymentReference) !== 1) {
            throw new LogicException('A reconciliation result requires a valid payment reference.');
        }
    }

    private static function assertValidProviderReference(string $providerReference): void
    {
        if (! self::isValidProviderReference($providerReference)) {
            throw new LogicException('A reconciliation result requires a valid provider reference.');
        }
    }

    private static function isValidProviderReference(string $providerReference): bool
    {
        return preg_match('/^[^\s[:cntrl:]]{1,255}$/u', $providerReference) === 1;
    }
}
