# Architecture

orchestra-members extends WordPress users. WordPress stays the source of truth for accounts,
names, email addresses, passwords and roles; this plugin adds the orchestra profile and the
active status.

## Storage

Everything is stored as user meta. There are no custom tables.

| Meta key | Value | Meaning |
|----------|-------|---------|
| `orchestra_members_inactive` | `1` | Present only while the member is inactive. New users are active. |
| `orchestra_members_{field ID}` | see below | The value of a profile field; present only if not empty or an unticked checkbox. Sensitive. |
| `orchestra_members_birth_date` | `Y-m-d` | The birth date (since 0.22); present only if entered. Sensitive. |
| `orchestra_members_no_automatic_emails` | `1` | Present only while the member turned automatic emails off. Not sensitive; kept when the member is set inactive. |
| `orchestra_members_deletion_request` | JSON `{requested_by, requested_at, reason}` | Present only while the deletion of the account is requested (since 0.24). `requested_at` is UTC, `requested_by` 0 once the requester's account is deleted. |

The option `orchestra_members_profile_fields` holds the profile fields, in display order. Each has a
stable ID (derived from the label when it is created), a label, a type, a hint and, for choice
lists, the choices. A new orchestra starts without fields (since 0.23). Up to 0.22, sites whose
administrators never saved the fields had two defaults, "Financial support" (`financial_support`,
checkbox) and "Dietary restrictions" (`dietary_restrictions`, long text). On the first request after
the update, a site that already has users with an Orchestra role saves those two into the option, so
their profiles and data do not change; the option `orchestra_members_earlier_defaults_checked`
records that this check ran, so it runs once per site (`ProfileFields::keepEarlierDefaults()`).

| Type | Stored value |
|------|--------------|
| `checkbox` | `1` (ticked) or `0` (unticked) |
| `text` | single line, ≤ 200 characters |
| `textarea` | text with line breaks, ≤ 1000 characters |
| `select` | one of the choices, or the free-text answer (≤ 100 characters) |

A checkbox can be ticked by default (`checked` in the option). The default is the answer of an
active member who has not answered the field yet (nothing stored), everywhere: on the profile, in
the member view, the participants CSV of orchestra-projects and the privacy export. Unticking is
stored as `0`, so it is kept when the default changes. Inactive members have no defaults, since
their profile was deleted; after a reactivation the default applies again. Up to 0.15, unticked
checkboxes were not stored, so turning on a default also ticks the box of members who unticked it
before 0.16 and have not saved their profile since.

A choice list can offer "Other" with a free-text answer (`other` in the option): the profile shows
an "Other" choice and a text box (`orchestra_members_other[ID]`). The text counts when "Other" or
nothing is chosen and is stored as the value; a value that is not one of the choices is shown as
the free-text answer. Without the option, such a value is a removed choice (see below).

Every profile also has a **birth date** (since 0.22, `Profile\BirthDate`). It is not a profile field:
administrators cannot remove it. It is the first entry of the "Orchestra" section of the profile (a
date picker, `<input type="date">`, between 1900-01-01 and today), and is shown on the WordPress profile
screen and to organizers in the member view. It is treated like the profile fields: optional, visible to
the same people, deleted with them (inactive, Orchestra role removed, eraser), and part of the privacy
export and policy text. The field ID `birth_date` is reserved, so no profile field gets its meta key.
orchestra-projects exports it with the age at the project's start.

The type of a field cannot be changed after it was created. In the row of a new field, only the
options of the chosen type are shown ("Ticked by default" for checkboxes, "Choices" and "Other"
for choice lists), with `data-orchestra-switch` of orchestra-core 0.14; with an older core or
without JavaScript all are shown, and the options of other types are ignored when saving. Deleting a field deletes its values
for all members. Removing a choice keeps the values already stored until the member changes them.

Only users with an orchestra role (`orchestra_member`, `orchestra_conductor`,
`orchestra_organizer`, `orchestra_librarian`) have a profile and appear in the member list.
Librarians (orchestra-core 0.17) are members who also maintain the library: they have the
capabilities of members here and belong to the email group "All members".

### Orchestra role next to other roles

A user has at most one Orchestra role, which can come in addition to other WordPress roles (e.g.
an administrator who plays, or an editor of the website). WordPress's own screens offer a single
role, and saving the "Role" dropdown on user-edit.php replaces all roles. Therefore, for users with
`promote_user` (administrators), the "Orchestra" section of profile.php and user-edit.php has an
"Orchestra role" choice (none, Member, Conductor, Organizer, Librarian), the Orchestra roles are left out of
the "Role" dropdown on user-edit.php (`editable_roles`), and the Orchestra role is saved on
`profile_update`, after WordPress has saved the dropdown (`Account\OrchestraRole`). The role
choice on **Users → Add New** and "Change role to…" in the user list are unchanged.

"Add member" (conductors and organizers) refuses email addresses that already have an account:
they cannot see or change accounts that are not Orchestra accounts, and an administrator gives
such an account its Orchestra role.

The member list is for conductors and organizers. Members do not see it (since 0.10, see the
capabilities below): they see who takes part in a project on the project's page in
orchestra-projects, and their own profile under "My profile".

Since 0.27, conductors open a member from the list too, but see only the contact details: the
name and the email address (`orchestra_members_contact_read`), and only of active members, like
the list they see. Role, status, birth date and profile fields stay with organizers and
administrators (`orchestra_members_profile_read`, which orchestra-projects also checks before
exporting profiles). The list itself stays names only for conductors.

On phones the list is compact (orchestra-core 0.15): the name, then the email address (cut with
"…" if it is too long, the full address as its title), then role and status.

The list has a search (`orchestra_members_q`) in names, and for organizers also in email
addresses, and organizers filter it by status (`orchestra_members_status`: active, inactive) and
role (`orchestra_members_role`), see `MemberFilter`.

Since 0.25, the status of an active member can have a **hint**, a "?" (`Html::hint()` of
orchestra-core 0.23) whose text shows on hover or click, in the list and next to the status on the
member's page. Other plugins give the hints through the filter `orchestra_members_status_hints`
(see [api.md](api.md#status-hints)); orchestra-projects 0.52 says when a player last took part in a
project, if that was over a year ago. `Status\StatusHints` asks only for users with
`orchestra_members_status_edit`, and only for the active members whose status they may change
(`StatusService::refusal()`: not administrators, not themselves), once per page. Nothing is stored.

## Components

| Class | Responsibility |
|-------|----------------|
| `Plugin` | Wiring, update checker |
| `Capabilities` | The capabilities of orchestra-members, registered with orchestra-core |
| `MembersService` | Public API for other plugins, see [api.md](api.md) |
| `MemberDirectory` | Finds the users with an orchestra role |
| `Profile\ProfileFields` | The profile fields chosen by the administrators (option) |
| `Profile\BirthDate` | Validation and display of the birth date |
| `Profile\ProfileField` | One field: type, normalization and validation of its value |
| `Profile\ProfileFieldsInput` | Reads and validates the form in which the fields are changed |
| `Profile\ProfileRepository` | Reads and writes the user meta |
| `Profile\ProfileInput` | Normalizes and validates the profile form |
| `Profile\ProfileSettings`, `Profile\ProfileSetting` | The checkboxes of other plugins in the section "Display" of the profile |
| `Ui\ProfileFieldsView`, `Ui\ProfileFieldsController` | The profile fields form and its handler |
| `Status\StatusService` | Deactivation and reactivation, and who may be deactivated |
| `Status\StatusHints` | The hints next to the status, from other plugins |
| `Status\LoginBlocker` | Blocks inactive members on login |
| `Admin\ProfileSection` | The "Orchestra" section on profile.php and user-edit.php, with the Orchestra role for administrators |
| `Account\OrchestraRole` | Sets the Orchestra role of a user and keeps their other roles |
| `Admin\MembersPage` | The **Members** screen and the status form |
| `Admin\UserListColumn` | The status column in **Users → All Users** |
| `Privacy\PersonalData` | Exporter, eraser and privacy policy text |
| `Email\MemberEmailGroups` | The global email groups and the exclusion of inactive members |
| `Deletion\MemberDeletion` | Deleting accounts and deletion requests, and who may delete or request what |
| `Deletion\DeletionRequestRepository`, `Deletion\DeletionRequest` | The open deletion requests (user meta) |
| `Deletion\DeletionNotice` | The notice about open requests in wp-admin, for administrators |
| `Ui\DeletionController` | Handles deleting, requesting, withdrawing and rejecting |
| `Email\DeletionRequestEmail` | The automatic email to the administrators about a new request |

## Capabilities

See the catalogue in orchestra-core's `docs/capabilities.md`.

| Capability | Member | Conductor | Organizer |
|-----------|:------:|:---------:|:---------:|
| `orchestra_members_directory_read` | | ✓ | ✓ |
| `orchestra_members_profile_read` *meta* | own | own | own + others |
| `orchestra_members_contact_read` (since 0.27) | | ✓ | ✓ |
| `orchestra_members_profile_edit` *meta* | own | own | own |
| `orchestra_members_status_edit` | | | ✓ |
| `orchestra_members_member_create` | | ✓ | ✓ |
| `orchestra_members_email_send` | | ✓ | ✓ |
| `orchestra_members_email_member` | | | ✓ |
| `orchestra_members_member_delete` | | | ✓ |
| `orchestra_members_member_delete_request` | | | ✓ |
| `orchestra_members_member_delete_any` | | | |
| `orchestra_members_fields_manage` | | | |

Administrators have every capability. Editing other members' profiles (`user-edit.php`),
choosing the profile fields and confirming deletions are reserved for them.

## Status rules

- Only users with an orchestra role can be set inactive.
- Administrators cannot be set inactive, so the site cannot be locked out.
- Nobody can change their own status.
- Setting a member inactive deletes the sensitive profile data, ends all their sessions and fires
  `orchestra_members_member_deactivated`. Reactivating fires `orchestra_members_member_activated`.
- The profile of an inactive member cannot be filled in.

## Deleting accounts

Since 0.24. Only administrators deleted accounts before (Users). Organizers create members, so
they also fix their mistakes, but they cannot delete history (`Deletion\MemberDeletion`):

- **Directly** (`orchestra_members_member_delete`, organizers): accounts whose only role is
  Orchestra Member and that have no history. A member's page then has a "Delete account" card.
  History is asked through the filter `orchestra_members_member_delete_blockers` (see
  [api.md](api.md)); orchestra-projects 0.47 adds answered participation, payments and
  assignments, but not pending records, which every active member gets when a project opens.
  Librarians, conductors, organizers and accounts with another role on the site (e.g. an editor,
  whose posts would be deleted) are never deleted directly.
- **Request** (`orchestra_members_member_delete_request`, organizers): for every other account with
  an Orchestra role, except administrators and themselves, with an optional reason (plain text,
  ≤ 500 characters). The request changes nothing else; setting the member inactive is a separate
  step. Administrators are told by an automatic email (below) and a notice in wp-admin; the member
  list marks the account "Deletion requested" and has that status filter. Organizers withdraw the
  request.
- **Confirm or reject** (`orchestra_members_member_delete_any`, administrators): on the member's
  page. Administrators can also delete an account without a request there. Accounts that have
  another role on the site are deleted under Users instead, where their content can be given to
  someone else; administrators are never deleted here.
- Nobody deletes their own account here.
- Deleting calls `wp_delete_user()` without giving the content to anyone: every plugin anonymizes
  or deletes its data on `deleted_user` (see orchestra-core's `docs/gdpr.md`). Afterwards the
  form returns to the member list.

## Email groups

When orchestra-email 0.14 or later is active and running (`Dependencies::supports()` of
orchestra-core 0.24, `Plugin::SUPPORTS`), orchestra-members registers these groups for it, listed under
"Orchestra". Emailing them requires `orchestra_members_email_send`.

With orchestra-email 0.5 there is also an unlisted group per member (`orchestra_members_member_{id}`,
under "Members"), which `orchestra_members_email_member` (organizers) may email. It is not offered
when writing an email; "Write an email" on an active member's profile opens the email page with it
preselected.

| Group ID | Recipients |
|----------|------------|
| `orchestra_members_everyone` | everyone with an orchestra role |
| `orchestra_members_members` | role Orchestra Member |
| `orchestra_members_conductors` | role Orchestra Conductor |
| `orchestra_members_organizers` | role Orchestra Organizer |

It also removes inactive members from **every** group, including those of other plugins, through
`orchestra_email_recipients`.

## Profile settings of other plugins

Since 0.26, other plugins can add checkboxes to a section **Display** of the profile
(`[orchestra_profile]` and the "Orchestra" section in wp-admin), e.g. orchestra-decorations'
"Show seasonal decorations". They describe them through a filter and store the choices themselves
when the profile is saved (see [api.md](api.md#profile-settings)); orchestra-members renders and
escapes the checkboxes and stores nothing. The section is shown to everyone who may edit the
profile, also to administrators without an Orchestra role, and it is empty (hidden) while no
plugin adds a setting. Like the automatic emails, the form sends a hidden marker per checkbox, so
only the settings that were on the form are saved.

## Automatic emails

With orchestra-email 0.10, which sends automatic emails (e.g. orchestra-projects' email about
changed parts), the profile (`[orchestra_profile]` and the "Orchestra" section in wp-admin) has a
section **Emails** with "Send me automatic emails", ticked by default. Members who untick it
receive no automatic email from any plugin: `orchestra_email_automatic_recipients` removes them,
also from emails already queued. Emails written by conductors and organizers still reach them. The
form sends a hidden marker with the checkbox, so that saving a form without it (e.g. while
orchestra-email is off) does not turn the emails off.

Since 0.24, orchestra-members registers the automatic email **Deletion request**
(`orchestra_members_deletion_requested`): sent to every administrator when an organizer requests a
deletion, with the organizer as the reply address. Its placeholders are `{member}`, `{requester}`,
`{reason}` and `{link}` (the member's page). Only administrators change its text
(`orchestra_members_member_delete_any`). The log shows it as "Deletion request", without names.
