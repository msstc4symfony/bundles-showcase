<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\Buyer;
use LogicException;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\ElectronicAddress;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Identity\EmailAddress;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;
use MSSTC4PHP\ValueObject\Postal\Exception\InvalidPostalAddressException;
use MSSTC4PHP\ValueObject\Postal\Exception\InvalidPostalCodeException;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The contact name is a British person name, `{"family": "Smith", "given": "John"}`: a composite value object read
 * through the vo-documents codec (msstc4php_vo_base.codec_providers). The postal address takes its country from
 * `country`, so it is built here rather than by the normalizer.
 */
final readonly class BuyerInput
{
    /** Built once, for the validator and the Action: the address, the library's refusal, or null when not buildable. */
    private PostalAddress|InvalidPostalCodeException|InvalidPostalAddressException|null $postal;

    public function __construct(
        public ?EmailAddress $email = null,
        public ?CountryCode $country = null,
        public ?VatNumber $vatNumber = null,
        public ?PersonName $contactName = null,
        #[Assert\Valid]
        public ?AddressInput $address = null,
        public ?ElectronicAddress $electronicAddress = null,
    ) {
        $this->postal = $address instanceof AddressInput && $country instanceof CountryCode ? $this->postal($address, $country) : null;
    }

    /**
     * The violations name the field and never quote it.
     */
    #[Assert\Callback]
    public function validateAddress(ExecutionContextInterface $context): void
    {
        if (!$this->address instanceof AddressInput) {
            return;
        }

        if (!$this->country instanceof CountryCode) {
            $context->buildViolation("A postal address needs the buyer's country.")->atPath('address')->addViolation();

            return;
        }

        $postal = $this->postal;
        if ($postal instanceof InvalidPostalCodeException) {
            $context->buildViolation("This value is not a valid postal code in the buyer's country.")->atPath('address.postalCode')->addViolation();
        } elseif ($postal instanceof InvalidPostalAddressException) {
            $context->buildViolation('This value is not a valid postal address.')->atPath('address')->addViolation();
        }
    }

    public function toBuyer(): Buyer
    {
        return new Buyer($this->email, $this->country, $this->vatNumber, $this->contactName, $this->postalAddress(), $this->electronicAddress);
    }

    private function postalAddress(): ?PostalAddress
    {
        if (!$this->address instanceof AddressInput) {
            return null;
        }

        return $this->postal instanceof PostalAddress
            ? $this->postal
            : throw new LogicException('A postal address that was refused or had no country passed validation.', previous: $this->postal);
    }

    /**
     * Null for a line of another type: that is already a violation of AddressInput.
     */
    private function postal(AddressInput $address, CountryCode $country): PostalAddress|InvalidPostalCodeException|InvalidPostalAddressException|null
    {
        if (array_any($address->lines, static fn (mixed $line): bool => !\is_string($line))) {
            return null;
        }

        try {
            return $address->toPostalAddress($country);
        } catch (InvalidPostalCodeException|InvalidPostalAddressException $refused) {
            return $refused;
        }
    }
}
