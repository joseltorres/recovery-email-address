# Recovery Email Address

The Recovery Email Address module adds an optional email field to user accounts and copies password reset emails to that address via Bcc.

## Features

- Provisions `field_recovery_email` on the user entity during install.
- Places the field on the default user edit form and display.
- Automatically Bccs the password reset email to the recovery address when present.
- Logs when password reset messages are processed and altered.

## Installation

1. Enable the module:
   ```bash
   drush en recovery_email_address
   ```
2. Clear caches if prompted.

## Usage

- Edit a user account and provide a value for **Recovery email address**.
- When that user requests a password reset, the recovery email receives a blind copy.
- Check Reports » Recent log messages for entries tagged `recovery_email_address` to confirm behavior.

## Configuration

- The field and display settings are created automatically. Adjust them at `/admin/config/people/accounts/fields`.
- The module relies on the standard password reset form; no additional configuration is required.

## License

- Distributed under the GNU General Public License v2.0 or later. See `LICENSE.txt`.
