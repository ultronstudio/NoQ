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
    case OrganizationCreated = 'organization_created';
    case OrganizationUpdated = 'organization_updated';
    case OrganizationActivated = 'organization_activated';
    case OrganizationSuspended = 'organization_suspended';
    case OrganizationArchived = 'organization_archived';
    case MemberAdded = 'member_added';
    case MemberRoleChanged = 'member_role_changed';
    case MemberRemoved = 'member_removed';
    case SupportAccessStarted = 'support_access_started';
    case SupportAccessEnded = 'support_access_ended';
    case SuperAdminGranted = 'super_admin_granted';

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
            self::OrganizationCreated => 'Založení organizace',
            self::OrganizationUpdated => 'Úprava organizace',
            self::OrganizationActivated => 'Aktivace organizace',
            self::OrganizationSuspended => 'Pozastavení organizace',
            self::OrganizationArchived => 'Archivace organizace',
            self::MemberAdded => 'Přidání člena',
            self::MemberRoleChanged => 'Změna role člena',
            self::MemberRemoved => 'Odebrání člena',
            self::SupportAccessStarted => 'Vstup správce platformy',
            self::SupportAccessEnded => 'Odchod správce platformy',
            self::SuperAdminGranted => 'Přidělení superadmina',
        };
    }
}
