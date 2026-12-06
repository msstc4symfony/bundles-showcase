<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use LogicException;
use MSSTC4PHP\ValueObject\Crypto\Doctrine\Orm\EvmAddressType;
use MSSTC4PHP\ValueObject\Crypto\Doctrine\Orm\TronAddressType;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Doctrine\Orm\BicType;
use MSSTC4PHP\ValueObject\Doctrine\Orm\IbanType;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use MSSTC4PHP\ValueObject\Financial\Doctrine\Orm\RuAccountNumberType;
use MSSTC4PHP\ValueObject\Financial\Doctrine\Orm\RuBikType;

/**
 * How the buyer pays: a bank account (IBAN, optional BIC), Russian bank details (account number and BIK), a card or a
 * USDT payout address on Tron or Ethereum.
 * A card number is never kept: only its masked form, which is all that is stored, sent to billing and shown. The IBAN
 * and the Russian account number are stored and sent to billing, but shown masked; the BIK is a public bank code. A
 * wallet address is public and shown in full; its format and checksum prove neither ownership nor the token network.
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
        #[ORM\Column(type: RuAccountNumberType::NAME, nullable: true)]
        public ?AccountNumber $ruAccount = null,
        #[ORM\Column(type: RuBikType::NAME, nullable: true)]
        public ?Bik $bik = null,
        #[ORM\Column(type: TronAddressType::NAME, nullable: true)]
        public ?TronAddress $tronAddress = null,
        #[ORM\Column(type: EvmAddressType::NAME, nullable: true)]
        public ?EvmAddress $evmAddress = null,
    ) {
    }

    public static function bankAccount(Iban $iban, ?Bic $bic = null): self
    {
        return new self($iban, $bic, null);
    }

    public static function ruBankAccount(AccountNumber $account, Bik $bik): self
    {
        return new self(null, null, null, $account, $bik);
    }

    public static function card(PaymentCardNumber $number): self
    {
        return new self(null, null, $number->masked());
    }

    public static function usdt(TronAddress|EvmAddress $address): self
    {
        return $address instanceof TronAddress
            ? new self(null, null, null, tronAddress: $address)
            : new self(null, null, null, evmAddress: $address);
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

    public function maskedRuAccount(): ?string
    {
        return $this->ruAccount?->masked();
    }

    public function usdtNetwork(): ?UsdtNetwork
    {
        return match (true) {
            $this->tronAddress instanceof TronAddress => UsdtNetwork::Tron,
            $this->evmAddress instanceof EvmAddress => UsdtNetwork::Ethereum,
            default => null,
        };
    }

    public function usdtAddress(): TronAddress|EvmAddress|null
    {
        return $this->tronAddress ?? $this->evmAddress;
    }

    public function isNone(): bool
    {
        return !$this->iban instanceof Iban && $this->maskedCard === null && !$this->ruAccount instanceof AccountNumber && $this->usdtAddress() === null;
    }

    /**
     * @return 'bank_account'|'ru_bank_account'|'card'|'usdt'
     */
    public function method(): string
    {
        return match (true) {
            $this->iban instanceof Iban => 'bank_account',
            $this->ruAccount instanceof AccountNumber => 'ru_bank_account',
            $this->maskedCard !== null => 'card',
            $this->usdtAddress() !== null => 'usdt',
            default => throw new LogicException('An order without a payment instrument has no payment method.'),
        };
    }
}
