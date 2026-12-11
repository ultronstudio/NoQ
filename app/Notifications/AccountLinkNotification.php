<?php

namespace App\Notifications;

use App\Enums\AccountLinkPurpose;
use App\Support\Czech;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * Invitation and password e-mails. Deliberately not queueable: the URL holds
 * the only copy of the token.
 */
final class AccountLinkNotification extends Notification
{
    public function __construct(
        public readonly AccountLinkPurpose $purpose,
        #[SensitiveParameter]
        public readonly string $url,
        public readonly bool $forced = false,
        public readonly ?string $organizationName = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $minutes = $this->purpose->lifetimeInMinutes();
        $validity = $minutes % 60 === 0
            ? Czech::count(intdiv($minutes, 60), 'hodinu', 'hodiny', 'hodin')
            : Czech::count($minutes, 'minutu', 'minuty', 'minut');

        [$subject, $intro, $action] = match (true) {
            $this->purpose === AccountLinkPurpose::Invitation => [
                'Pozvánka do NoQ',
                ($this->organizationName === null ? 'Správce vám vytvořil účet' : "Organizace {$this->organizationName} vám vytvořila účet")
                    .' v systému NoQ. Aktivujete ho nastavením vlastního hesla.',
                'Nastavit heslo',
            ],
            $this->forced => [
                'Nastavte si nové heslo do NoQ',
                'Správce zrušil platnost vašeho hesla a odhlásil vás. Pro další přihlášení si nastavte nové.',
                'Nastavit nové heslo',
            ],
            default => [
                'Obnova hesla do NoQ',
                'Někdo (nejspíš vy) požádal o obnovu hesla k vašemu účtu v NoQ. Pokud jste to nebyli vy, e-mail ignorujte, heslo se nezmění.',
                'Nastavit nové heslo',
            ],
        };

        $data = [
            'subject' => $subject,
            'name' => $notifiable->name ?? '',
            'intro' => $intro,
            'action' => $action,
            'url' => $this->url,
            'validity' => $validity,
        ];

        return (new MailMessage)
            ->subject($subject)
            ->view(['emails.account.link', 'emails.account.link-text'], $data);
    }
}
