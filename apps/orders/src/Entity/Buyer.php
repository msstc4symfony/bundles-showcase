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
    /**
     * EAS schemes whose identifier names an organisation, shown in full to a reader without the buyer's consent:
     * 0007 SE organisation number, 0009 FR SIRET, 0060 DUNS, 0088 GLN, 0106 NL KvK, 0192 NO organisation number,
     * 0204 DE Leitweg-ID, 0208 BE KBO, and the Peppol VAT schemes (9906 IT, 9910 HU, 9914 AT, 9920 ES, 9922 to 9953
     * one per country from AD to VA, 9957 FR). The meanings come from the Peppol EAS code list, which vo-einvoicing
     * does not bundle.
     *
     * @var list<non-empty-string>
     */
    private const array ORGANISATION_SCHEMES = [
        '0007', '0009', '0060', '0088', '0106', '0192', '0204', '0208',
        '9906', '9910', '9914', '9920',
        '9922', '9923', '9924', '9925', '9926', '9927', '9928', '9929', '9930', '9931', '9932', '9933', '9934', '9935',
        '9936', '9937', '9938', '9939', '9940', '9941', '9942', '9943', '9944', '9945', '9946', '9947', '9948', '9949',
        '9950', '9951', '9952', '9953', '9957',
    ];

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
     * The electronic address as a reader without the buyer's consent may see it: in full only for a scheme of an
     * organisation identifier and an identifier without '@'; any other scheme (e-mail, an unknown or a personal one)
     * as `<scheme>:***`. An allowlist, because vo-einvoicing accepts every EAS scheme of the right shape.
     */
    public function maskedElectronicAddress(): ?string
    {
        if (!$this->electronicAddress instanceof ElectronicAddress) {
            return null;
        }

        $scheme = $this->electronicAddress->scheme();
        $identifier = $this->electronicAddress->identifier();

        return \in_array($scheme, self::ORGANISATION_SCHEMES, true) && !str_contains($identifier, '@')
            ? $this->electronicAddress->value
            : $scheme . ':***';
    }
}
