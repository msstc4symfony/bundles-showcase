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
    public function __construct(
        public ?EmailAddress $email = null,
        public ?CountryCode $country = null,
        public ?VatNumber $vatNumber = null,
        public ?PersonName $contactName = null,
        #[Assert\Valid]
        public ?AddressInput $address = null,
        public ?ElectronicAddress $electronicAddress = null,
    ) {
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

        // A line of another type is already a violation of AddressInput.
        if (array_any($this->address->lines, static fn (mixed $line): bool => !\is_string($line))) {
            return;
        }

        try {
            $this->address->toPostalAddress($this->country);
        } catch (InvalidPostalCodeException) {
            $context->buildViolation("This value is not a valid postal code in the buyer's country.")->atPath('address.postalCode')->addViolation();
        } catch (InvalidPostalAddressException) {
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

        return $this->address->toPostalAddress($this->country ?? throw new LogicException('A postal address without a country passed validation.'));
    }
}
