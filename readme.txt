=== Target Marketeer Site Tools ===
Contributors: targetmarketeer
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.5.0
License: GPLv2 or later

Your business details, notices, and site care tools, kept in one place by Target Marketeer.

== Description ==

Installed on every Target Marketeer client website. Owners get a "Your Business" menu for their
hours, holiday hours, phone, address, and service area, plus a holiday or closing notice that
takes itself down. Target Marketeer switches extra modules on per site with a signed module code.

== Changelog ==

= 0.5.0 (2026-12-24) =
* Wrong passwords are limited: 10 for one name, or 50 in all, from one address in 15 minutes.
* Two-step sign-in for the team, under Users > Two-step sign-in. Each person turns it on, with 10 backup codes.

= 0.4.0 (2026-12-23) =
* Security, on for every site: usernames and author pages hidden, one login error for a wrong username or password, xmlrpc.php refused, security headers added, and PHP and WordPress versions no longer announced.

= 0.3.2 (2026-12-23) =
* Tapping a picture, link, or button on a phone no longer leaves an outline or a gray flash. The outline for keyboard users stays.

= 0.3.1 (2026-12-22) =
* Sign-ups that skip or fail the reCAPTCHA check go to Spam.
* Forms say "Protected by reCAPTCHA" when it is on.

= 0.3.0 (2026-12-22) =
* Email sign-ups: [tm_signup] form, saved under Your Business > Sign-ups, CSV download, and connections for MailerLite, Kit, Mailchimp, or a webhook.
* Forms and sign-ups share one spam guard and one pair of reCAPTCHA keys.

= 0.2.0 (2026-12-21) =
* Forms: [tm_form] contact form, saved under Your Business > Messages and emailed, with honeypot, reCAPTCHA v3, and a Spam list.

= 0.1.0 (2026-11-23) =
* Stage 1 frame: signed module code, Owner role, Settings > Site Tools, self-update from GitHub.
* Business info (always on): one place for contact details, hours, and holiday hours; [tm_business] shortcode; LocalBusiness markup.
* Notices: top-of-site banner with first and last day, ready-made messages, take-down button, cache purge at start and end.
* SEO basics: Google and Bing verification tags, generated /llms.txt, users list out of the sitemap, search results noindex.
* Support link: "Need help?" toolbar item and dashboard box.
