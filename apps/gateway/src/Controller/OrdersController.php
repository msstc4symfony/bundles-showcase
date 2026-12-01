<?php

declare(strict_types=1);

namespace App\Controller;

use App\Idempotency\IdempotencyInProgress;
use App\Idempotency\IdempotencyKeyReused;
use App\Idempotency\IdempotencyStore;
use App\Idempotency\IdempotencyUnavailable;
use App\Orders\OrdersClient;
use App\Orders\OrdersResponse;
use App\Orders\OrdersUnavailable;
use Closure;
use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\IgnoreMonitoring;
use Msstc4Symfony\SloBundle\Application\Attribute\Latency;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Msstc4Symfony\SloBundle\Domain\Enum\StrategyPreference;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[AsController]
final readonly class OrdersController
{
    private const string VAT_NUMBER = '[A-Za-z]{2}[A-Za-z0-9 .\-]{2,30}';

    public function __construct(
        private OrdersClient $orders,
        private IdempotencyStore $idempotency,
    ) {
    }

    #[Route('/orders', name: 'gateway_create_order', methods: ['POST'])]
    #[Slo(
        name: 'gateway.create_order',
        objectives: [new Availability(99.5), new Latency('200ms', 99.0)],
        strategy: StrategyPreference::Dedicated,
    )]
    public function create(Request $request): Response
    {
        $payload = $request->getContent();
        $key = $request->headers->get('Idempotency-Key', '');

        return $this->mirror(fn (): OrdersResponse => $key === ''
            ? $this->orders->create($payload)
            : OrdersResponse::fromJson($this->idempotency->remember(
                $key,
                $payload,
                fn (): string => $this->orders->create($payload)->toJson(),
            )));
    }

    #[Route('/orders/{id}', name: 'gateway_show_order', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[IgnoreMonitoring(reason: 'Read-through proxy of orders; the showcase declares SLOs on writes')]
    public function show(string $id): Response
    {
        return $this->mirror(fn (): OrdersResponse => $this->orders->show($id));
    }

    /**
     * The requirement is the shape of an EU VAT number as orders accepts it (two letters, then letters, digits and the
     * separators it strips); it keeps dot segments such as ".." from turning the upstream path into another route.
     */
    #[Route('/orders/by-vat/{vatNumber}', name: 'gateway_orders_by_vat_number', requirements: ['vatNumber' => self::VAT_NUMBER], methods: ['GET'])]
    #[IgnoreMonitoring(reason: 'Read-through proxy of orders; the showcase declares SLOs on writes')]
    public function byVatNumber(string $vatNumber): Response
    {
        return $this->mirror(fn (): OrdersResponse => $this->orders->byVatNumber($vatNumber));
    }

    /**
     * @param Closure(): OrdersResponse $call
     */
    private function mirror(Closure $call): Response
    {
        try {
            $answer = $call();
        } catch (OrdersUnavailable) {
            return new JsonResponse(['error' => 'orders_unavailable'], Response::HTTP_BAD_GATEWAY);
        } catch (IdempotencyInProgress) {
            return new JsonResponse(['error' => 'idempotency_in_progress'], Response::HTTP_CONFLICT);
        } catch (IdempotencyKeyReused) {
            return new JsonResponse(['error' => 'idempotency_key_reused'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (IdempotencyUnavailable) {
            return new JsonResponse(['error' => 'idempotency_unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new Response($answer->body, $answer->status, ['Content-Type' => 'application/json']);
    }
}
