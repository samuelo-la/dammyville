<?php

namespace App\Contracts;

use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Payments\PaymentReconciliationRequest;
use App\Payments\PaymentReconciliationResult;
use App\Payments\PaymentVerificationRequest;
use App\Payments\PaymentVerificationResult;

interface PaymentGateway
{
    /**
     * The key is stable for the local payment attempt. Adapters may pass it
     * to providers only when equivalent provider idempotency semantics exist.
     */
    public function initialize(PaymentInitializationRequest $request): PaymentInitializationResult;

    /**
     * Implementations are the trusted provider-adapter boundary. They must
     * return definitive failure only after validating authoritative provider
     * response data for the requested transaction; otherwise return indeterminate.
     */
    public function reconcile(PaymentReconciliationRequest $request): PaymentReconciliationResult;

    public function verify(PaymentVerificationRequest $request): PaymentVerificationResult;
}
