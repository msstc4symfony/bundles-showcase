<?php

declare(strict_types=1);

namespace App\E2e\Client;

final readonly class ExecResult
{
    /**
     * @param int<0, 255> $exitCode
     */
    public function __construct(
        public int $exitCode,
        public string $output,
        public string $errorOutput,
    ) {
    }

    public function describe(): string
    {
        return sprintf("exit code %d\nstdout:\n%s\nstderr:\n%s", $this->exitCode, $this->output, $this->errorOutput);
    }
}
