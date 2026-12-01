<?php

declare(strict_types=1);

namespace App\Console;

use Msstc4Symfony\SloBundle\Application\Attribute\Availability;
use Msstc4Symfony\SloBundle\Application\Attribute\Slo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Showcase command for the console-command SLO: a run from cron or `docker exec` without a TTY is measured as the
 * scheduled-task point "command:app:billing:close-day". There is nothing to close; --fail makes the run fail.
 */
#[AsCommand('app:billing:close-day', 'Closes the billing day (showcase: no-op)')]
#[Slo(name: 'billing.close_day', objectives: [new Availability(99)], deadline: '1m')]
final readonly class CloseDayCommand
{
    public function __invoke(SymfonyStyle $io, #[Option('Fail the run, to demonstrate a bad event')] bool $fail = false): int
    {
        if ($fail) {
            $io->error('Closing the day failed on demand (--fail).');

            return Command::FAILURE;
        }

        $io->success('The billing day is closed.');

        return Command::SUCCESS;
    }
}
