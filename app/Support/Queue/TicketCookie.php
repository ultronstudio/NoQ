<?php

namespace App\Support\Queue;

use Illuminate\Support\Facades\Cookie;

/**
 * The visitor's ticket cookie for one queue. Encryption, path, domain,
 * Secure and SameSite follow the application's cookie configuration; it is
 * always httpOnly.
 */
final class TicketCookie
{
    public function __construct(private readonly int $virtualQueueId) {}

    public function name(): string
    {
        return 'noq_ticket_'.$this->virtualQueueId;
    }

    public function read(): ?string
    {
        // A value queued earlier in this request wins over what the browser sent.
        $value = Cookie::queued($this->name())?->getValue() ?? request()->cookie($this->name());

        return is_string($value) && TrackingToken::isWellFormed($value) ? $value : null;
    }

    public function write(string $token): void
    {
        Cookie::queue(Cookie::make(
            name: $this->name(),
            value: $token,
            minutes: config()->integer('noq.ticket_cookie_minutes'),
            httpOnly: true,
        ));
    }
}
