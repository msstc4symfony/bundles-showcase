<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use MSSTC4PHP\ValueObject\Doctrine\Orm\EmailAddressType;
use MSSTC4PHP\ValueObject\Documents\Doctrine\Orm\GbPersonNameType;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\EInvoicing\Doctrine\Orm\ElectronicAddressType;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\ElectronicAddress;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Identity\EmailAddress;
use MSSTC4PHP\ValueObject\Organisations\Doctrine\Orm\EuVatNumberType;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;
use MSSTC4PHP\ValueObject\Postal\Doctrine\Orm\PostalAddressType;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;

/**
 * Who placed the order. Every part is optional; an order created without a buyer embeds one with all parts null. A
 * postal address is in the buyer's country.
 */
#[ORM\Embeddable]
final readonly class Buyer
{
    /** The EAS scheme of an e-mail address (EN 16931 BT-49): its identifier is personal data. */
    private const string MAIL_SCHEME = 'EM';

    /**
     * @throws InvalidArgumentException when the address is not in the buyer's country
     */
    public function __construct(
        #[ORM\Column(type: EmailAddressType::NAME, nullable: true)]
        public ?EmailAddress $email = null,
        #[ORM\Column(length: 2, nullable: true, enumType: CountryCode::class)]
        public ?CountryCode $country = null,
        #[ORM\Column(type: EuVatNumberType::NAME, nullable: true)]
        public ?VatNumber $vatNumber = null,
        #[ORM\Column(type: GbPersonNameType::NAME, nullable: true)]
        public ?PersonName $contactName = null,
        #[ORM\Column(type: PostalAddressType::NAME, nullable: true)]
        public ?PostalAddress $address = null,
        #[ORM\Column(type: ElectronicAddressType::NAME, nullable: true)]
        public ?ElectronicAddress $electronicAddress = null,
    ) {
        if ($address instanceof PostalAddress && $address->country !== $country) {
            throw new InvalidArgumentException("A postal address must be in the buyer's country.");
        }
    }

    public function isEmpty(): bool
    {
        return !$this->email instanceof EmailAddress && !$this->country instanceof CountryCode && !$this->vatNumber instanceof VatNumber
            && !$this->contactName instanceof PersonName && !$this->address instanceof PostalAddress && !$this->electronicAddress instanceof ElectronicAddress;
    }

    /**
     * The electronic address as a reader without the buyer's consent may see it: an e-mail identifier hidden, any
     * other scheme (a GLN, a company or VAT identifier) in full.
     */
    public function maskedElectronicAddress(): ?string
    {
        if (!$this->electronicAddress instanceof ElectronicAddress) {
            return null;
        }

        return $this->electronicAddress->scheme() === self::MAIL_SCHEME ? self::MAIL_SCHEME . ':***' : $this->electronicAddress->value;
    }
}
