<?php

namespace App\Payments;

use LogicException;

readonly class PaymentReconciliationEvidence
{
    private function __construct(
        public string $providerReference,
        public string $evidenceReference,
    ) {}

    /**
     * This factory is reserved for trusted gateway adapters after validating
     * authoritative provider response data for the referenced transaction.
     * The service cannot independently establish provider authenticity.
     */
    public static function fromValidatedProviderResponse(
        string $providerReference,
        string $providerResponseReference,
    ): self {
        self::assertValidReference($providerReference, 'provider reference');
        self::assertValidReference($providerResponseReference, 'provider response reference');

        return new self($providerReference, $providerResponseReference);
    }

    private static function assertValidReference(string $reference, string $name): void
    {
        if (preg_match('/^[^\s[:cntrl:]]{1,255}$/u', $reference) !== 1) {
            throw new LogicException("A reconciliation {$name} is invalid.");
        }
    }
}
