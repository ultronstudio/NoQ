<?php

namespace App\Actions\Users;

use App\Enums\AccountMailStatus;

/**
 * The outcome of sending a one-time link. The URL is present only when it has
 * to be handed over in person; it is never stored.
 */
final readonly class AccountLinkDelivery
{
    public function __construct(
        public AccountMailStatus $status,
        public ?string $url = null,
    ) {}
}
