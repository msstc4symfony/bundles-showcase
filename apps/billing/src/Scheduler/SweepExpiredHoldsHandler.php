<?php

declare(strict_types=1);

namespace App\Scheduler;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SweepExpiredHoldsHandler
{
    // A hand-built schedule cannot be read at compile time, so stoppedAfter is declared, not derived from the period.
    #[Slo(name: 'billing.sweep_expired_holds', objectives: [new Availability(99)], deadline: '10s', stoppedAfter: '5m')]
    public function __invoke(SweepExpiredHolds $message): void
    {
    }
}
