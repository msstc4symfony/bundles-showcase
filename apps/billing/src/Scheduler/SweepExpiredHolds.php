<?php

declare(strict_types=1);

namespace App\Scheduler;

use Msstc4Symfony\SloBundle\Application\Attribute\ScheduledTask;

/**
 * Showcase task of the hand-built schedule "billing_sweeps": billing keeps no holds, so there is nothing to sweep.
 */
#[ScheduledTask]
final readonly class SweepExpiredHolds
{
}
