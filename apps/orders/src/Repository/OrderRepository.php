<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;

/**
 * @extends ServiceEntityRepository<Order>
 */
final class OrderRepository extends ServiceEntityRepository
{
    public const int MAX_BY_VAT_NUMBER = 50;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /**
     * The newest orders first; the column type org_eu_vat_number binds the value object.
     *
     * @return list<Order>
     */
    public function findByBuyerVatNumber(VatNumber $vatNumber): array
    {
        return array_values($this->findBy(['buyer.vatNumber' => $vatNumber], ['createdAt' => 'DESC'], self::MAX_BY_VAT_NUMBER));
    }
}
