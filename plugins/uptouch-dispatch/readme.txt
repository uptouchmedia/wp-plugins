=== Uptouch Dispatch ===
Contributors: uptouchmedia
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Newsletters for your own sites: signup forms, double opt-in and a composer in the block editor, delivered by Resend.

== Description ==

Several sites can share one Resend account. Each site gets its own segment (its list) and topic (what people unsubscribe from), so leaving one site's newsletter does not affect the others.

* Signup form as a block or the [newsletter_form] shortcode. It works without JavaScript and on cached pages.
* Double opt-in. Opening the link in the confirmation email shows a button, and only pressing it confirms, so mail scanners that open links cannot subscribe anyone.
* Newsletters are written in the block editor, or started from a published post with "Make newsletter".
* Import of an existing list from a CSV file or pasted addresses.
* A review screen with a preview, test sends, scheduling in the site's time zone, and sending.

The plugin sends subscriber names and addresses, and the newsletters themselves, to Resend (https://resend.com). It checks GitHub for new versions along with WordPress's own update checks.

== Installation ==

1. In Resend, verify the site's sending domain and create a Full access API key for this site only.
2. Install and activate the plugin.
3. Under Newsletters → Settings, add the key, From address and postal address, then choose "Save and create segment and topic".

To keep the key out of the database, put it in wp-config.php instead:

define( 'UPDP_RESEND_API_KEY', 're_...' );

A Full access key can reach every contact in the Resend account, whichever site it was made for.

To bring an existing list, use Newsletters → Import with a CSV file or pasted addresses. It adds people to this site's segment and topic, sends them no email, and leaves alone anyone who unsubscribed. Import only people who agreed to hear from this site. Contacts imported straight into Resend do not receive newsletters until they are opted in to the site's topic.

Each visitor address can sign up 60 times an hour. An IPv6 network (/64) counts as one address. The whole site sends at most 200 signup confirmation emails an hour, which the updp_signup_emails_per_hour filter changes. Cloudflare is recognised. Behind another proxy, return the visitor's real address from the updp_client_ip filter, or all visitors share one limit.

On a staging or backup copy of the site, signups, sending and cancelling are paused until you confirm in the settings that the copy is now the live site.

Confirmation emails and list updates that fail are tried again every hour by WP-Cron. If WP-Cron is turned off, have the server call wp-cron.php.

Deleting the plugin removes its settings and saved key. Newsletters and the signup record stay in the database.
