<?php

/**
 * Removes the profile fields, all profile data, the active status and the deletion requests of all users when
 * the plugin is deleted.
 *
 * Deactivating the plugin intentionally keeps all data. While it is deactivated, inactive members
 * can log in again.
 */

declare(strict_types=1);

use Orchestra\Members\Deletion\DeletionRequestRepository;
use Orchestra\Members\Profile\BirthDate;
use Orchestra\Members\Profile\ProfileFields;
use Orchestra\Members\Profile\ProfileRepository;

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

$orchestraMembersFields = new ProfileFields();
$orchestraMembersProfiles = new ProfileRepository($orchestraMembersFields);
foreach ($orchestraMembersFields->all() as $orchestraMembersField) {
    $orchestraMembersProfiles->deleteFieldValues($orchestraMembersField);
}
delete_metadata('user', 0, BirthDate::META_KEY, '', true);
delete_metadata('user', 0, ProfileRepository::META_INACTIVE, '', true);
delete_metadata('user', 0, ProfileRepository::META_NO_AUTOMATIC_EMAILS, '', true);
delete_metadata('user', 0, DeletionRequestRepository::META_KEY, '', true);
delete_option(ProfileFields::OPTION);
delete_option(ProfileFields::EARLIER_DEFAULTS_OPTION);
// The field for financial support could be chosen in 0.13 only.
delete_option('orchestra_members_financial_support_field');
