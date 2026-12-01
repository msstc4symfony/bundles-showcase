<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\OrderItem;
use LogicException;
use MSSTC4PHP\ValueObject\Gs1\Key\Gtin;
use MSSTC4PHP\ValueObject\Identifiers\Publication\Isbn;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ItemInput
{
    public function __construct(
        public ?Gtin $gtin = null,
        public ?Isbn $isbn = null,
        #[Assert\NotNull]
        #[Assert\Type('integer')]
        #[Assert\Range(min: 1, max: OrderItem::MAX_QUANTITY)]
        public mixed $quantity = null,
    ) {
    }

    #[Assert\IsTrue(message: 'Give exactly one of gtin and isbn.')]
    public function hasOneProduct(): bool
    {
        return (!$this->gtin instanceof Gtin) !== (!$this->isbn instanceof Isbn);
    }

    public function product(): Gtin|Isbn
    {
        return $this->gtin ?? $this->isbn ?? throw new LogicException('An item without a gtin or an isbn passed validation.');
    }
}
