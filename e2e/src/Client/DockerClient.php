<?php

declare(strict_types=1);

namespace App\E2e\Client;

use Symfony\Component\Process\Process;
use Webmozart\Assert\Assert;

/**
 * Stops, starts and runs commands in compose services through the docker socket. The e2e image has the docker
 * CLI but no compose plugin, so containers are found by their compose labels.
 */
final readonly class DockerClient
{
    public function __construct(private ?string $project = null)
    {
    }

    /**
     * @param non-empty-string $service
     */
    public function stop(string $service): void
    {
        $this->docker(['stop', ...$this->containers($service)]);
    }

    /**
     * @param non-empty-string $service
     */
    public function start(string $service): void
    {
        $this->docker(['start', ...$this->containers($service)]);
    }

    /**
     * @param non-empty-string $service
     * @param non-empty-list<string> $command
     *
     * @return string the command's standard output
     */
    public function exec(string $service, array $command): string
    {
        return $this->docker($this->execArguments($service, $command));
    }

    /**
     * Unlike exec(), a non-zero exit of the command is a result, not an error.
     *
     * @param non-empty-string $service
     * @param non-empty-list<string> $command
     */
    public function execResult(string $service, array $command): ExecResult
    {
        $process = new Process(['docker', ...$this->execArguments($service, $command)]);
        $exitCode = $process->run();
        Assert::range($exitCode, 0, 255);

        return new ExecResult($exitCode, $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * @param non-empty-string $service
     * @param non-empty-list<string> $command
     *
     * @return non-empty-list<string>
     */
    private function execArguments(string $service, array $command): array
    {
        $containers = $this->containers($service);
        Assert::count($containers, 1, sprintf('Compose service "%s" has %d containers, exec needs exactly one.', $service, \count($containers)));

        return ['exec', $containers[0], ...$command];
    }

    /**
     * @param non-empty-string $service
     *
     * @return non-empty-list<string>
     */
    private function containers(string $service): array
    {
        $ids = array_values(array_filter(explode("\n", $this->docker([
            'ps', '--all', '--quiet',
            '--filter', 'label=com.docker.compose.project=' . $this->project(),
            '--filter', 'label=com.docker.compose.service=' . $service,
        ]))));
        Assert::notEmpty($ids, sprintf('No container for compose service "%s".', $service));

        return $ids;
    }

    /**
     * @return non-empty-string
     */
    private function project(): string
    {
        $project = $this->project ?? getenv('COMPOSE_PROJECT_NAME');
        Assert::stringNotEmpty($project, 'COMPOSE_PROJECT_NAME is not set; it is required to stop, start or exec in compose services.');

        return $project;
    }

    /**
     * @param list<string> $arguments
     */
    private function docker(array $arguments): string
    {
        $process = new Process(['docker', ...$arguments]);
        $process->mustRun();

        return $process->getOutput();
    }
}
