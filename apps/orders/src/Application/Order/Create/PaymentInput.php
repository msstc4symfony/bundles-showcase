<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\PaymentInstrument;
use LogicException;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A bank account (`iban`, optional `bic`), Russian bank details (`ruAccount` with `bik`) or a card (`cardNumber`).
 * The card number lives only in this object: instrument() keeps its masked form.
 */
final readonly class PaymentInput
{
    public function __construct(
        public ?Iban $iban = null,
        public ?Bic $bic = null,
        public ?PaymentCardNumber $cardNumber = null,
        public ?AccountNumber $ruAccount = null,
        public ?Bik $bik = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Give either iban (with an optional bic), ruAccount with bik, or cardNumber.')]
    public function hasOneInstrument(): bool
    {
        $bankAccount = $this->iban instanceof Iban;
        $ruBankAccount = $this->ruAccount instanceof AccountNumber;
        $card = $this->cardNumber instanceof PaymentCardNumber;

        return match (true) {
            $bankAccount => !$ruBankAccount && !$card && !$this->bik instanceof Bik,
            $ruBankAccount => $this->bik instanceof Bik && !$card && !$this->bic instanceof Bic,
            $card => !$this->bic instanceof Bic && !$this->bik instanceof Bik,
            default => false,
        };
    }

    public function instrument(): PaymentInstrument
    {
        return match (true) {
            $this->iban instanceof Iban => PaymentInstrument::bankAccount($this->iban, $this->bic),
            $this->ruAccount instanceof AccountNumber && $this->bik instanceof Bik => PaymentInstrument::ruBankAccount($this->ruAccount, $this->bik),
            $this->cardNumber instanceof PaymentCardNumber => PaymentInstrument::card($this->cardNumber),
            default => throw new LogicException('A payment without an instrument passed validation.'),
        };
    }
}
