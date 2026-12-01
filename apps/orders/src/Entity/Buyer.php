<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use MSSTC4PHP\ValueObject\Doctrine\Orm\EmailAddressType;
use MSSTC4PHP\ValueObject\Documents\Doctrine\Orm\GbPersonNameType;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Identity\EmailAddress;
use MSSTC4PHP\ValueObject\Organisations\Doctrine\Orm\EuVatNumberType;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;

/**
 * Who placed the order. Every part is optional; an order created without a buyer embeds one with all parts null.
 */
#[ORM\Embeddable]
final readonly class Buyer
{
    public function __construct(
        #[ORM\Column(type: EmailAddressType::NAME, nullable: true)]
        public ?EmailAddress $email = null,
        #[ORM\Column(length: 2, nullable: true, enumType: CountryCode::class)]
        public ?CountryCode $country = null,
        #[ORM\Column(type: EuVatNumberType::NAME, nullable: true)]
        public ?VatNumber $vatNumber = null,
        #[ORM\Column(type: GbPersonNameType::NAME, nullable: true)]
        public ?PersonName $contactName = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return !$this->email instanceof EmailAddress && !$this->country instanceof CountryCode && !$this->vatNumber instanceof VatNumber && !$this->contactName instanceof PersonName;
    }
}
