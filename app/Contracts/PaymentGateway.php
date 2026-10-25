<?php

namespace App\Contracts;

use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Payments\PaymentVerificationRequest;
use App\Payments\PaymentVerificationResult;

interface PaymentGateway
{
    /**
     * The key is stable for the local payment attempt. Adapters may pass it
     * to providers only when equivalent provider idempotency semantics exist.
     */
    public function initialize(PaymentInitializationRequest $request): PaymentInitializationResult;

    public function verify(PaymentVerificationRequest $request): PaymentVerificationResult;
}
