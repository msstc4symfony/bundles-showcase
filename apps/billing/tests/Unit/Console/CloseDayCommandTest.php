<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Console\CloseDayCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CloseDayCommandTest extends TestCase
{
    public function testARunSucceeds(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testARunFailsWithTheFailOption(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--fail' => true]));
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Command(null, new CloseDayCommand()));
    }
}
