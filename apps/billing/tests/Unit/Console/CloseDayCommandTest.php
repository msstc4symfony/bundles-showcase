<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Console\CloseDayCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CloseDayCommandTest extends TestCase
{
    /**
     * @param array<string, bool> $input
     * @param Command::SUCCESS|Command::FAILURE $exitCode
     * @param non-empty-string $message
     */
    #[DataProvider('runs')]
    public function testARunEndsWithItsExitCodeAndMessage(array $input, int $exitCode, string $message): void
    {
        $tester = new CommandTester(new Command(null, new CloseDayCommand()));

        self::assertSame($exitCode, $tester->execute($input));
        self::assertStringContainsString($message, $tester->getDisplay());
    }

    /**
     * @return iterable<non-empty-string, array{array<string, bool>, Command::SUCCESS|Command::FAILURE, non-empty-string}>
     */
    public static function runs(): iterable
    {
        yield 'success' => [[], Command::SUCCESS, 'The billing day is closed.'];
        yield 'failure with --fail' => [['--fail' => true], Command::FAILURE, 'Closing the day failed on demand'];
    }
}
