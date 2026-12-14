# Security Policy

## Supported versions

| Version | Supported |
| ------- | --------- |
| 1.0.x   | Yes       |

## How the module is built

- One restricted permission of its own; every write goes through a Drupal form with a CSRF token.
- All output escaped; every database query uses placeholders.
- No outgoing requests, no telemetry, no visitor data stored. Logs name only the entity type and ID.
- Checked before release with phpcs (Drupal, DrupalPractice), PHPStan level 5 (phpstan-drupal), Semgrep (p/php, p/owasp-top-ten, p/secrets) and a live Drupal 11.5 test.

## Reporting a vulnerability

Please do not open a public issue for security problems.

Report it privately through GitHub's private vulnerability reporting:
go to the [Security tab](https://github.com/J0L30/drupal-alt-text-fixer/security) and choose **Report a vulnerability**
(direct link: https://github.com/J0L30/drupal-alt-text-fixer/security/advisories/new).

Please include the Drupal and PHP versions, the steps to reproduce, and what an attacker could do.
