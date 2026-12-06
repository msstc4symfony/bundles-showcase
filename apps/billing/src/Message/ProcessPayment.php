<?php

declare(strict_types=1);

namespace App\Message;

use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;

/**
 * Sent by orders (same class name there): the value objects arrive in their canonical form and the vo-base-bundle
 * normalizer rebuilds them. A message without currency or instrument is an order of an older orders: EUR, no
 * instrument. A card arrives masked only; a Russian account arrives in clear with its
 * BIK, billing checks the control key. A USDT payout arrives as a Tron or an EVM address.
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
        public ?AccountNumber $ruAccount = null,
        public ?Bik $bik = null,
        public ?TronAddress $tronAddress = null,
        public ?EvmAddress $evmAddress = null,
    ) {
    }

    public function money(): MoneyAmount
    {
        return new MoneyAmount($this->amount, $this->currency);
    }
}
