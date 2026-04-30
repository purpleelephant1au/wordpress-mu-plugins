# Custom Amelia MU Plugins

This repository contains custom WordPress MU plugins used for Amelia Booking behavior and notifications.

## Included Plugins

- `amelia-allow-booking-static-override.php`
  - Applies per-service `allowBookingIfNotMin` behavior using MU-plugin hooks.
  - Includes map-based overrides and min-capacity synchronization logic.

- `amelia-employee-bcc.php`
  - Adds BCC behavior for Amelia employee/provider notification flows.

- `amelia-employee-upcoming-summary.php`
  - Sends employee upcoming appointments summary emails.
  - Uses a projection table + hook sync + scheduled reconciliation for upgrade resilience.

## Deployment

1. Copy these files into:
   - `wp-content/mu-plugins/`
2. Ensure file permissions allow PHP read access.
3. MU plugins are auto-loaded by WordPress (no activation step in Plugins UI).

## Manual Summary Trigger

### WP-CLI

```bash
wp cron event run amelia_employee_upcoming_summary_send
```

Fallback direct hook trigger:

```bash
wp eval "do_action('amelia_employee_upcoming_summary_send');"
```

## Notes

- Keep this repository as the source of truth for custom MU plugins.
- Avoid editing Amelia core plugin files directly.
- After Amelia upgrades, validate:
  - booking flow
  - allow-booking override behavior
  - summary email trigger
