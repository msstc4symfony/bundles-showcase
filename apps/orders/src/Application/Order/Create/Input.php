<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\Order;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use Msstc4Symfony\LogicBundle\Application\Action\InputInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Everything but the amount is optional, so `{"amount": 5000}` stays a complete order in EUR. The value-object
 * properties are read by the vo-base-bundle normalizer: an invalid value is a 422 before the Action runs.
 */
final readonly class Input implements InputInterface
{
    /** Upper bound of the PostgreSQL INTEGER column. */
    public const int MAX_AMOUNT = 2_147_483_647;

    /**
     * @param list<ItemInput> $items
     */
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Type('integer')]
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(self::MAX_AMOUNT)]
        public mixed $amount = null,
        public ?CurrencyCode $currency = null,
        #[Assert\Valid]
        public ?BuyerInput $buyer = null,
        #[Assert\Count(max: Order::MAX_ITEMS)]
        #[Assert\Valid]
        public array $items = [],
        #[Assert\Valid]
        public ?PaymentInput $payment = null,
    ) {
    }

    #[Assert\IsTrue(message: 'This currency has no ISO 4217 minor units.')]
    public function hasMinorUnits(): bool
    {
        return !$this->currency instanceof CurrencyCode || $this->currency->isoMinorUnits() !== null;
    }
}
