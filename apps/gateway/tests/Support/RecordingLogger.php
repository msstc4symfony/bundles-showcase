<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Override;
use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /**
     * @param array<array-key, mixed> $context
     */
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => is_string($level) ? $level : 'unknown', 'message' => (string) $message, 'context' => $context];
    }

    public function has(string $level, string $message): bool
    {
        return array_filter(
            $this->records,
            static fn (array $record): bool => $record['level'] === $level && $record['message'] === $message,
        ) !== [];
    }
}
