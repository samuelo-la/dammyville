<?php

namespace App\Payments;

readonly class PaymentReconciliationRequest
{
    public function __construct(
        public string $paymentReference,
        public ?string $providerReference,
        public int $expectedAmountCents,
        public string $currency,
    ) {}
}
