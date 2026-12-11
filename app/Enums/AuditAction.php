<?php

namespace App\Enums;

enum AuditAction: string
{
    case RunPaused = 'run_paused';
    case RunClosed = 'run_closed';
    case QueueArchived = 'queue_archived';
    case QueueDeleted = 'queue_deleted';
    case OwnershipTransferred = 'ownership_transferred';
    case ServicePointDeactivated = 'service_point_deactivated';
    case ServicePointArchived = 'service_point_archived';
    case ServicePointDeleted = 'service_point_deleted';
    case RoleRevoked = 'role_revoked';
    case UserDeactivated = 'user_deactivated';
    case UserDeleted = 'user_deleted';
    case SuperAdminRevoked = 'super_admin_revoked';
    case InvitationSent = 'invitation_sent';
    case InvitationLinkHandedOver = 'invitation_link_handed_over';
    case InvitationRevoked = 'invitation_revoked';
    case AccountActivated = 'account_activated';
    case PasswordResetForced = 'password_reset_forced';
    case PasswordResetCompleted = 'password_reset_completed';
    case EmailChanged = 'email_changed';

    public function label(): string
    {
        return match ($this) {
            self::RunPaused => 'Pozastavení fronty',
            self::RunClosed => 'Uzavření běhu',
            self::QueueArchived => 'Archivace fronty',
            self::QueueDeleted => 'Odstranění fronty',
            self::OwnershipTransferred => 'Převod vlastnictví',
            self::ServicePointDeactivated => 'Deaktivace obslužného místa',
            self::ServicePointArchived => 'Archivace obslužného místa',
            self::ServicePointDeleted => 'Odstranění obslužného místa',
            self::RoleRevoked => 'Odebrání role',
            self::UserDeactivated => 'Deaktivace účtu',
            self::UserDeleted => 'Odstranění účtu',
            self::SuperAdminRevoked => 'Odebrání superadmina',
            self::InvitationSent => 'Vydání pozvánky',
            self::InvitationLinkHandedOver => 'Zobrazení odkazu pozvánky',
            self::InvitationRevoked => 'Zneplatnění pozvánky',
            self::AccountActivated => 'Aktivace účtu',
            self::PasswordResetForced => 'Vynucený reset hesla',
            self::PasswordResetCompleted => 'Nastavení nového hesla',
            self::EmailChanged => 'Změna e-mailu',
        };
    }
}
