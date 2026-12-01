<?php

declare(strict_types=1);

namespace App\Message;

use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;

/**
 * Sent by orders (same class name there): the value objects arrive in their canonical form and the vo-base-bundle
 * normalizer rebuilds them. A message without currency or instrument is an order of an older orders: EUR, no
 * instrument. A card arrives masked only.
 */
final readonly class ProcessPayment
{
    public function __construct(
        public string $orderId,
        public int $amount,
        public CurrencyCode $currency = CurrencyCode::EUR,
        public ?Iban $iban = null,
        public ?Bic $bic = null,
        public ?string $maskedCard = null,
    ) {
    }

    public function money(): MoneyAmount
    {
        return new MoneyAmount($this->amount, $this->currency);
    }
}
