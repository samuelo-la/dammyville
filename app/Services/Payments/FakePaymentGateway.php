<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentInitializationResult;
use App\Payments\PaymentVerificationRequest;
use App\Payments\PaymentVerificationResult;
use Closure;
use Throwable;

class FakePaymentGateway implements PaymentGateway
{
    private ?PaymentInitializationResult $nextInitializationResult = null;

    private ?Throwable $nextInitializationException = null;

    private ?Throwable $nextVerificationException = null;

    private ?Closure $verificationObserver = null;

    private ?Closure $initializationObserver = null;

    /**
     * @var array<string, PaymentVerificationResult>
     */
    private array $verificationResults = [];

    public function initialize(PaymentInitializationRequest $request): PaymentInitializationResult
    {
        if ($this->initializationObserver !== null) {
            ($this->initializationObserver)($request);
        }

        if ($this->nextInitializationException !== null) {
            $exception = $this->nextInitializationException;
            $this->nextInitializationException = null;

            throw $exception;
        }

        if ($this->nextInitializationResult !== null) {
            $result = $this->nextInitializationResult;
            $this->nextInitializationResult = null;

            return $result;
        }

        $providerReference = 'FAKE-'.strtoupper(substr(hash('sha256', $request->paymentReference), 0, 24));

        return PaymentInitializationResult::successful(
            $providerReference,
            $request->amountCents,
            $request->currency,
        );
    }

    public function verify(PaymentVerificationRequest $request): PaymentVerificationResult
    {
        if ($this->verificationObserver !== null) {
            ($this->verificationObserver)($request);
        }

        if ($this->nextVerificationException !== null) {
            $exception = $this->nextVerificationException;
            $this->nextVerificationException = null;

            throw $exception;
        }

        return $this->verificationResults[$request->providerReference]
            ?? PaymentVerificationResult::successful(
                $request->providerReference,
                $request->expectedAmountCents,
                $request->currency,
            );
    }

    public function queueInitializationResult(PaymentInitializationResult $result): void
    {
        $this->nextInitializationResult = $result;
    }

    public function queueInitializationException(Throwable $exception): void
    {
        $this->nextInitializationException = $exception;
    }

    public function queueVerificationException(Throwable $exception): void
    {
        $this->nextVerificationException = $exception;
    }

    public function setVerificationResult(string $providerReference, PaymentVerificationResult $result): void
    {
        $this->verificationResults[$providerReference] = $result;
    }

    public function clearVerificationResults(): void
    {
        $this->verificationResults = [];
    }

    public function observeVerification(Closure $observer): void
    {
        $this->verificationObserver = $observer;
    }

    public function observeInitialization(Closure $observer): void
    {
        $this->initializationObserver = $observer;
    }
}
