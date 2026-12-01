<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use LogicException;
use MSSTC4PHP\ValueObject\Doctrine\Orm\BicType;
use MSSTC4PHP\ValueObject\Doctrine\Orm\IbanType;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;

/**
 * How the buyer pays: a bank account (IBAN, optional BIC) or a card. A card number is never kept: only its masked
 * form, which is all that is stored, sent to billing and shown. The IBAN is stored and sent to billing, but shown masked.
 */
#[ORM\Embeddable]
final readonly class PaymentInstrument
{
    private const int VISIBLE_IBAN_CHARACTERS = 4;

    private function __construct(
        #[ORM\Column(type: IbanType::NAME, nullable: true)]
        public ?Iban $iban,
        #[ORM\Column(type: BicType::NAME, nullable: true)]
        public ?Bic $bic,
        #[ORM\Column(length: PaymentCardNumber::MAX_LENGTH, nullable: true)]
        public ?string $maskedCard,
    ) {
    }

    public static function bankAccount(Iban $iban, ?Bic $bic = null): self
    {
        return new self($iban, $bic, null);
    }

    public static function card(PaymentCardNumber $number): self
    {
        return new self(null, null, $number->masked());
    }

    public static function none(): self
    {
        return new self(null, null, null);
    }

    /**
     * The IBAN as answers show it: only the last four characters, like a card.
     */
    public function maskedIban(): ?string
    {
        if (!$this->iban instanceof Iban) {
            return null;
        }

        $iban = $this->iban->value;

        return str_repeat('*', \strlen($iban) - self::VISIBLE_IBAN_CHARACTERS) . substr($iban, -self::VISIBLE_IBAN_CHARACTERS);
    }

    public function isNone(): bool
    {
        return !$this->iban instanceof Iban && $this->maskedCard === null;
    }

    /**
     * @return 'bank_account'|'card'
     */
    public function method(): string
    {
        return match (true) {
            $this->iban instanceof Iban => 'bank_account',
            $this->maskedCard !== null => 'card',
            default => throw new LogicException('An order without a payment instrument has no payment method.'),
        };
    }
}
