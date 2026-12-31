=== Emailit SMTP ===
Contributors: emailit
Tags: smtp, email, wp mail, email delivery, transactional email
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The official plugin for the Emailit SMTP relay. Learns your sending limits from the relay's replies, queues what doesn't fit and retries failures.

== Description ==

The official [Emailit](https://emailit.com) plugin for its SMTP relay. It sends every email WordPress sends, from password resets to WooCommerce orders and contact form messages, through Emailit instead of your web server. Paste an API key, set your From address, and you're done.

It's the smaller of Emailit's two official plugins and only sends email. The [Emailit](https://wordpress.org/plugins/emailit/) plugin sends through the Emailit API instead and adds an email log with delivery status, and form and user sync to Emailit contacts.

Unlike a plain SMTP plugin, Emailit SMTP keeps sending within your Emailit workspace's limits and doesn't drop emails when something goes wrong:

**Automatic throttling**

* Paces bursts to your workspace's per-second limit. It starts at 2 emails per second, where every Emailit workspace starts, and learns your actual limit from the relay's replies.
* A page load sends up to 10 emails right away and queues the rest, so a plugin that emails hundreds of users in a loop doesn't time out.
* When your workspace reaches its daily limit, new emails wait in the queue and go out after the limit resets at 00:00 UTC.
* After a connection or login failure, sending pauses for a few minutes and emails are queued, so visitors don't each wait for a timeout.

**Email retry**

* Emails that fail for a temporary reason (a timeout, a connection error, a 4xx reply, a limit) are queued and retried with increasing delays for about 30 hours.
* When only some recipients fail, only those are retried.
* Attachments are kept while an email waits in the queue, stored encoded in uploads/emailit-smtp, because plugins often delete them right after sending.
* Emails Emailit refuses for good, for example from an unverified domain, aren't retried. WordPress gets the error right away, as usual.

**Also included**

* Fixes From addresses Emailit can't send from: when a plugin sends from another domain, such as a contact form using the visitor's address, the email goes out from your address and replies still reach the visitor.
* A test email that shows the SMTP conversation when something fails, with your API key hidden.
* A list of queued, failed and recently sent emails, with Retry and Delete. Sent emails are listed by recipients and subject only, for 14 days. Failed emails that can be retried keep their content until then.
* The API key can live in wp-config.php instead of the database. A key saved in the settings is stored encrypted.
* The email list is part of WordPress's personal data export and erasure tools, and the plugin suggests text for your privacy policy.
* Works with every plugin that uses wp_mail(): WooCommerce, Contact Form 7, WPForms, Gravity Forms, Elementor, membership and LMS plugins.

= Requirements =

* An Emailit account: [sign up](https://dash.emailit.com/register).
* A sending domain verified in Emailit.
* An API key. A Sending Only key restricted to your domain is enough.

== Installation ==

1. Install and activate Emailit SMTP from Plugins > Add New.
2. In Emailit, go to Email API > API Keys and create a Sending Only key.
3. In WordPress, go to Settings > Emailit SMTP and paste the key.
4. Set the From email to an address on your verified domain, and save.
5. Send a test email from the same screen.

To keep the key out of the database, add it to wp-config.php instead:

`define( 'EMAILIT_API_KEY', 'secret_...' );`

== Frequently Asked Questions ==

= How is it different from other SMTP plugins? =

It's made for one service, the Emailit SMTP relay, so it knows what the relay's replies mean. It learns your workspace's per-second limit from the relay's `452 4.4.5` replies and paces bursts to it. At the daily limit it queues emails until the limit resets, instead of failing them. It retries temporary failures, only for the recipients that failed, and doesn't retry what Emailit refuses for good. It also replaces From addresses on domains Emailit can't send from.

= Does the plugin track my visitors or collect data about my site? =

No. The plugin adds nothing to your site's pages and doesn't report on you, your visitors or your site. Its only connection is to smtp.emailit.com, to send the emails WordPress sends, after you saved an API key. Whether emails record opens and clicks is a setting of your sending domain in Emailit.

= Which SMTP settings does it use? =

Host smtp.emailit.com, username emailit, your API key as the password, and port 587 with STARTTLS. If your host blocks port 587, choose 2525 or 465 in the settings.

= What happens when I reach my sending limit? =

Over the per-second limit, emails are paced or queued for a moment. At the daily limit, emails are queued and sent automatically after the limit resets at 00:00 UTC. Nothing is lost. You can raise your limits from the Emailit dashboard.

= Which failures are retried? =

Timeouts, connection errors, temporary (4xx) SMTP replies, rate and daily limits, and a rejected API key (after you fix the key, queued emails go out). Permanent (5xx) rejections, such as a From address on an unverified domain, aren't retried.

= How fast does the queue run? =

The queue runs on WP-Cron every minute while it has emails, and the plugin starts WP-Cron right after an email is queued. If your site disables WP-Cron, run wp-cron.php from a system cron job every minute, or press "Send queued emails now" on the Emails screen.

= Does wp_mail() return true for a queued email? =

Yes. A queued email has been accepted for delivery, so plugins don't show an error to your visitors. If it fails for good later, the plugin fires the wp_mail_failed action, so logging and alerting plugins still hear about it.

= Can I use it with another SMTP plugin? =

No, only one plugin can send WordPress email. Deactivate other SMTP plugins. If the Emailit plugin is active, it takes over and Emailit SMTP stays idle.

= Does it work on multisite? =

Yes. Each site has its own settings, queue and log.

= Which filters are there for developers? =

`emailit_smtp_inline_limit` (emails per page load before queueing, default 10), `emailit_smtp_inline_wait` (seconds a page load may wait for the per-second limit, default 2), `emailit_smtp_retry_delays` (the retry schedule), `emailit_smtp_timeout`, `emailit_smtp_log_days`, `emailit_smtp_run_seconds` and `emailit_smtp_host`. Actions: `emailit_smtp_queued`, `emailit_smtp_sent`.

== Screenshots ==

1. Settings: connection status, the learned sending speed, the queue, and a test email.
2. The Emails screen: queued, failed and sent emails, with Retry and Delete.

== External services ==

This plugin connects to Emailit, an email delivery service, to send your site's email. Without it, the plugin does nothing.

* What is sent: every email WordPress sends (recipients, sender, subject, content, headers and attachments), over SMTP to smtp.emailit.com, authenticated with your API key.
* When: whenever WordPress or a plugin sends an email, after you have saved an API key, and when the queue sends queued emails.
* Emailit [Terms of Service](https://emailit.com/terms-of-service/) and [Privacy Policy](https://emailit.com/privacy-policy/).

== Changelog ==

= 2.0.3 =
* The readme opens with what the plugin does that only works with Emailit, and how it relates to the Emailit plugin.

= 2.0.2 =
* The Log setting and the readme say exactly what the email list keeps: sent emails by recipients and subject only, failed emails with their content while they can be retried.

= 2.0.1 =
* Attachments of queued emails are stored base64 encoded in uploads/emailit-smtp, so a stored file can never run as code. Emails queued by earlier versions are still sent with their attachments.

= 2.0.0 =
* Version numbers now follow the Emailit API: 2.x talks to API v2.
* An email with more recipients than the relay takes at once (`452 4.5.3 Too many recipients`) no longer pauses sending until the next day: the refused recipients are sent again on their own.
* Tested with WordPress 7.2.

= 1.0.0 =
* First release: Emailit SMTP relay, automatic throttling, queue and retries, From address fixes, test email, email list.

== Upgrade Notice ==

= 2.0.3 =
Readme changes only.

= 2.0.2 =
Clearer wording of what the email list keeps.

= 2.0.1 =
Queued attachments are stored encoded.

= 2.0.0 =
Emails with very many recipients no longer pause sending until the next day.

= 1.0.0 =
First release.
