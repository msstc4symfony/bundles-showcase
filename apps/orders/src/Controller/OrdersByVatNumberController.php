<?php

declare(strict_types=1);

namespace App\Controller;

use App\Order\OrderSummaryView;
use App\Repository\OrderRepository;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;
use Msstc4Symfony\SloBundle\Application\Attribute\IgnoreMonitoring;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The vo-base-bundle argument resolver builds the VatNumber from the path; an invalid one is a 404 before this runs.
 */
#[AsController]
final readonly class OrdersByVatNumberController
{
    public function __construct(
        private OrderRepository $orders,
    ) {
    }

    #[Route('/orders/by-vat/{vatNumber}', name: 'orders_by_vat_number', methods: ['GET'], format: 'json')]
    #[IgnoreMonitoring(reason: 'Read path; the showcase declares SLOs on writes')]
    public function __invoke(VatNumber $vatNumber): JsonResponse
    {
        return new JsonResponse([
            'vatNumber' => $vatNumber->value,
            'orders' => array_map(OrderSummaryView::of(...), $this->orders->findByBuyerVatNumber($vatNumber)),
        ]);
    }
}
