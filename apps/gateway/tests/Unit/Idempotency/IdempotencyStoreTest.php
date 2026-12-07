<?php

declare(strict_types=1);

namespace App\Tests\Unit\Idempotency;

use App\Idempotency\IdempotencyInProgress;
use App\Idempotency\IdempotencyKeyReused;
use App\Idempotency\IdempotencyStore;
use App\Idempotency\IdempotencyUnavailable;
use App\Tests\Support\FailingSaveCache;
use App\Tests\Support\RecordingLogger;
use Closure;
use ErrorException;
use Exception;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use TypeError;

final class IdempotencyStoreTest extends TestCase
{
    private const string FINGERPRINT_KEY = 'unit-test-fingerprint-key-of-32-characters';

    private int $creations = 0;

    public function testFirstWriterWinsAndLaterCallsGetItsValue(): void
    {
        $store = $this->store();

        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-1')));
        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-duplicate')));
        self::assertSame('order-2', $store->remember('key-b', 'body-1', $this->create('order-2')));
        self::assertSame(2, $this->creations);
    }

    public function testReusingAKeyForADifferentRequestIsRejectedWithoutCreating(): void
    {
        $store = $this->store();
        $store->remember('key-a', 'body-1', $this->create('order-1'));

        $this->expectException(IdempotencyKeyReused::class);

        try {
            $store->remember('key-a', 'body-2', $this->create('order-2'));
        } finally {
            self::assertSame(1, $this->creations);
        }
    }

    public function testAFailedCreationIsNotRememberedSoTheKeyCanBeRetried(): void
    {
        $store = $this->store();

        try {
            $store->remember('key-a', 'body-1', static fn (): string => throw new RuntimeException('upstream down'));
            self::fail('The creation failure must propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('upstream down', $exception->getMessage());
        }

        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-1')));
    }

    public function testProgrammingErrorsAreNotReportedAsUnavailability(): void
    {
        $this->expectException(TypeError::class);

        $this->store()->remember('key-a', 'body-1', static fn (): string => throw new TypeError('bug'));
    }

    public function testAnUnreachableLockStoreMakesIdempotencyUnavailable(): void
    {
        $this->assertUnavailable(new IdempotencyStore(new ArrayAdapter(), new LockFactory($this->lockStore(saveFailure: new LockStorageException('Connection refused'))), new NullLogger(), self::FINGERPRINT_KEY));
    }

    public function testAnIoWarningFromTheLockStoreMakesIdempotencyUnavailable(): void
    {
        // phpredis reports an unresolvable host as a warning, which the error handler turns into ErrorException.
        $this->assertUnavailable(new IdempotencyStore(new ArrayAdapter(), new LockFactory($this->lockStore(saveFailure: new ErrorException('getaddrinfo for redis failed'))), new NullLogger(), self::FINGERPRINT_KEY));
    }

    public function testACacheThatCannotSaveMakesIdempotencyUnavailableBeforeCreating(): void
    {
        $this->assertUnavailable(new IdempotencyStore(new FailingSaveCache(1), new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY));
    }

    public function testWhenTheAnswerCannotBeRememberedItIsStillReturnedAndRepeatsWaitInsteadOfCreatingAgain(): void
    {
        $logger = new RecordingLogger();
        $store = new IdempotencyStore(new FailingSaveCache(2), new LockFactory(new InMemoryStore()), $logger, self::FINGERPRINT_KEY);

        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-1')));
        self::assertTrue($logger->has('warning', 'Could not remember an idempotent response'));

        $this->expectException(IdempotencyInProgress::class);

        try {
            $store->remember('key-a', 'body-1', $this->create('order-duplicate'));
        } finally {
            self::assertSame(1, $this->creations);
        }
    }

    public function testAnUnfinishedRequestWithAnotherBodyIsAReusedKey(): void
    {
        $store = new IdempotencyStore(new FailingSaveCache(2), new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);
        $store->remember('key-a', 'body-1', $this->create('order-1'));

        $this->expectException(IdempotencyKeyReused::class);

        try {
            $store->remember('key-a', 'body-2', $this->create('order-2'));
        } finally {
            self::assertSame(1, $this->creations);
        }
    }

    public function testAFailingLockReleaseDoesNotHideTheResultAndIsLogged(): void
    {
        $logger = new RecordingLogger();
        $store = new IdempotencyStore(new ArrayAdapter(), new LockFactory($this->lockStore(failOnDelete: true)), $logger, self::FINGERPRINT_KEY);

        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-1')));
        self::assertTrue($logger->has('warning', 'Could not release the idempotency lock'));
    }

    public function testThePendingMarkerExpiresSoonAndTheAnswerAfterADay(): void
    {
        $cache = new class extends ArrayAdapter {
            /** @var list<int> lifetimes in seconds, in save order */
            public array $lifetimes = [];

            #[Override]
            public function save(CacheItemInterface $item): bool
            {
                $expiry = new ReflectionProperty($item, 'expiry')->getValue($item);
                $this->lifetimes[] = is_numeric($expiry) ? (int) round((float) $expiry - microtime(true)) : 0;

                return parent::save($item);
            }
        };

        new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY)->remember('key-a', 'body-1', $this->create('order-1'));

        self::assertSame([60, 86400], $cache->lifetimes);
    }

    public function testStoresOnlyKeyedFingerprintsOfTheKeyAndTheBody(): void
    {
        $cache = new ArrayAdapter();
        $body = '{"amount":5000,"payment":{"cardNumber":"4111111111111111"}}';
        new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY)
            ->remember('key-a', $body, $this->create('{"payment":{"maskedCard":"411111******1111"}}'))
        ;

        $stored = json_encode($cache->getValues(), JSON_THROW_ON_ERROR) . implode(',', array_keys($cache->getValues()));
        self::assertStringNotContainsString('4111111111111111', $stored);
        self::assertStringNotContainsString(hash('sha256', $body), $stored);
        self::assertStringNotContainsString(hash('sha256', 'key-a'), $stored);
        self::assertStringContainsString(hash_hmac('sha256', $body, self::FINGERPRINT_KEY), $stored);
        self::assertStringContainsString('idempotency_v4_' . hash_hmac('sha256', 'key-a', self::FINGERPRINT_KEY), $stored);
    }

    public function testRefusesAShortFingerprintKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IdempotencyStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new NullLogger(), 'too-short');
    }

    public function testAnUnreadableEntryIsTreatedAsMissing(): void
    {
        $cache = new ArrayAdapter();
        $store = new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);
        $store->remember('key-a', 'body-1', $this->create('order-1'));
        foreach (array_keys($cache->getValues()) as $id) {
            $cache->save($cache->getItem($id)->set('not json'));
        }

        self::assertSame('order-again', $store->remember('key-a', 'body-1', $this->create('order-again')));
    }

    public function testTheAnswerIsStoredEncryptedAndAReplayGetsTheIdenticalBody(): void
    {
        $cache = new ArrayAdapter();
        $store = new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);
        $answer = '{"buyer":{"email":"buyer@example.com","address":{"lines":["Musterstraße 1"],"locality":"Musterstadt","postalCode":"12345"}}}';

        self::assertSame($answer, $store->remember('key-a', 'body-1', $this->create($answer)));
        self::assertSame($answer, $store->remember('key-a', 'body-1', $this->create('order-duplicate')));
        self::assertSame(1, $this->creations);

        $stored = json_encode($cache->getValues(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['buyer@example.com', 'Musterstraße', 'Musterstadt', '12345', 'buyer', 'address'] as $clear) {
            self::assertStringNotContainsString($clear, $stored);
        }
    }

    public function testAnotherIdempotencyKeyCannotDecryptTheAnswer(): void
    {
        $cache = new ArrayAdapter();
        $store = new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);
        $store->remember('key-a', 'body-1', $this->create('order-1'));

        $values = $cache->getValues();
        self::assertCount(1, $values);
        $copied = $cache->getItem('idempotency_v4_' . hash_hmac('sha256', 'key-b', self::FINGERPRINT_KEY));
        $cache->save($copied->set($cache->getItem((string) array_key_first($values))->get()));

        $this->assertUnavailableWithoutCreating($store, 'key-b');
    }

    /**
     * The first request already reached orders: an answer that does not decrypt is an error, never a reason to create
     * the order again.
     */
    public function testATamperedAnswerIsUnavailableAndNotCreatedAgain(): void
    {
        $cache = new ArrayAdapter();
        $logger = new RecordingLogger();
        $store = new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), $logger, self::FINGERPRINT_KEY);
        $store->remember('key-a', 'body-1', $this->create('order-1'));
        foreach (array_keys($cache->getValues()) as $id) {
            $item = $cache->getItem($id);
            $stored = $item->get();
            self::assertIsString($stored);
            $entry = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($entry);
            self::assertIsString($entry['value'] ?? null);
            $raw = base64_decode($entry['value'], true);
            self::assertIsString($raw);
            $entry['value'] = base64_encode(substr($raw, 0, -1) . \chr(\ord(substr($raw, -1)) ^ 1));
            $cache->save($item->set(json_encode($entry, JSON_THROW_ON_ERROR)));
        }

        $this->assertUnavailableWithoutCreating($store, 'key-a');
        $errors = array_values(array_filter($logger->records, static fn (array $record): bool => $record['level'] === 'error'));
        self::assertCount(1, $errors);
        self::assertSame('A stored idempotent answer could not be decrypted', $errors[0]['message']);
        // The HMAC-derived entry id only: never the idempotency key, the answer key or the answer.
        self::assertSame(['key_id' => 'idempotency_v4_' . hash_hmac('sha256', 'key-a', self::FINGERPRINT_KEY)], $errors[0]['context']);
    }

    public function testAClearAnswerOfTheV3FormatIsNeverRead(): void
    {
        $cache = new ArrayAdapter();
        $v3 = $cache->getItem('idempotency_v3_' . hash_hmac('sha256', 'key-a', self::FINGERPRINT_KEY));
        $cache->save($v3->set(json_encode(['fingerprint' => hash_hmac('sha256', 'body-1', self::FINGERPRINT_KEY), 'value' => 'clear-answer'], JSON_THROW_ON_ERROR)));
        $store = new IdempotencyStore($cache, new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);

        self::assertSame('order-1', $store->remember('key-a', 'body-1', $this->create('order-1')));
    }

    private function assertUnavailableWithoutCreating(IdempotencyStore $store, string $key): void
    {
        $before = $this->creations;

        try {
            $store->remember($key, 'body-1', $this->create('order-again'));
            self::fail('An undecryptable answer must be reported.');
        } catch (IdempotencyUnavailable) {
            self::assertSame($before, $this->creations);
        }
    }

    private function assertUnavailable(IdempotencyStore $store): void
    {
        try {
            $store->remember('key-a', 'body-1', $this->create('order-1'));
            self::fail('The unavailable storage must be reported.');
        } catch (IdempotencyUnavailable) {
            self::assertSame(0, $this->creations);
        }
    }

    /**
     * @return Closure(): string
     */
    private function create(string $value): Closure
    {
        return function () use ($value): string {
            $this->creations++;

            return $value;
        };
    }

    private function store(): IdempotencyStore
    {
        return new IdempotencyStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new NullLogger(), self::FINGERPRINT_KEY);
    }

    private function lockStore(?Exception $saveFailure = null, bool $failOnDelete = false): PersistingStoreInterface
    {
        return new readonly class($saveFailure, $failOnDelete) implements PersistingStoreInterface {
            public function __construct(
                private ?Exception $saveFailure,
                private bool $failOnDelete,
            ) {
            }

            #[Override]
            public function save(Key $key): void
            {
                if ($this->saveFailure instanceof Exception) {
                    throw $this->saveFailure;
                }
            }

            #[Override]
            public function delete(Key $key): void
            {
                if ($this->failOnDelete) {
                    throw new LockReleasingException('Connection lost');
                }
            }

            // Lock::release() checks exists() after delete(): a held-forever key would fail every release.
            #[Override]
            public function exists(Key $key): bool
            {
                return false;
            }

            #[Override]
            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };
    }
}
