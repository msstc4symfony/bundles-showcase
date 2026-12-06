<?php

declare(strict_types=1);

namespace App\Search;

use App\Entity\Order;
use App\Entity\OrderItem;
use Closure;
use DateTimeInterface;
use Elastica\Document;
use Elastica\Index;
use Msstc4Symfony\SloBundle\Application\Port\OperationHandleInterface;
use Msstc4Symfony\SloBundle\Application\Port\OperationMonitorInterface;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

final readonly class ElasticaOrderIndex implements OrderIndex
{
    private const string OPERATION = 'orders.search_index';

    public function __construct(
        #[Autowire(service: 'fos_elastica.index.orders')]
        private Index $index,
        private OperationMonitorInterface $operations,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function add(Order $order): void
    {
        $operation = $this->monitoring(fn (): OperationHandleInterface => $this->operations->start(self::OPERATION));
        try {
            $this->index->addDocument(new Document($order->id(), self::document($order)));
            $this->monitoring(static fn () => $operation?->succeed());
        } catch (Throwable $exception) {
            $this->monitoring(static fn () => $operation?->fail($exception));
            // The order is already committed: nothing may turn its 201 into an error.
            $this->logger->error('Order {orderId} was not indexed: {reason}', [
                'orderId' => $order->id(),
                'reason' => $exception->getMessage(),
                'exception' => $exception,
            ]);
        } finally {
            $this->monitoring(static fn () => $operation?->end());
        }
    }

    /**
     * Value objects in their canonical form. Personal data (e-mail, contact name, electronic address), the IBAN and the Russian account stay out of the index;
     * a card and the postal address are only ever masked.
     *
     * @return array{id: string, status: string, amount: int, currency: string, invoiceTypeCode: string, createdAt: string, buyerCountry: string|null, buyerVatNumber: string|null, buyerAddress: string|null, items: list<array{gtin: string|null, isbn: string|null, quantity: int}>, paymentMethod: 'bank_account'|'ru_bank_account'|'card'|'usdt'|null, maskedCard: string|null}
     */
    public static function document(Order $order): array
    {
        $buyer = $order->buyer();
        $payment = $order->payment();

        return [
            'id' => $order->id(),
            'status' => $order->status()->value,
            'amount' => $order->amount(),
            'currency' => $order->currency()->value,
            'invoiceTypeCode' => $order->invoiceTypeCode()->value,
            'createdAt' => $order->createdAt()->format(DateTimeInterface::ATOM),
            'buyerCountry' => $buyer?->country?->value,
            'buyerVatNumber' => $buyer?->vatNumber?->value,
            'buyerAddress' => $buyer?->address?->masked(),
            'items' => array_map(
                static fn (OrderItem $item): array => ['gtin' => $item->gtin()?->value, 'isbn' => $item->isbn()?->value, 'quantity' => $item->quantity()],
                $order->items(),
            ),
            'paymentMethod' => $payment?->method(),
            'maskedCard' => $payment?->maskedCard,
        ];
    }

    /**
     * The monitor is fail-open by contract; this keeps add() from throwing even if an implementation is not.
     *
     * @template T of mixed
     *
     * @param Closure(): T $call
     *
     * @return T|null
     */
    private function monitoring(Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $exception) {
            $this->logger->warning('SLO operation {operation} could not be recorded: {reason}', [
                'operation' => self::OPERATION,
                'reason' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return null;
        }
    }
}
