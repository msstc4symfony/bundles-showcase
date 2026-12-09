<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scheduler;

use App\Scheduler\SweepExpiredHolds;
use App\Scheduler\SweepExpiredHoldsHandler;
use PHPUnit\Framework\TestCase;

final class SweepExpiredHoldsHandlerTest extends TestCase
{
    public function testARunSucceeds(): void
    {
        $this->expectNotToPerformAssertions();

        new SweepExpiredHoldsHandler()(new SweepExpiredHolds());
    }
}
