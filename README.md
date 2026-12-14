# orchestra-members

Member profiles and active status for the Orchestra plugin suite.

Part of the Orchestra plugin suite. Requires the [orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core) plugin.

## Features

- `[orchestra_profile]`: everyone edits their name, email address, password, their birth date (a
  date picker) and the orchestra's profile fields (administrators also on the WordPress profile
  screen)
- Profile fields chosen by the administrators on the members page (**Profile fields**) or under
  **Members → Profile Fields**: text, long text, checkbox (optionally ticked by default) or choice
  list (optionally with "Other" and a free-text answer of up to 100 characters). New installations
  start without fields
- `[orchestra_members]` (and **Members** in wp-admin): names of all members for conductors and
  organizers; conductors open a member to see their email address (contact details only); emails,
  roles, status, profiles and status changes for organizers. Members do not
  see the list; they see who takes part on each project's page. The list can be searched by name
  (organizers also by email address) and filtered by status and role
- Active / inactive status, changed by organizers. With
  [orchestra-projects](https://github.com/TheRacoonOfDeath/orchestra-projects), a "?" next to the status
  of a player who has not taken part in a project for over a year says when they last did and
  recommends setting them inactive (only for those who may change the status)
- Deleting accounts: organizers delete members without history (e.g. added by mistake) on the
  member's page; for everyone else they request the deletion with an optional reason, and an
  administrator confirms or rejects it there (email and wp-admin notice to the administrators, a
  "Deletion requested" status filter in the member list)
- Adding WordPress users to the orchestra on the members page (**Add member**) or under
  **Members → Add Member**: conductors and organizers add members, administrators also choose the
  role. The new member receives the WordPress email with a link to set a password.
- An Orchestra role next to the WordPress role, chosen by administrators in the "Orchestra" section
  of the WordPress profile screen, e.g. for an administrator who plays or an editor of the website
  who is a member. No role editor plugin is needed
  - inactive members cannot log in, also not with application passwords; after entering the
    correct password they are told that their account is inactive
  - setting a member inactive ends their sessions and deletes their sensitive profile data
- Email groups for [orchestra-email](https://github.com/TheRacoonOfDeath/orchestra-email), if it is
  installed: everyone, all members (including librarians), all conductors and all organizers;
  inactive members never receive group emails. Organizers write to a single member from the member's profile
  (orchestra-email 0.5 or later)
- Members turn automatic emails (e.g. about changed parts) off in their profile (orchestra-email 0.10
  or later)
- Other plugins add checkboxes to a section "Display" of the profile, e.g. "Show seasonal
  decorations" of orchestra-decorations ([docs/api.md](docs/api.md#profile-settings))
- Privacy (GDPR): the welcome email of new members says who added them and links to their profile
  and the privacy policy; profile data is deleted when a member is set inactive or loses the
  Orchestra role
- Export and erasure of the profile data with the WordPress privacy tools, and a suggested
  privacy policy text
- An API for the other Orchestra plugins

Accounts are created by administrators (**Users → Add New**, role "Orchestra Member", "Orchestra
Conductor", "Orchestra Organizer" or "Orchestra Librarian", a member who also maintains the
library). There is no self-registration. Existing accounts of the site get an Orchestra role from
an administrator (**Users → All Users**, "Change role to…" for several at once, or "Orchestra role"
on the user's profile to keep their other role); "Add member" refuses email addresses that already
have an account.

## Installation

1. Install and activate orchestra-core 0.24 or later (and, for the email features, orchestra-email 0.14 or later).
2. Upload `orchestra-members-{VERSION}.zip` under **Plugins → Add New → Upload Plugin** and activate it.

3. Create the Orchestra pages (**Create Orchestra pages** in wp-admin), or put the shortcodes on pages.

Updates are installed from the GitHub releases of this repository. The plugin reads
`update.json` from the latest release, so the GitHub API and its rate limit are not involved and
no token is needed.

## Documentation

- [Architecture](docs/architecture.md)
- [API for other plugins](docs/api.md)
- [Privacy and security](docs/privacy.md)

The domain model, use cases and capabilities of the whole suite are documented in orchestra-core.

## Development

```bash
composer install
composer check   # coding standard, static analysis and unit tests
composer e2e     # end-to-end tests in a temporary WordPress (see tests/e2e/run.sh)
```

The end-to-end tests install WordPress with SQLite, the latest orchestra-core release and a fresh
build of this plugin, run them on PHP's built-in web server and test them over HTTP as each role.
They need PHP with `pdo_sqlite`, Python 3, curl, unzip and network access.

## Releasing

1. Run `composer check` and `composer e2e`.
2. Bump `Version:` in `orchestra-members.php`.
3. Commit and push, then push an annotated tag with short user-facing notes:
   `git tag -a v{VERSION} -m "notes" && git push origin v{VERSION}`. GitHub Actions runs
   `composer check`, builds the zip and `update.json` with `./build-plugin.sh`, signs their build
   provenance and creates the release
   ([orchestra-workflows](https://github.com/TheRacoonOfDeath/orchestra-workflows#releases)).
   `./build-plugin.sh` stays available for local test builds.
