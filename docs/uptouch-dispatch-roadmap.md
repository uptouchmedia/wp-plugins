# Uptouch Dispatch: planned improvements

Not started. Listed here so the reasons are not lost.

## Central sending service

**Why.** Managing contacts needs a Resend key with Full access, and such a key reaches the whole account. Each site stores one, so the more sites there are, the more places it could leak from.

**What.** A small service that is the only holder of the Resend key. Each site gets its own token instead, and the service ties that token to one segment, one topic and one From address. A token can be cancelled without affecting other sites.

- It forwards only what the plugin uses: confirmation and test emails, adding a confirmed contact, and creating, sending, checking and cancelling a newsletter.
- It fills in the segment, topic and From address itself and ignores what the site sends, and lets a site see only its own newsletters.
- It needs no database if the site list lives in its configuration.
- In the plugin, all traffic goes through `updp_api()`, so this is a second connection type in the settings. Existing sites keep working until switched.

**Open question.** Where to run it: Vercel or Cloudflare Workers.

**Until then.** One key per site (so one can be revoked alone), WordPress and plugins kept up to date, and two-factor login for administrators.

**When.** Before the plugin goes on more than a few sites, or sooner if a list is large or sensitive.

## Other ideas

- Import existing subscribers, opting them in to the site's topic.
- Results (delivered, opened, clicked, unsubscribed) inside WordPress.
- Support for WordPress's personal data export and erase tools.
