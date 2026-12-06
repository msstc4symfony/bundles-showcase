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
 * A bank account (`iban`, optional `bic`), Russian bank details (`ruAccount` with `bik`), a card (`cardNumber`) or a
 * USDT payout (`usdt`). The card number lives only in this object: instrument() keeps its masked form.
 */
final readonly class PaymentInput
{
    public function __construct(
        public ?Iban $iban = null,
        public ?Bic $bic = null,
        public ?PaymentCardNumber $cardNumber = null,
        public ?AccountNumber $ruAccount = null,
        public ?Bik $bik = null,
        #[Assert\Valid]
        public ?UsdtInput $usdt = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Give either iban (with an optional bic), ruAccount with bik, cardNumber, or usdt.')]
    public function hasOneInstrument(): bool
    {
        $bankAccount = $this->iban instanceof Iban;
        $ruBankAccount = $this->ruAccount instanceof AccountNumber;
        $card = $this->cardNumber instanceof PaymentCardNumber;
        $usdt = $this->usdt instanceof UsdtInput;

        return match (true) {
            $bankAccount => !$ruBankAccount && !$card && !$usdt && !$this->bik instanceof Bik,
            $ruBankAccount => $this->bik instanceof Bik && !$card && !$usdt && !$this->bic instanceof Bic,
            $card => !$usdt && !$this->bic instanceof Bic && !$this->bik instanceof Bik,
            $usdt => !$this->bic instanceof Bic && !$this->bik instanceof Bik,
            default => false,
        };
    }

    public function instrument(): PaymentInstrument
    {
        return match (true) {
            $this->iban instanceof Iban => PaymentInstrument::bankAccount($this->iban, $this->bic),
            $this->ruAccount instanceof AccountNumber && $this->bik instanceof Bik => PaymentInstrument::ruBankAccount($this->ruAccount, $this->bik),
            $this->cardNumber instanceof PaymentCardNumber => PaymentInstrument::card($this->cardNumber),
            $this->usdt instanceof UsdtInput => PaymentInstrument::usdt($this->usdt->walletAddress()),
            default => throw new LogicException('A payment without an instrument passed validation.'),
        };
    }
}
