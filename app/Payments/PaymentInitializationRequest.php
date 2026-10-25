<?php

namespace App\Payments;

readonly class PaymentInitializationRequest
{
    public function __construct(
        public string $paymentReference,
        public string $idempotencyKey,
        public int $amountCents,
        public string $currency,
    ) {}
}
