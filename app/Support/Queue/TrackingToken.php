<?php

namespace App\Support\Queue;

/**
 * A cryptographically random token used to let an anonymous visitor look up
 * their own QueueEntry later, without being a Laravel User.
 *
 * Only the SHA-256 hash is ever persisted (queue_entries.tracking_token_hash).
 * The raw value lives only in the visitor's encrypted, httpOnly cookie and
 * must never be stored in the database or sent to client-side code.
 */
final readonly class TrackingToken
{
    private function __construct(
        public string $raw,
        public string $hash,
    ) {}

    /**
     * Generate a new token with 256 bits of entropy from the OS CSPRNG.
     */
    public static function generate(): self
    {
        return self::fromRaw(bin2hex(random_bytes(32)));
    }

    public static function fromRaw(string $raw): self
    {
        return new self($raw, self::hash($raw));
    }

    public static function isWellFormed(mixed $raw): bool
    {
        return is_string($raw) && preg_match('/^[0-9a-f]{64}$/D', $raw) === 1;
    }

    /**
     * The token a visitor moves on to once this one has been used up by a
     * finished ticket. Deterministic, so that two simultaneous requests
     * carrying the same old cookie arrive at the same new token and cannot
     * create two tickets; keyed with the app key, so it cannot be predicted.
     */
    public function successor(): self
    {
        return self::fromRaw(hash_hmac('sha256', $this->raw, config()->string('app.key')));
    }

    /**
     * Hash a raw token the same way as at generation time, for lookups.
     */
    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
