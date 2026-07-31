# Security Policy

## Supported version

Security fixes are currently applied to the latest `1.x` release.

## Reporting a vulnerability

Do not publish credentials, exploit details, or live-site information in a public issue. Contact the maintainer through the contact method published on https://fully-fundedscholarships.com/ and include:

- The affected plugin version.
- WordPress and PHP versions.
- Reproduction steps using non-sensitive test data.
- The practical impact.
- A suggested fix, when available.

## Credential handling

X and Meta access tokens are stored in the WordPress options table. Site owners should protect their database, restrict administrator access, use HTTPS, avoid shared administrator accounts, and rotate credentials if exposure is suspected.

Never place a real token in a GitHub issue, screenshot, sample configuration, commit, or pull request.
