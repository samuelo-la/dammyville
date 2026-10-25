<?php

namespace App\Payments;

readonly class PaymentVerificationRequest
{
    public function __construct(
        public string $paymentReference,
        public string $providerReference,
        public int $expectedAmountCents,
        public string $currency,
    ) {}
}
