<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\Order;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;

/**
 * Sent to billing with symfony_serializer: the value objects travel in their canonical form and billing rebuilds them
 * through the same vo-base-bundle normalizer. Every field after amount is optional, so a message of an older orders
 * still decodes (as EUR, without an instrument). A card goes only masked; a Russian account goes in clear, as the IBAN
 * does, because billing checks its control key against the BIK. A USDT payout goes as the canonical address of its
 * network: a Tron address or an EIP-55 EVM address.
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

    public static function of(Order $order): self
    {
        $payment = $order->payment();

        return new self(
            $order->id(),
            $order->amount(),
            $order->currency(),
            $payment?->iban,
            $payment?->bic,
            $payment?->maskedCard,
            $payment?->ruAccount,
            $payment?->bik,
            $payment?->tronAddress,
            $payment?->evmAddress,
        );
    }
}
