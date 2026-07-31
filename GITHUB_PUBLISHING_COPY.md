# GitHub Publishing Copy

## Suggested repository name

`scholarship-pulse-wordpress`

## Repository description

Open-source WordPress plugin that finds scholarship announcements from trusted feeds and authorized social APIs, removes duplicates, extracts deadlines, and builds daily roundup tables.

## Website field

https://fully-fundedscholarships.com/

## Suggested topics

`wordpress-plugin`, `scholarships`, `rss-aggregator`, `content-curation`, `deadline-parser`, `x-api`, `facebook-graph-api`, `wp-cron`, `open-source`, `php`

## First GitHub release title

`Scholarship Pulse Auto Publisher v1.0.0`

## First GitHub release notes

Scholarship Pulse Auto Publisher v1.0.0 is the first public release of a draft-first WordPress curation tool for scholarship publishers.

### Included

- Trusted RSS and Atom feed collection.
- Optional X recent-search integration using the administrator's bearer token.
- Optional authorized Facebook Page integration.
- Keyword relevance filtering.
- Conservative deadline extraction and expired-item rejection.
- URL and title deduplication with 180-day retention.
- One roundup article per day, with draft or publish mode.
- Manual run, inspectable run log, WP-Cron scheduling, and WP-CLI support.

### Important limitation

The plugin does not guarantee that an extracted deadline, funding value, or eligibility rule remains current. It does not scrape full linked pages or bypass social-platform access controls. Review generated drafts against official sources before publication.

Project home and scholarship journalism: https://fully-fundedscholarships.com/

## GitHub launch post

I have released Scholarship Pulse Auto Publisher, a free and open-source WordPress plugin for scholarship publishers and higher-education opportunity websites.

The plugin collects recent scholarship, fellowship, studentship, grant, bursary, and internship announcements from trusted RSS/Atom feeds and optional authorized X or Facebook Page APIs. It filters irrelevant items, removes repeated opportunities by URL and title, extracts clearly stated deadlines, rejects expired calls, and creates one source-linked daily roundup table in WordPress.

It is deliberately draft-first. Scholarship deadlines and eligibility rules change too often for blind auto-publishing, so editors can review each generated table before it goes live.

Project details: https://fully-fundedscholarships.com/

Contributions, bug reports, documentation improvements, and permitted provider integrations are welcome.

## Enable the included GitHub Pages project page

1. Push the repository to GitHub.
2. Open **Settings → Pages**.
3. Under **Build and deployment**, choose **Deploy from a branch**.
4. Select the `main` branch and the `/docs` folder.
5. Save and wait for the public Pages URL to appear.
6. Replace any repository placeholders you add later with the real GitHub username and repository name.

The included `docs/index.html` provides useful project documentation and one contextual link to the maintainer's scholarship-news website. Indexing and ranking signals are controlled by search engines and are never guaranteed.
