<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\Buyer;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Identity\EmailAddress;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;

/**
 * The contact name is a British person name, `{"family": "Smith", "given": "John"}`: a composite value object read
 * through the vo-documents codec (msstc4php_vo_base.codec_providers).
 */
final readonly class BuyerInput
{
    public function __construct(
        public ?EmailAddress $email = null,
        public ?CountryCode $country = null,
        public ?VatNumber $vatNumber = null,
        public ?PersonName $contactName = null,
    ) {
    }

    public function toBuyer(): Buyer
    {
        return new Buyer($this->email, $this->country, $this->vatNumber, $this->contactName);
    }
}
