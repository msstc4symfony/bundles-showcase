<?php

declare(strict_types=1);

namespace App\Message;

use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;

final readonly class PaymentProcessed
{
    /**
     * @param CreditorReference|null $reference ISO 11649 reference billing issued for an approved bank-account payment
     */
    public function __construct(
        public string $orderId,
        public bool $approved,
        public ?CreditorReference $reference = null,
    ) {
    }
}
