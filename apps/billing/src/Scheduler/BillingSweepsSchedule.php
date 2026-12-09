<?php

declare(strict_types=1);

namespace App\Scheduler;

use Override;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule('billing_sweeps')]
final readonly class BillingSweepsSchedule implements ScheduleProviderInterface
{
    public const string PERIOD = '20 seconds';

    #[Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::PERIOD, new SweepExpiredHolds()));
    }
}
