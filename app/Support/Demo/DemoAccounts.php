<?php

namespace App\Support\Demo;

/**
 * The public accounts of the demo instance. The .example domain is reserved,
 * so these addresses can never receive mail.
 */
final class DemoAccounts
{
    public const string ORGANIZATION_SLUG = 'demo';

    /**
     * @var array<string, array{email: string, name: string, label: string, description: string, super_admin: bool}>
     */
    public const array ALL = [
        'owner' => [
            'email' => 'vlastnik@demo.noq.example',
            'name' => 'Demo vlastník fronty',
            'label' => 'Vlastník fronty',
            'description' => 'Konfigurace a správa front',
            'super_admin' => false,
        ],
        'supervisor' => [
            'email' => 'vedouci@demo.noq.example',
            'name' => 'Demo vedoucí operátor',
            'label' => 'Vedoucí operátor',
            'description' => 'Řízení provozu a pracovníků',
            'super_admin' => false,
        ],
        'worker' => [
            'email' => 'prepazka@demo.noq.example',
            'name' => 'Demo pracovník přepážky',
            'label' => 'Pracovník přepážky',
            'description' => 'Odbavování návštěvníků',
            'super_admin' => false,
        ],
        'admin' => [
            'email' => 'spravce@demo.noq.example',
            'name' => 'Demo správce',
            'label' => 'Správce (superadmin)',
            'description' => 'Správa platformy a demo organizace',
            'super_admin' => true,
        ],
    ];

    public static function isDemoEmail(string $email): bool
    {
        return in_array(mb_strtolower($email), array_column(self::ALL, 'email'), true);
    }
}
