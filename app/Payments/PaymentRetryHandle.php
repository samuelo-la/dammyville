<?php

namespace App\Payments;

use App\Models\Payment;
use LogicException;

readonly class PaymentRetryHandle
{
    private function __construct(
        public int $paymentId,
        public int $invoiceId,
        public int $schoolId,
        public int $amountCents,
        private string $nonce,
    ) {}

    public static function issue(Payment $payment): self
    {
        if (! $payment->exists || $payment->getKey() === null) {
            throw new LogicException('A payment retry handle can only be issued from a persisted payment.');
        }

        $nonce = $payment->metadata['retry_handle_nonce'] ?? null;

        if (! is_string($nonce) || $nonce === '') {
            throw new LogicException('A payment retry handle can only be issued for a server-created attempt.');
        }

        return new self(
            $payment->id,
            $payment->invoice_id,
            $payment->school_id,
            self::parseAmountCents((string) $payment->amount),
            $nonce,
        );
    }

    public function matches(Payment $payment): bool
    {
        return hash_equals($this->nonce, $payment->metadata['retry_handle_nonce'] ?? '')
            && $this->paymentId === $payment->id
            && $this->invoiceId === $payment->invoice_id
            && $this->schoolId === $payment->school_id
            && $this->amountCents === self::parseAmountCents((string) $payment->amount);
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    private static function parseAmountCents(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new LogicException('A payment retry handle requires a valid persisted amount.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
