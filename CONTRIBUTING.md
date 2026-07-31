# Contributing

Thank you for helping improve Scholarship Pulse Auto Publisher.

## Good contributions

- Parser fixtures for additional unambiguous English deadline formats.
- Provider adapters that use documented, authorized APIs or public feeds.
- Duplicate-detection improvements with reproducible examples.
- WordPress accessibility, internationalization, and security improvements.
- Documentation corrections and staging-test reports.

## Contributions that will not be accepted

- Login bypasses, cookie theft, CAPTCHA avoidance, proxy rotation, or anti-bot evasion.
- Scrapers that violate a source's terms, robots controls, or access permissions.
- Code that republishes full copyrighted articles.
- Forced attribution links, hidden links, keyword stuffing, or backlink schemes.
- Hardcoded API keys, tokens, passwords, or personal data.

## Pull request checklist

1. Explain the user problem and the expected result.
2. Keep compatibility with PHP 7.4 and WordPress 6.2+ unless the project requirements change.
3. Sanitize saved values and escape displayed values.
4. Use WordPress HTTP APIs for remote requests.
5. Do not log credentials or full authorization headers.
6. Run `php -l` on every PHP file.
7. Include sample input and expected output for parser changes.
8. Update the README and changelog when behavior changes.
