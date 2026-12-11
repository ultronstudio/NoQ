<?php

namespace App\Support\Mail;

use App\Enums\Instance;

/**
 * Whether account e-mails can really be delivered. They carry one-time links,
 * so outside local development a transport that writes messages to a log (or
 * silently drops them) is never used.
 */
final class MailDelivery
{
    public static function available(): bool
    {
        $instance = Instance::current();

        if ($instance === Instance::Local) {
            return true;
        }

        return $instance !== Instance::Demo && ! self::isUnsafe((string) config('mail.default'));
    }

    /**
     * @param  list<string>  $seen
     */
    private static function isUnsafe(string $mailer, array $seen = []): bool
    {
        if (in_array($mailer, $seen, true)) {
            return true;
        }

        $transport = config("mail.mailers.{$mailer}.transport");

        if (in_array($transport, [null, 'log', 'array'], true)) {
            return true;
        }

        // "failover" would quietly fall back to the log when SMTP is down.
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            foreach ((array) config("mail.mailers.{$mailer}.mailers") as $inner) {
                if (self::isUnsafe((string) $inner, [...$seen, $mailer])) {
                    return true;
                }
            }
        }

        return false;
    }
}
