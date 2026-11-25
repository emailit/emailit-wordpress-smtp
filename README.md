# Emailit SMTP for WordPress

Send every WordPress email through the [Emailit](https://emailit.com) SMTP relay, with automatic throttling, a queue and retries, so limits and outages don't lose email.

![Emailit SMTP](.wordpress-org/banner-1544x500.png)

- **One setting:** paste an Emailit API key (it's the SMTP password) and set your From address.
- **Automatic throttling:** paces bursts to your workspace's per-second limit, which it learns from the relay's `452 4.4.5 ... (n/limit)` replies; sends at most 10 emails per page load and queues the rest; pauses until 00:00 UTC on the daily limit (`452 4.5.3`); pauses briefly after connection or login failures.
- **Email retry:** temporary failures (timeouts, connection errors, 4xx replies, limits) are queued and retried for about 30 hours with increasing delays. Only the recipients that failed are retried, and attachments are copied so they survive until the retry.
- **From fixes:** emails from domains Emailit can't send from go out from your address, and replies still reach the original sender.
- **Test email** with the SMTP conversation (key hidden), and a list of queued, failed and sent emails.

Install it from [WordPress.org](https://wordpress.org/plugins/emailit-smtp/) or download the zip from [Releases](../../releases). For delivery status, an email log with content, and WooCommerce and form integrations, use the [Emailit plugin](https://github.com/emailit/emailit-wordpress) instead.

## Requirements

WordPress 6.0 or later, PHP 7.4 or later, an Emailit account with a verified sending domain, and an API key (a Sending Only key is enough).

## Configuration in wp-config.php

```php
define( 'EMAILIT_API_KEY', 'secret_...' ); // Or EMAILIT_SMTP_API_KEY.
define( 'EMAILIT_SMTP_PORT', 2525 );       // Optional: 587 (default), 465, 2525, 2587 or 25.
```

## Hooks

| Hook | Type | Description |
| --- | --- | --- |
| `emailit_smtp_queued` | action | An email was queued (`$id`, `$message`, `$reason`) |
| `emailit_smtp_sent` | action | A queued email was sent (`$id`, `$message`) |
| `emailit_smtp_inline_limit` | filter | Emails one page load sends before queueing (default 10) |
| `emailit_smtp_inline_wait` | filter | Seconds a page load may wait for the per-second limit (default 2) |
| `emailit_smtp_retry_delays` | filter | Seconds before each retry |
| `emailit_smtp_timeout` | filter | SMTP connection timeout (default 15) |
| `emailit_smtp_log_days` | filter | Days sent and failed emails stay listed (default 14) |

## Development

The source lives in the Emailit monorepo under `integrations/wordpress/emailit-smtp` and is published here. Pull requests are welcome; they're applied there. `phpcs` uses `phpcs.xml.dist` (WordPress-Extra, WordPress-Docs, PHPCompatibilityWP).

Releases are deployed to WordPress.org by the `Deploy to WordPress.org` workflow when a GitHub release is published.

## License

GPL-2.0-or-later
