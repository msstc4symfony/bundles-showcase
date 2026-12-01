<?php

declare(strict_types=1);

namespace App\Idempotency;

use Closure;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Throwable;
use Webmozart\Assert\Assert;

/**
 * Idempotency key → the outcome of the first request that carried it. The key and the request body are stored only as
 * keyed HMACs: a body can carry a card number, and a plain hash of it next to the masked card in the stored answer
 * would be brute-forced in milliseconds (PCI DSS 4.0 req. 3.5.1.1 asks for keyed hashes).
 */
final readonly class IdempotencyStore
{
    /** v2 entries hold unkeyed fingerprints and are never read again. */
    private const string KEY_PREFIX = 'idempotency_v3_';

    private const int MIN_KEY_LENGTH = 32;

    private const int TTL_SECONDS = 86400;

    private const int PENDING_TTL_SECONDS = 60;

    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private LockFactory $locks,
        private LoggerInterface $logger,
        #[Autowire(env: 'IDEMPOTENCY_FINGERPRINT_KEY')]
        #[SensitiveParameter]
        private string $fingerprintKey,
    ) {
        Assert::minLength($fingerprintKey, self::MIN_KEY_LENGTH, 'IDEMPOTENCY_FINGERPRINT_KEY must have at least %2$s characters.');
    }

    /**
     * A failed $create is not remembered and propagates unchanged: the next request with the key retries it.
     *
     * @phpstan-impure
     *
     * @param Closure(): string $create
     *
     * @throws IdempotencyKeyReused the key already answered a request with another payload
     * @throws IdempotencyInProgress an earlier request with this key has no recorded outcome yet
     * @throws IdempotencyUnavailable the lock or the cache cannot be used, so $create was not called
     */
    public function remember(string $key, string $payload, Closure $create): string
    {
        $id = self::KEY_PREFIX . hash_hmac('sha256', $key, $this->fingerprintKey);
        $fingerprint = hash_hmac('sha256', $payload, $this->fingerprintKey);
        // The cache's own stampede lock is per process; RoadRunner workers need a shared one.
        // Released explicitly below; auto-release would retry a failed release from the destructor, outside any catch.
        $lock = $this->locks->createLock($id, self::LOCK_TTL_SECONDS, autoRelease: false);

        try {
            $lock->acquire(true);
        } catch (LockException $exception) {
            throw new IdempotencyUnavailable('The idempotency lock store is unavailable.', $exception->getCode(), previous: $exception);
        }

        try {
            return $this->rememberLocked($id, $fingerprint, $create);
        } finally {
            try {
                $lock->release();
            } catch (LockException $exception) {
                // The lock expires on its own; the answer must not be lost because of it.
                $this->logger->warning('Could not release the idempotency lock', ['exception' => $exception]);
            }
        }
    }

    /**
     * @param Closure(): string $create
     */
    private function rememberLocked(string $id, string $fingerprint, Closure $create): string
    {
        $item = $this->cache->getItem($id);
        $entry = $item->isHit() ? IdempotencyEntry::fromStored($item->get()) : null;
        if ($entry instanceof IdempotencyEntry) {
            if (!$entry->matches($fingerprint)) {
                throw new IdempotencyKeyReused('The idempotency key was already used for another request.');
            }

            if ($entry->isPending()) {
                throw new IdempotencyInProgress('The outcome of an earlier request with this key is unknown.');
            }

            return $entry->value();
        }

        // Cache adapters swallow storage errors (a failed read looks like a miss), so writing the marker is
        // the only way to learn the store works before the irreversible call. The marker expires soon, so a
        // key whose outcome was lost becomes usable again instead of blocking for a day.
        $item->set(IdempotencyEntry::pending($fingerprint)->toStored())->expiresAfter(self::PENDING_TTL_SECONDS);
        if (!$this->cache->save($item)) {
            throw new IdempotencyUnavailable('The idempotency cache is unavailable.');
        }

        try {
            $value = $create();
        } catch (Throwable $exception) {
            // Upstream answered with a failure or did not answer: a retry is allowed. A timed-out call may
            // still have succeeded upstream; orders has no idempotency of its own (see known-issues).
            $this->cache->deleteItem($id);

            throw $exception;
        }

        $item->set(IdempotencyEntry::completed($fingerprint, $value)->toStored())->expiresAfter(self::TTL_SECONDS);
        if (!$this->cache->save($item)) {
            $this->logger->warning('Could not remember an idempotent response', ['key_id' => $id]);
        }

        return $value;
    }
}
