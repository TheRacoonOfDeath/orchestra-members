# API for other plugins

```php
$members = \Orchestra\Members\Plugin::instance()->members();
```

Check that the plugin is active first, e.g. with `class_exists(\Orchestra\Members\Plugin::class)`
on `plugins_loaded` or later, and declare it in your plugin header:
`Requires Plugins: orchestra-core, orchestra-members`.

Do not read or write the user meta of orchestra-members directly.

## `MembersService`

| Method | Returns |
|--------|---------|
| `isActive(int $userId): bool` | Whether the user is active. Users without a profile are active. |
| `member(int $userId): ?Member` | The member, or null if the user does not exist or has no orchestra role |
| `members(array $roles = [], bool $includeInactive = false): list<Member>` | Members ordered by display name, optionally only with the given roles |
| `activeMemberIds(array $roles = []): list<int>` | IDs of the active members, optionally only with the given roles |
| `profile(int $userId): ?Profile` | The profile including the sensitive data |
| `profileFields(): list<ProfileField>` | The profile fields chosen by the administrators, in display order (since 0.9) |

`Member` has `id`, `displayName`, `email`, `roles` (orchestra roles only), `active`, and since 0.9
`firstName` and `lastName` (`""` if not set).
`Profile` has `userId`, `active` and `values` (field ID => value for every current profile field;
`""` if empty), `value(string $fieldId): string`, and since 0.22 `birthDate` (`Y-m-d`, `""` if not
entered; sensitive like the values). The fields are chosen by the administrators,
so do not rely on a particular field to exist. Checkbox values are `"1"` or `""`, with the field's
default for members who have not answered yet. A choice list's value is one of its choices or,
if it offers "Other" (`ProfileField::$allowsOther`), the member's own answer.
`ProfileField` has `id`, `label` and `type`; `display(string $value)` returns the value as plain
text, e.g. "Yes" or "No" for checkboxes.

Profiles contain sensitive data. Check the meta capability before showing one:

```php
if (current_user_can(\Orchestra\Members\Capabilities::PROFILE_READ, $userId)) { … }
```

## Email filters

With orchestra-email running, orchestra-members hooks `orchestra_email_recipients` (removes
inactive members from every email) and, with orchestra-email 0.10, `orchestra_email_automatic_recipients`
(removes members who turned automatic emails off in their profile). Plugins that send automatic
emails therefore need no check of their own.

## Actions

| Action | Arguments | Fired |
|--------|-----------|-------|
| `orchestra_members_member_activated` | `int $userId` | When a member is reactivated, and when an account is created |
| `orchestra_members_member_deactivated` | `int $userId` | After a member was set inactive |

`orchestra_members_member_activated` also fires for new accounts, because they are active. It
fires for every new user; check the role yourself. A user whose role changes later, e.g. from
subscriber to member, does not trigger it; use `set_user_role` for that.

Example: orchestra-projects creates participation records for members who become available while a
project is open:

```php
add_action('orchestra_members_member_activated', function (int $userId): void { … });
```

## Status hints

Since 0.25, plugins can show a hint next to the status of an active member, e.g. that the member has
not taken part in a project for over a year (orchestra-projects 0.52). It is a "?" in the member
list and on the member's page whose text shows on hover or click (orchestra-core's `Html::hint()`).

| Filter | Arguments | Returns |
|--------|-----------|---------|
| `orchestra_members_status_hints` (`Status\StatusHints::FILTER`) | `array<int, string> $hints, list<int> $userIds` | User ID => hint (plain text, escaped by orchestra-members), e.g. `Last took part in a project on 12 May 2025 (Spring Concert). Consider setting this member inactive.` |

It is applied once per page, only for users with `orchestra_members_status_edit`, and `$userIds`
holds only the active members whose status they may change. Hints for other users and empty hints
are ignored; one hint per member, so add to `$hints` instead of replacing it. Check your own
capabilities before revealing data in a hint.

## Profile settings

Since 0.26, plugins can add checkboxes to the section **Display** of the user's profile
(`[orchestra_profile]` and the wp-admin profile), e.g. orchestra-decorations' "Show seasonal
decorations". orchestra-members renders and escapes them; the plugin stores the value itself
(usually user meta, which then belongs in its exporter, eraser and `uninstall.php`).

| Hook | Arguments | Returns / fired |
|------|-----------|-----------------|
| filter `orchestra_members_profile_settings` (`Profile\ProfileSettings::FILTER`) | `list<array> $settings, int $userId` | Add one entry per checkbox: `['id' => 'myplugin_option', 'label' => 'Do something', 'hint' => 'Optional explanation', 'value' => true]` (plain text, current value of the user) |
| action `orchestra_members_profile_settings_saved` (`Profile\ProfileSettings::SAVED_ACTION`) | `int $userId, array<string, bool> $values` | After the profile was saved; setting ID => ticked, only for the settings that were on the form |

IDs are `[a-z0-9_]`, at most 64 characters, and should start with the plugin's prefix; entries
without a valid ID or a label, and repeated IDs, are ignored. The filter is applied for every user
who may edit the profile (`orchestra_members_profile_edit`), also for administrators without an
Orchestra role, and the action is fired only after that check, so the plugin needs no capability
check of its own. Add to `$settings` instead of replacing it.

```php
add_filter('orchestra_members_profile_settings', function (array $settings, int $userId): array {
    $settings[] = ['id' => 'myplugin_show', 'label' => __('Show it', 'myplugin'), 'value' => !get_user_meta($userId, 'myplugin_hidden', true)];
    return $settings;
}, 10, 2);
add_action('orchestra_members_profile_settings_saved', function (int $userId, array $values): void {
    if (isset($values['myplugin_show'])) { … }
}, 10, 2);
```

## Deleting accounts

Since 0.24, organizers delete members without history directly (see
[architecture.md](architecture.md#deleting-accounts)). Plugins that keep history about a person
say so through a filter, like the blockers of orchestra-library (orchestra-core's
`docs/persistence.md`):

| Filter | Arguments | Returns |
|--------|-----------|---------|
| `orchestra_members_member_delete_blockers` | `list<string> $blockers, int $userId` | One message per reason that the user has history, e.g. `Has responded to the project "Spring Concert".` |

An account with blockers can only be deleted by an administrator, usually after an organizer
requested it. What counts as history is up to each plugin; data that is not history (e.g. pending
participation records) should not block. Clean up on `deleted_user` either way.

| Action | Arguments | Fired |
|--------|-----------|-------|
| `orchestra_members_deletion_requested` | `int $userId, int $requesterId` | After an organizer requested the deletion of the account |
