<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\PaymentInstrument;
use LogicException;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A bank account (`iban`, optional `bic`) or a card (`cardNumber`). The card number lives only in this object:
 * instrument() keeps its masked form.
 */
final readonly class PaymentInput
{
    public function __construct(
        public ?Iban $iban = null,
        public ?Bic $bic = null,
        public ?PaymentCardNumber $cardNumber = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Give either iban (with an optional bic) or cardNumber.')]
    public function hasOneInstrument(): bool
    {
        return $this->iban instanceof Iban ? !$this->cardNumber instanceof PaymentCardNumber : $this->cardNumber instanceof PaymentCardNumber && !$this->bic instanceof Bic;
    }

    public function instrument(): PaymentInstrument
    {
        return match (true) {
            $this->iban instanceof Iban => PaymentInstrument::bankAccount($this->iban, $this->bic),
            $this->cardNumber instanceof PaymentCardNumber => PaymentInstrument::card($this->cardNumber),
            default => throw new LogicException('A payment without an instrument passed validation.'),
        };
    }
}
