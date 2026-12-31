# Changelog

## 0.2.1

- Emails no longer start with the brand name. A logo is still shown if one is set.
- Sent and scheduled newsletters are no longer listed as drafts, including those from before this version. They have their own filters in the list.

## 0.2.0

- Import existing subscribers from a CSV file (Newsletters → Import). Columns are recognised and can be changed, nothing is added before you check a summary, and the import carries on in the background.
- Or paste addresses, separated by commas or one per line, with or without first names.
- People who unsubscribed, in the file or in Resend, are left alone. A report shows what happened to each address.
- A scheduled newsletter that Resend no longer knows after its time has passed is not offered for sending again.

## 0.1.2

- Improves signup limits, request checks and how signup details are saved until they are confirmed.
- Adds an hourly limit on confirmation emails for the whole site (200, adjustable), with a notice for administrators when it is reached.
- The confirmation page shows the first name that was entered.
- The database table is also brought up to date by the first signup, confirmation or hourly job after an update.

## 0.1.1

- Pauses itself on a staging or backup copy of the site, so a copy can never email real subscribers. A moved site is confirmed with one checkbox in the settings.
- A signup is no longer lost when Resend is down, the daily quota is used up or the key stops working: the confirmation email is sent later, and administrators see a notice.
- When someone signs up twice, the link in either email works.
- Saving the settings checks the key, segment, topic and sending domain with Resend. A mistyped address no longer wipes the old one.
- The review screen warns about emails Gmail would cut short, misspelled placeholders, and buttons without a link.
- Scheduled newsletters are marked as sent without opening them, and cannot be deleted permanently while still scheduled.
- The signup limit counts real visitors behind Cloudflare, and is higher (60 an hour) for events and mobile networks where many people share an address.
- The form still works when a security plugin blocks the REST API.
- The database table and hourly job repair themselves after an update or a migration.

## 0.1.0

- First version: signup form (block and shortcode), double opt-in, newsletters written in the block editor or started from a post, test sends, scheduling and sending through Resend. Each site has its own Resend segment and topic.
