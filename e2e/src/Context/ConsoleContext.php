<?php

declare(strict_types=1);

namespace App\E2e\Context;

use App\E2e\Client\DockerClient;
use App\E2e\Client\ExecResult;
use Behat\Behat\Context\Context;
use Behat\Step\When;
use Webmozart\Assert\Assert;

final class ConsoleContext implements Context
{
    // Symfony\Component\Console\Command\Command::SUCCESS / FAILURE: the e2e image has no app code to import them from.
    private const int EXIT_SUCCESS = 0;

    private const int EXIT_FAILURE = 1;

    private const string FAILED_ON_DEMAND = 'Closing the day failed on demand';

    // Created on first use: other scenarios do not need the docker socket.
    private ?DockerClient $docker = null;

    #[When('billing closes the day')]
    public function billingClosesTheDay(): void
    {
        $result = $this->closeDay([]);
        Assert::same($result->exitCode, self::EXIT_SUCCESS, 'app:billing:close-day failed: ' . $result->describe());
    }

    #[When('billing fails to close the day')]
    public function billingFailsToCloseTheDay(): void
    {
        $result = $this->closeDay(['--fail']);
        Assert::same($result->exitCode, self::EXIT_FAILURE, 'app:billing:close-day --fail did not exit with Command::FAILURE: ' . $result->describe());
        // Exit code 1 is also what the docker CLI returns on its own errors.
        Assert::contains($result->output . $result->errorOutput, self::FAILED_ON_DEMAND, 'app:billing:close-day --fail did not run: ' . $result->describe());
    }

    /**
     * docker exec without -t: standard input is not a terminal, so the run is measured like one from cron.
     *
     * @param list<non-empty-string> $options
     */
    private function closeDay(array $options): ExecResult
    {
        $this->docker ??= new DockerClient();

        return $this->docker->execResult('billing-scheduler', ['php', 'bin/console', 'app:billing:close-day', ...$options]);
    }
}
