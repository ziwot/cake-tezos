<?php
declare(strict_types=1);

namespace CakeTezos\Service;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Creates and consumes single-use SIWT/signature challenges.
 */
class ChallengeService
{
    /**
     * @var string
     */
    public const CACHE_PREFIX = 'cake_tezos_challenge_';

    /**
     * @param string|null $cacheConfig Cache configuration name.
     * @param int|null $ttl Challenge lifetime in seconds.
     */
    public function __construct(
        protected ?string $cacheConfig = null,
        protected ?int $ttl = null,
    ) {
    }

    /**
     * Create and store a new single-use challenge.
     *
     * @param array<string, mixed> $context Context bound to the challenge.
     * @return array{nonce: string, issuedAt: string, expirationTime: string, context: array<string, mixed>}
     */
    public function create(array $context = []): array
    {
        $nonce = bin2hex(random_bytes(16));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expires = $now->modify('+' . $this->ttl() . ' seconds');
        if ($expires === false) {
            $expires = $now;
        }

        $challenge = [
            'nonce' => $nonce,
            'issuedAt' => $now->format(DATE_ATOM),
            'expirationTime' => $expires->format(DATE_ATOM),
            'context' => $context,
        ];

        Cache::pool($this->cacheConfig())->set($this->cacheKey($nonce), $challenge, $this->ttl());

        return $challenge;
    }

    /**
     * Consume a challenge once and validate its bound context.
     *
     * @param string $nonce Challenge nonce.
     * @param array<string, mixed> $expectedContext Expected context values.
     * @return array{nonce: string, issuedAt: string, expirationTime: string, context: array<string, mixed>}|null
     */
    public function consume(string $nonce, array $expectedContext = []): ?array
    {
        if ($nonce === '') {
            return null;
        }

        $pool = Cache::pool($this->cacheConfig());
        $cacheKey = $this->cacheKey($nonce);
        $challenge = $pool->get($cacheKey);
        if (!is_array($challenge)) {
            return null;
        }

        // Acquire a short-lived claim before removing the challenge so two
        // concurrent requests cannot both consume the same nonce on backends
        // with atomic add implementations.
        if (!$pool->add($cacheKey . '_lock', true)) {
            return null;
        }

        // Only the request that actually removes the cache entry may use it.
        if (!$pool->delete($cacheKey)) {
            return null;
        }

        if (
            !isset(
                $challenge['nonce'],
                $challenge['issuedAt'],
                $challenge['expirationTime'],
                $challenge['context'],
            )
            || !is_string($challenge['nonce'])
            || !is_string($challenge['issuedAt'])
            || !is_string($challenge['expirationTime'])
            || !is_array($challenge['context'])
        ) {
            return null;
        }

        try {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $issuedAt = new DateTimeImmutable($challenge['issuedAt']);
            $expiresAt = new DateTimeImmutable($challenge['expirationTime']);
        } catch (Exception) {
            return null;
        }
        if ($expiresAt <= $now || $issuedAt > $now) {
            return null;
        }

        foreach ($expectedContext as $name => $expected) {
            if (($challenge['context'][$name] ?? null) !== $expected) {
                return null;
            }
        }

        /** @var array<string, mixed> $context */
        $context = $challenge['context'];

        return [
            'nonce' => $challenge['nonce'],
            'issuedAt' => $challenge['issuedAt'],
            'expirationTime' => $challenge['expirationTime'],
            'context' => $context,
        ];
    }

    /**
     * @param string $nonce Challenge nonce.
     * @return string
     */
    protected function cacheKey(string $nonce): string
    {
        return static::CACHE_PREFIX . hash('sha256', $nonce);
    }

    /**
     * @return string
     */
    protected function cacheConfig(): string
    {
        return $this->cacheConfig
            ?? (string)(Configure::read('CakeTezos.siwt.challenge.cache') ?? 'default');
    }

    /**
     * @return int
     */
    protected function ttl(): int
    {
        return $this->ttl
            ?? (int)(Configure::read('CakeTezos.siwt.challenge.ttl') ?? 300);
    }
}
