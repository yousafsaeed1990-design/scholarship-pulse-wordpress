=== Scholarship Pulse Auto Publisher ===
Contributors: fullyfundedscholarships
Tags: scholarships, rss aggregator, deadline, auto publisher, content curation
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Collect trusted scholarship announcements, remove duplicates, extract deadlines, and build one daily WordPress roundup table.

== Description ==

Scholarship Pulse Auto Publisher collects scholarship-related opportunities from administrator-approved RSS/Atom feeds and optional authenticated X and Facebook Page APIs.

It filters by keyword, removes duplicate URLs and titles, extracts clearly labelled deadlines, rejects expired opportunities, and creates or updates one daily WordPress article containing a source-linked table.

Draft mode is enabled by default. Editors should verify every source, deadline, eligibility condition, and funding claim before publication.

The project is maintained by Fully Funded Scholarships:
https://fully-fundedscholarships.com/

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or upload the release ZIP from the WordPress admin.
2. Activate the plugin.
3. Open Settings > Scholarship Pulse.
4. Add one trusted feed URL per line.
5. Keep output set to Draft while testing.
6. Use the manual run button to inspect the first roundup.

== Frequently Asked Questions ==

= Does it scrape X, Facebook, or Instagram pages? =

No. It uses authenticated APIs where configured and does not bypass platform controls.

= Does it guarantee correct deadlines? =

No. It extracts dates only when deadline wording appears nearby. Editors must verify the official source.

= How does it prevent duplicate opportunities? =

It stores normalized destination-URL and title hashes for 180 days. It also maintains only one roundup post per calendar date.

= Why does it create drafts by default? =

Automatic scholarship aggregation can surface expired, incomplete, copied, or misleading claims. Draft-first output protects the site's readers and editorial quality.

= Can I add another API? =

Yes. Use the `ffs_sp_collected_items` filter to add normalized records from a provider you are authorized to access.

== Changelog ==

= 1.0.0 =
* Initial public release.
* RSS/Atom, X recent search, and authorized Facebook Page support.
* Deadline extraction, expired-item filtering, and 180-day deduplication.
* Daily draft/publish roundups, manual run, logs, and WP-CLI command.
