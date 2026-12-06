<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use Msstc4Symfony\LogicBundle\Application\Logging\Builder\OutputBuilderInterface;

final readonly class OutputLogBuilder implements OutputBuilderInterface
{
    /**
     * A postal address is personal data: the log carries its masked form only.
     *
     * @return array{}|array{order_id: string, status: string, amount: int, buyer_address?: string}
     */
    public function build(OutputInterface $output): array
    {
        if (!$output instanceof Output) {
            return [];
        }

        $order = $output->order;
        $context = ['order_id' => $order->id, 'status' => $order->status, 'amount' => $order->amount];
        $maskedAddress = $order->buyer['maskedAddress'] ?? null;

        return $maskedAddress === null ? $context : $context + ['buyer_address' => $maskedAddress];
    }

    public function supports(OutputInterface $output): bool
    {
        return $output instanceof Output;
    }
}
