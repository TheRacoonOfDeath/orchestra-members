<?php

declare(strict_types=1);

namespace Orchestra\Members;

use Orchestra\Core\Authorization\CapabilityRegistry;
use Orchestra\Core\Authorization\OwnershipMapper;
use Orchestra\Core\Authorization\Roles;

/**
 * The capabilities owned by orchestra-members. See orchestra-core's docs/capabilities.md.
 */
final class Capabilities
{
    /**
     * See the names of all members. Members do not need the list: they see who takes part in a
     * project on the project page.
     */
    public const DIRECTORY_READ = 'orchestra_members_directory_read';

    /** Meta capability, checked with a user ID: read a member's profile. */
    public const PROFILE_READ = 'orchestra_members_profile_read';
    public const PROFILE_READ_OWN = 'orchestra_members_profile_read_own';
    public const PROFILE_READ_OTHERS = 'orchestra_members_profile_read_others';

    /**
     * See the contact details (name and email address) of active members, without the rest of
     * their profile. Conductors need it to write to someone, e.g. about their part.
     */
    public const CONTACT_READ = 'orchestra_members_contact_read';

    /** Meta capability, checked with a user ID: edit a member's profile. */
    public const PROFILE_EDIT = 'orchestra_members_profile_edit';
    public const PROFILE_EDIT_OWN = 'orchestra_members_profile_edit_own';
    public const PROFILE_EDIT_OTHERS = 'orchestra_members_profile_edit_others';

    /** Set members active or inactive. */
    public const STATUS_EDIT = 'orchestra_members_status_edit';

    /** Add WordPress users to the orchestra. Only administrators choose a role other than Member. */
    public const MEMBER_CREATE = 'orchestra_members_member_create';

    /** Delete members (only that role) without history, e.g. accounts added by mistake. */
    public const MEMBER_DELETE = 'orchestra_members_member_delete';

    /** Request the deletion of an orchestra account, which an administrator confirms. */
    public const MEMBER_DELETE_REQUEST = 'orchestra_members_member_delete_request';

    /** Confirm or reject deletion requests and delete any orchestra account. Administrators only. */
    public const MEMBER_DELETE_ANY = 'orchestra_members_member_delete_any';

    /** Choose the fields of the orchestra profile. Administrators only. */
    public const FIELDS_MANAGE = 'orchestra_members_fields_manage';

    /** Email the global groups (everyone, all members, all conductors, all organizers). */
    public const EMAIL_SEND = 'orchestra_members_email_send';

    /** Email a single member, from their profile. */
    public const EMAIL_MEMBER = 'orchestra_members_email_member';

    /**
     * @internal Hooked to `orchestra_core_register_capabilities`.
     */
    public static function register(CapabilityRegistry $registry): void
    {
        $everyone = [Roles::MEMBER, Roles::CONDUCTOR, Roles::ORGANIZER, Roles::LIBRARIAN];

        $registry
            ->register(self::DIRECTORY_READ, [Roles::CONDUCTOR, Roles::ORGANIZER])
            ->register(self::PROFILE_READ_OWN, $everyone)
            ->register(self::PROFILE_READ_OTHERS, [Roles::ORGANIZER])
            ->register(self::CONTACT_READ, [Roles::CONDUCTOR, Roles::ORGANIZER])
            ->register(self::PROFILE_EDIT_OWN, $everyone)
            ->register(self::PROFILE_EDIT_OTHERS)
            ->register(self::STATUS_EDIT, [Roles::ORGANIZER])
            ->register(self::MEMBER_CREATE, [Roles::CONDUCTOR, Roles::ORGANIZER])
            ->register(self::MEMBER_DELETE, [Roles::ORGANIZER])
            ->register(self::MEMBER_DELETE_REQUEST, [Roles::ORGANIZER])
            ->register(self::MEMBER_DELETE_ANY)
            ->register(self::FIELDS_MANAGE)
            ->register(self::EMAIL_SEND, [Roles::CONDUCTOR, Roles::ORGANIZER])
            ->register(self::EMAIL_MEMBER, [Roles::ORGANIZER])
            ->registerMetaCapability(
                self::PROFILE_READ,
                OwnershipMapper::forUsers(self::PROFILE_READ_OWN, self::PROFILE_READ_OTHERS)
            )
            ->registerMetaCapability(
                self::PROFILE_EDIT,
                OwnershipMapper::forUsers(self::PROFILE_EDIT_OWN, self::PROFILE_EDIT_OTHERS)
            );
    }
}
