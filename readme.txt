=== ExpiryWatch – SSL, Domain & WordPress Monitoring Alerts ===
Contributors: nagarajdev
Tags: ssl, domain, expiry, monitoring
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track SSL certificate and domain expiry in WordPress. Get renewal reminders, site change alerts and email failure notifications.

== Description ==

[Plugin homepage](https://expirywatch-landing.vercel.app/)

ExpiryWatch is a WordPress expiry reminder and monitoring plugin for site owners and agencies. Track SSL certificate expiry, domain renewal dates, licences, credentials and hosting renewals in one place. It also alerts you about important WordPress administrative changes and when WordPress email fails.

It combines expiry tracking, selected WordPress change notifications and scheduled-check status in one dashboard. It is not a full uptime monitor: if your server is completely offline, a plugin running on that server cannot send an alert.

### Website expiry monitoring

Maintain an unlimited register of items that need renewal, including:

* SSL certificates
* Domain registrations
* Plugin and software licences
* API keys and OAuth/app secrets
* Payment gateway credentials
* Hosting services

ExpiryWatch records dates, labels and notes—not the secret values themselves.

### SSL certificate monitoring

Add a public host to check its TLS certificate expiry date automatically. ExpiryWatch connects to the host to inspect the certificate and reports its expiry status. Private, local and reserved addresses are rejected.

### Domain expiry monitoring

ExpiryWatch uses RDAP registry data to look up domain registration expiry when the registry publishes it. Some registries do not provide an expiry date; in those cases the status is shown as **Not checked** and you can enter the date manually. ExpiryWatch does not guess.

### Website renewal reminders

Receive reminders:

* 30, 15, 7 and 2 days before expiry
* On the expiry date
* Every 3 days after expiry until renewed

Mark an item as renewed to update its date and restart reminders. Each reminder point is sent once.

### WordPress site health and change alerts

Receive notifications about selected potentially important WordPress changes:

* Pages moved to Trash or permanently deleted
* Administrators added, promoted or deleted
* Plugins deactivated, including ExpiryWatch
* Theme changes

You can optionally enable alerts for posts trashed or deleted, plugins activated and WordPress updates.

Bulk deletions are grouped into one alert. Notifications include the action, user and time. ExpiryWatch does not store IP addresses.

### WordPress email monitoring and failure alerts

ExpiryWatch listens for WordPress mail-failure events and can alert you when site email fails and when it starts working again.

It is designed to work with FluentSMTP, WP Mail SMTP, Post SMTP or WordPress's default mail configuration. Repeated failures are grouped to reduce notification noise.

### Email and Telegram notifications

Receive alerts by email. You can optionally configure Telegram with your own bot token and chat ID as an additional notification channel.

Telegram is only used when you enable and configure it. Alert text is sent to the bot you specify.

### Scheduled check status

ExpiryWatch distinguishes between OK, Warning, Critical and **Not checked**. A check that did not run is not reported as successful.

If WP-Cron stops running, the dashboard warns you and provides instructions for configuring a server cron job. For sites with low traffic or unreliable WP-Cron, a server cron can help scheduled checks run consistently.

### Privacy-conscious monitoring

ExpiryWatch does not send tracking or telemetry. External requests are made only for checks and integrations configured by the administrator. See **External services** for details about what is contacted and what data is sent.

### ExpiryWatch Pro

ExpiryWatch Pro is planned to add agency-focused features such as role-based recipients, custom schedules, renewal history, email health tests, form-silence alerts, download-link checks, branded client reports, Slack, Discord, webhooks and server heartbeat monitoring.

The free plugin's listed features are available without artificial item limits.

== External services ==

ExpiryWatch does not contact external services when the plugin is activated. It makes external requests only for checks or integrations configured by the site administrator.

### SSL certificate checks

For hosts you add, ExpiryWatch connects to the host to inspect its TLS certificate expiry. Checks run twice daily. The connection uses a standard TLS handshake. Private, local and reserved addresses are rejected.

### IANA RDAP bootstrap list

When you add a domain for checking, ExpiryWatch may download the IANA RDAP bootstrap list from https://data.iana.org/rdap/dns.json to determine which registry handles that domain ending. The list is cached and refreshed no more than once every 7 days.

IANA RDAP DNS bootstrap data: https://data.iana.org/rdap/dns.json

### Domain registry RDAP services

For each domain you configure, ExpiryWatch requests registration information from the registry's RDAP service, as identified by the bootstrap list. The domain name is sent to that registry. Checks run once daily. Some registries do not publish expiry dates.

### Telegram

If you enable Telegram and configure your own bot token and chat ID, ExpiryWatch sends alert messages to the Telegram Bot API: https://api.telegram.org

Telegram Terms: https://telegram.org/tos
Telegram Privacy Policy: https://telegram.org/privacy

ExpiryWatch does not send tracking or telemetry.

== Installation ==

1. Upload the `expirywatch` folder to `/wp-content/plugins/`, or install ExpiryWatch through the WordPress Plugins screen.
2. Activate the plugin.
3. Open **ExpiryWatch → Expiry register**.
4. If your site uses a public HTTPS domain, use the opt-in action to add its SSL certificate and domain for monitoring.
5. Add other items you want to track, such as licences, API/app-secret expiry dates and hosting renewals.
6. In Settings, review alert recipients and optionally configure Telegram.
7. If your site has low traffic or WP-Cron is unreliable, configure a server cron job using the instructions shown in Settings.

== Frequently Asked Questions ==

= What does ExpiryWatch monitor? =

ExpiryWatch tracks SSL certificate expiry, domain registrations, software licences, API keys, OAuth/app secrets, payment gateway credentials, hosting and other renewal dates. It also sends selected WordPress site change alerts and WordPress email-failure notifications.

= How do I monitor SSL certificate expiry in WordPress? =

Add a public HTTPS host to ExpiryWatch. The plugin checks its TLS certificate expiry date automatically and sends renewal reminders before it expires.

= How do I track domain expiry from WordPress? =

Add a domain to ExpiryWatch. The plugin uses RDAP registry data where available to find the domain renewal date. If the registry does not publish it, you can enter the expiry date manually and receive reminders.

= Does ExpiryWatch send WordPress site change alerts? =

Yes. ExpiryWatch can alert you when pages are trashed or deleted, administrators change, plugins are deactivated or themes change. Optional alerts are also available for plugin activation, post deletion and WordPress updates.

= Does ExpiryWatch provide full website uptime monitoring? =

No. It monitors configured expiry items and selected WordPress health signals. If the entire server is offline, WordPress cannot send an alert from that server. Use an external uptime-monitoring service for availability checks.

= Does ExpiryWatch store API keys or secrets? =

No. It stores expiry dates, labels, responsibility details and notes. Do not enter actual secret or credential values.

= Why does a domain show “Not checked”? =

Some registries do not publish registration expiry dates through RDAP. Enter the date manually; ExpiryWatch can still send reminders.

= Does ExpiryWatch check SSL certificate expiry automatically? =

Yes, for hosts you add. It reads the TLS certificate expiry date. Private, local and reserved addresses are refused.

= Is ExpiryWatch a complete activity log? =

No. It focuses on selected potentially important changes and alerts you about those events. It is not intended to record every action on the site.

= Can I receive notifications through Telegram? =

Yes. Telegram is optional. Configure your own bot token and chat ID in the plugin settings to send alerts through your bot.

== Changelog ==

= 1.0.0 =
* Initial release.
* Expiry register and automatic SSL certificate checks.
* Domain registration expiry lookups through RDAP where supported.
* Renewal reminders and renewed-date handling.
* WordPress administrative change alerts.
* WordPress mail failure and recovery notifications.
* Email and optional Telegram alert channels.
* Monitoring status and WP-Cron guidance.