<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scheduler;

use App\Scheduler\BillingSweepsSchedule;
use App\Scheduler\SweepExpiredHolds;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class BillingSweepsScheduleTest extends TestCase
{
    public function testTheScheduleSweepsExpiredHoldsEveryTwentySeconds(): void
    {
        $recurring = new BillingSweepsSchedule()->getSchedule()->getRecurringMessages();
        self::assertCount(1, $recurring);
        $trigger = $recurring[0]->getTrigger();
        self::assertSame('every ' . BillingSweepsSchedule::PERIOD, (string) $trigger);

        $context = new MessageContext('billing_sweeps', $recurring[0]->getId(), $trigger, new DateTimeImmutable());
        $messages = [...$recurring[0]->getMessages($context)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(SweepExpiredHolds::class, $messages[0]);
    }
}
