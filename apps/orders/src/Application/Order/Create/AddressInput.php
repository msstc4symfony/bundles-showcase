<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Postal\Exception\InvalidPostalAddressException;
use MSSTC4PHP\ValueObject\Postal\Exception\InvalidPostalCodeException;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The buyer's postal address as sent: its country is the buyer's. Only the types are checked here; every address rule
 * (line count, field length, characters, the postal code's shape in the country) is vo-postal's, so nothing it accepts
 * is refused.
 */
final readonly class AddressInput
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        #[Assert\All([new Assert\Type('string')])]
        public array $lines = [],
        public ?string $locality = null,
        public ?string $postalCode = null,
        public ?string $dependentLocality = null,
        public ?string $administrativeArea = null,
    ) {
    }

    /**
     * @throws InvalidPostalAddressException when a field breaks the address rules
     * @throws InvalidPostalCodeException when the country's rule refuses the postal code
     */
    public function toPostalAddress(CountryCode $country): PostalAddress
    {
        return PostalAddress::of(
            $country,
            $this->locality ?? '',
            $this->lines,
            $this->postalCode,
            $this->dependentLocality,
            $this->administrativeArea,
        );
    }
}
