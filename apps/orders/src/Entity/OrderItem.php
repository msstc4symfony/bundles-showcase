<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use MSSTC4PHP\ValueObject\Gs1\Doctrine\Orm\GtinType;
use MSSTC4PHP\ValueObject\Gs1\Key\Gtin;
use MSSTC4PHP\ValueObject\Identifiers\Doctrine\Orm\IsbnType;
use MSSTC4PHP\ValueObject\Identifiers\Publication\Isbn;
use Symfony\Component\Uid\Uuid;
use Webmozart\Assert\Assert;

/**
 * One line of an order: a trade item (GTIN) or a book (ISBN), never both, and a quantity.
 */
#[ORM\Entity]
#[ORM\Table(name: 'order_items')]
final readonly class OrderItem
{
    public const int MAX_QUANTITY = 10_000;

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(type: GtinType::NAME, nullable: true)]
    private ?Gtin $gtin;

    #[ORM\Column(type: IsbnType::NAME, nullable: true)]
    private ?Isbn $isbn;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'items')]
        #[ORM\JoinColumn(name: 'order_id', nullable: false, onDelete: 'CASCADE')]
        private Order $order,
        Gtin|Isbn $product,
        #[ORM\Column]
        private int $quantity,
    ) {
        Assert::range($quantity, 1, self::MAX_QUANTITY);
        $this->id = Uuid::v7()->toRfc4122();
        $this->gtin = $product instanceof Gtin ? $product : null;
        $this->isbn = $product instanceof Isbn ? $product : null;
    }

    public function order(): Order
    {
        return $this->order;
    }

    public function gtin(): ?Gtin
    {
        return $this->gtin;
    }

    public function isbn(): ?Isbn
    {
        return $this->isbn;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }
}
