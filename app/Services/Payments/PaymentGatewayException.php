<?php

namespace App\Services\Payments;

use RuntimeException;
use Throwable;

class PaymentGatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?Throwable $markerPersistenceFailure = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array{marker_persistence_failure?: array{type: class-string<Throwable>, code: int}}
     */
    public function context(): array
    {
        if ($this->markerPersistenceFailure === null) {
            return [];
        }

        return [
            'marker_persistence_failure' => [
                'type' => $this->markerPersistenceFailure::class,
                'code' => $this->markerPersistenceFailure->getCode(),
            ],
        ];
    }
}
