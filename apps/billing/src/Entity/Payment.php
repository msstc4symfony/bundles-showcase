<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PaymentRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use MSSTC4PHP\ValueObject\Doctrine\Orm\BicType;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Doctrine\Orm\IbanType;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use MSSTC4PHP\ValueObject\Financial\Doctrine\Orm\CreditorReferenceType;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: PaymentRepository::class)]
#[ORM\UniqueConstraint(columns: ['order_id'])]
final readonly class Payment
{
    /** The longest ISO 11649 body; billing uses the end of the order id, whose last part is random. */
    private const int REFERENCE_BODY_LENGTH = 21;

    /** At most the first six and always the last four digits visible, as PaymentCardNumber::masked() gives them. */
    private const string MASKED_CARD = '/^\d{0,6}\*+\d{4}$/D';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    /** Issued for an approved bank-account payment only: the buyer quotes it on the transfer. */
    #[ORM\Column(type: CreditorReferenceType::NAME, nullable: true)]
    private ?CreditorReference $reference;

    public function __construct(
        #[ORM\Column(type: Types::GUID)]
        private string $orderId,
        #[ORM\Embedded(class: MoneyAmount::class, columnPrefix: 'amount_')]
        private MoneyAmount $amount,
        #[ORM\Column]
        private bool $approved,
        #[ORM\Column(type: IbanType::NAME, nullable: true)]
        private ?Iban $iban = null,
        #[ORM\Column(type: BicType::NAME, nullable: true)]
        private ?Bic $bic = null,
        #[ORM\Column(length: PaymentCardNumber::MAX_LENGTH, nullable: true)]
        private ?string $maskedCard = null,
    ) {
        if (!Uuid::isValid($orderId)) {
            throw new InvalidArgumentException('The order id must be a UUID.');
        }

        if ($iban instanceof Iban && $maskedCard !== null) {
            throw new InvalidArgumentException('A payment is by bank account or by card, not both.');
        }

        if ($maskedCard !== null && preg_match(self::MASKED_CARD, $maskedCard) !== 1) {
            throw new InvalidArgumentException('A card number must arrive masked.');
        }

        $this->id = Uuid::v7()->toRfc4122();
        $this->createdAt = new DateTimeImmutable();
        $this->reference = $approved && $iban instanceof Iban
            ? CreditorReference::fromParts(substr(str_replace('-', '', $orderId), -self::REFERENCE_BODY_LENGTH))
            : null;
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }

    public function amount(): MoneyAmount
    {
        return $this->amount;
    }

    public function iban(): ?Iban
    {
        return $this->iban;
    }

    public function bic(): ?Bic
    {
        return $this->bic;
    }

    public function maskedCard(): ?string
    {
        return $this->maskedCard;
    }

    public function reference(): ?CreditorReference
    {
        return $this->reference;
    }
}
