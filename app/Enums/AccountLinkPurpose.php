<?php

namespace App\Enums;

/**
 * The two kinds of one-time links that let somebody choose a password. Each
 * has its own password broker, so its own token table and lifetime.
 */
enum AccountLinkPurpose: string
{
    case Invitation = 'invitation';
    case PasswordReset = 'reset';

    public function broker(): string
    {
        return match ($this) {
            self::Invitation => 'invitations',
            self::PasswordReset => 'users',
        };
    }

    /** The route that receives the token from the link. */
    public function openRoute(): string
    {
        return match ($this) {
            self::Invitation => 'invitation.accept',
            self::PasswordReset => 'password.reset',
        };
    }

    /** The token-less page with the form. */
    public function formRoute(): string
    {
        return match ($this) {
            self::Invitation => 'invitation.show',
            self::PasswordReset => 'password.set',
        };
    }

    public function lifetimeInMinutes(): int
    {
        return config()->integer("auth.passwords.{$this->broker()}.expire");
    }
}
