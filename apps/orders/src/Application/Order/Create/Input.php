<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\Order;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\InvoiceTypeCode;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use Msstc4Symfony\LogicBundle\Application\Action\InputInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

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
        public ?InvoiceTypeCode $invoiceTypeCode = null,
    ) {
    }

    /**
     * A historic code (XEU, BEC…) has no ISO 4217 minor units, so no money scale: a 422 on currency, not a 500.
     */
    #[Assert\Callback]
    public function validateCurrency(ExecutionContextInterface $context): void
    {
        if ($this->currency instanceof CurrencyCode && $this->currency->isoMinorUnits() === null) {
            $context->buildViolation('This currency has no ISO 4217 minor units.')->atPath('currency')->addViolation();
        }
    }
}
