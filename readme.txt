=== Optimicy ===
Contributors: optimicy
Tags: seo, meta description, seo title, content optimization, ai
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your site to Optimicy: it reads your content, writes approved SEO texts back and receives approved articles.

== Description ==

[Optimicy](https://optimicy.com) analyses your site's search performance, suggests better SEO titles and meta descriptions, and helps you write new articles and improve existing pages. This plugin is the connection between your WordPress site and your Optimicy project: it lets Optimicy read your pages and posts, and puts the texts you approve on your site.

**An Optimicy account is required.** The plugin does nothing on its own; all analysis happens in Optimicy. See the plans at [optimicy.com/pricing](https://optimicy.com/pricing).

= What the plugin does =

* Lists your pages, posts and other public post types, with their current SEO title and meta description, so Optimicy can analyse them.
* Writes approved SEO titles and meta descriptions back, into the SEO plugin you already use.
* Never overwrites a text you changed yourself after Optimicy fetched it; such a change is reported back to Optimicy as a conflict instead.
* Replaces the title and text of an existing post or page with an improved version, after you confirm it in Optimicy. This only works for plain classic content: content with blocks, a page builder, shortcodes, images, tables or forms is never replaced. Nothing is written if the page changed since Optimicy read it or if someone is editing it, and the previous version, including the SEO title and description, is kept with the post first.
* Receives articles you approved in Optimicy. An article you marked "Ready for publication" in the Optimicy content calendar arrives as a scheduled post on its date and time; WordPress publishes it then. Otherwise it arrives as a draft.
* Keeps the publication date and time in step with the content calendar, straight away. Moving the date or time in Optimicy moves a scheduled post here; moving or publishing the post here updates the calendar. The most recent change wins, and a published post is never moved by Optimicy.
* Puts a scheduled post back to draft when its text changes in Optimicy after it was marked ready, or when it is ticked off or removed from the calendar, unless it is already live. A live post is never touched, even if it goes live at the same moment. A post whose text you edited here is never replaced, and never scheduled by Optimicy: you schedule it yourself.
* Publishes a scheduled post from Optimicy that WP-Cron missed (a "missed schedule" on a quiet site) at the next check.

= Supported SEO plugins =

WordPress has no field of its own for an SEO title or meta description, so the plugin writes to the SEO plugin that is active on your site:

* TamRank
* Yoast SEO
* Rank Math

If none of these is active, Optimicy can still read your content, but there is no field to write titles and descriptions to. The SEO texts of a delivered article are then kept with the post. Improved versions of existing pages are only written when exactly one of these SEO plugins is active.

= Connecting =

Go to **Settings → Optimicy**, click **Connect to Optimicy**, log in and choose your project. There is no API key to copy. To prove the request really comes from your site, Optimicy calls your site back with a secret that only your site and Optimicy know before the connection is made.

== External services ==

This plugin connects to the Optimicy service at https://app.optimicy.com, provided by Optimicy. That connection is the whole purpose of the plugin; without it, the plugin has no function. Nothing is sent before an administrator clicks **Connect to Optimicy**.

What is sent, and when:

* **When you click Connect:** your site address, the address of its REST API, the address of the Optimicy settings screen in your admin, and a randomly generated secret. If you started from Optimicy, also the project and the return page Optimicy gave you.
* **Every five minutes via WP-Cron, once you have clicked Connect:** your site address and site name, the WordPress and plugin version, and which supported SEO plugins are active. Optimicy replies with any queued tasks. This check stops when you disconnect, deactivate or delete the plugin.
* **When you open Settings → Optimicy or click Sync now:** the same check, right away.
* **When Optimicy asks for a list of your content:** the ID, title, slug, post type, status, last-modified date, URL (published content only), SEO title and meta description of your posts, pages and other public post types, plus the names of those post types. This includes drafts, pending, private and scheduled posts, so Optimicy can also optimise content before it is published. The text of your posts is not part of this list.
* **When you prepare or confirm an improved version of an existing post or page in Optimicy:** of that one post or page, its ID, title, **full text (HTML)**, status, URL, SEO title and meta description, whether its content can be replaced, and a fingerprint of these values. Optimicy uses this to show you the current version and to check that nothing changed before writing. After writing, the plugin returns the post ID, URL and status. This is the only case in which the full text of a post or page is sent.
* **After writing SEO titles and meta descriptions:** per post, whether it succeeded, with the previous and the new value, or the current value if you had changed it yourself in the meantime.
* **After receiving an article or a new publication date:** the post ID, status, publication date, text version, its URL once published, and any warning or error.
* **When the status or publication date of a post that Optimicy created changes on your site:** the same details of that post, straight away at the end of that request, together with the regular check. If that does not arrive, they are sent again with the next check.
* **When you disconnect, or delete the plugin while connected:** your site address, so Optimicy can mark the connection as removed.

Optimicy can also call your site directly, on the plugin's REST routes under `/wp-json/optimicy/v1/`, to do the same work. Improved versions of existing pages always go this way (`/schrijfbron/{id}` to read, `/schrijfvoorstel/{id}` to write). When you change the planning in Optimicy, it calls `/wek` (wake) without any data, and the plugin then runs the regular check at once. These routes only respond to requests that carry the shared secret. While connecting, Optimicy may request your home page with an `optimicy_bewijs` parameter, which the plugin answers with a signature, never with the secret itself.

No data about your visitors is collected or sent, and nothing is sent for tracking or advertising.

* Terms of service: https://optimicy.com/terms
* Privacy policy: https://optimicy.com/privacy

== Installation ==

1. Install the plugin through **Plugins → Add New**, or upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to **Settings → Optimicy** and click **Connect to Optimicy**.

You can also start from Optimicy: under **Instellingen → Koppelingen** (Settings → Integrations), enter your site address and click **Verbind met WordPress** (Connect to WordPress). Optimicy then sends you to the settings screen on your site, where you confirm with one click.

== Frequently Asked Questions ==

= Do I need an Optimicy account? =

Yes. The plugin only connects your site to an Optimicy project.

= Optimicy says it cannot reach my site. =

Security plugins and hosting firewalls sometimes block requests from outside. The plugin then fetches the work from Optimicy itself every five minutes, so the connection keeps working; changes just take a little longer to arrive.

= What happens when I deactivate the plugin? =

The five-minute check stops, but the connection is kept, so you can reactivate without connecting again. Deleting the plugin removes all its settings and tells Optimicy the site is disconnected.

= Does Optimicy publish anything on my site? =

Only what you tell it to. An article you mark "Ready for publication" in the Optimicy content calendar is scheduled and goes live on its date and time. Every other article arrives as a draft. An improved version of an existing page is only written after you confirm it, and the page keeps its status.

= Can I point the plugin at another Optimicy environment? =

For testing only: add `define( 'OPTIMICY_APP_URL', 'https://your-environment.example' );` to `wp-config.php`.

== Changelog ==

= 0.6.0 =
* Articles marked "Ready for publication" in the Optimicy content calendar arrive as scheduled posts on their date and time, instead of only as drafts.
* Moving the date or time in Optimicy moves the scheduled post; a published post is never moved.
* When the text changes in Optimicy after "Ready for publication", or the article is ticked off or removed from the calendar, the scheduled post goes back to draft, unless it is live or its text was edited in WordPress. Marking it ready again brings the new text along.
* Changing the date, time or status of such a post in WordPress, including when it goes live, is reported back to Optimicy at once, so the calendar follows. The most recent change wins.
* New `/wek` route: Optimicy wakes the plugin after a planning change, so it syncs immediately instead of within five minutes.
* Scheduled Optimicy posts that WP-Cron missed are published at the next check.
* All dates are exchanged in UTC; the post date follows your site's time zone, daylight saving time included.

= 0.5.0 =
* Version-bound updates to existing pages: approved texts and SEO fields, only if the page did not change since Optimicy read it.

= 0.4.0 =
* Receive approved writer articles as drafts, including SEO titles and descriptions.
* Repeated deliveries reuse the same post and preserve changes made in WordPress.

= 0.3.1 =
* English as the source language, with a bundled Dutch translation.
* Redirect to Optimicy now uses `wp_safe_redirect()` with an explicit allowed host.

= 0.3.0 =
* The site can fetch work from Optimicy itself, for sites where a firewall blocks incoming requests.

== Upgrade Notice ==

= 0.6.0 =
Articles ready for publication are now scheduled in WordPress, and date and time changes sync both ways, immediately. Optimicy keeps working with older versions, which receive drafts only.

= 0.3.1 =
Translation and code-quality update; no change in behaviour.

== Credits ==

The settings screen uses two fonts that ship with the plugin, so no font is loaded from an external service:

* Inter, Copyright (c) 2016 The Inter Project Authors (https://github.com/rsms/inter). SIL Open Font License 1.1, see `assets/fonts/Inter-OFL.txt`.
* Bricolage Grotesque, Copyright 2022 The Bricolage Grotesque Project Authors (https://github.com/ateliertriay/bricolage). SIL Open Font License 1.1, see `assets/fonts/BricolageGrotesque-OFL.txt`.
