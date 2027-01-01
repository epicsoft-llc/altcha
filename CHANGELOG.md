# Changelog

All notable changes to this project are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
the versioning follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

| Part | Raised when |
|---|---|
| **MAJOR** | an existing setup stops working — a removed or renamed variable, a changed endpoint or answer |
| **MINOR** | something is added without requiring a change to an existing setup. Before `1.0.0` any release may break; the entry says so |
| **PATCH** | a fix or a dependency update without a change in behaviour |

**A release is a git tag `X.Y.Z`** that matches `version` in `package.json`. CI builds `X.Y.Z`, `X.Y`, `X`
from it, moves `latest` and creates the GitHub release from the entry below.

## [0.9.2] - 2027-01-01

### Security

- The image is rebuilt on the current Alpine packages, musl `1.2.6-r9` among them: OVE-20261229-0001 and the rest of the
  fix for CVE-2026-107891

## [0.9.1] - 2026-12-25

### Changed

- ALTCHA widget `3.9.2` (was `3.9.0`), in the image and in the PHP edition. A custom `verifyFunction` is called after
  every solved challenge now, before only after a code challenge; with a `verifyUrl` set it is not called

## [0.9.0] - 2026-12-24

### Changed

- The page on `GET /` has a new look. It shows a search of the kind the widget does: the SHA-256 hashes of consecutive
  numbers up to the first that starts with `000`, computed at start. The `PAGE_*` variables work as before

## [0.8.0] - 2026-12-13

### Added

- PHP edition for web hosting without Docker or Node.js, in `php/`: `GET /challenge`, `POST /verify` and `POST /submit`
  with the requests and answers of the image, challenges that verify in both editions with the same secret, the same
  widget files, mail through the host's `mail()` or SMTP, sites in a configuration file next to the clone. It runs from a
  git clone without Composer - see `docs/php.md`. A release adds `altcha-php-X.Y.Z.zip` to the package registry

### Changed

- ALTCHA widget `3.9.0` (was `3.7.0`), in the image and in the PHP edition

### Security

- The image is rebuilt on Node.js `24.24.0` (was `24.22.3`), a security release, and on Alpine `3.25` with
  OpenSSL `3.5.10` (was `3.5.9`)

## [0.7.1] - 2026-11-30

### Changed

- ALTCHA widget `3.7.0` (was `3.4.1`) and `altcha-lib` `2.10.0` (was `2.6.0`)

## [0.7.0] - 2026-11-21

**Breaking:** `GET /widget.external.js` is gone - use `GET /widget.csp.js`, see below.

### Added

- `GET /widget.csp.js` - the widget to embed, also on a page whose Content Security Policy allows no inline style. It
  links `/widget.css`, loads `/widget.js` and then the texts of the one language the widget will show: its `language`
  attribute, else the page language, else the browser's. One script tag; a CSP needs the service in `style-src` and no
  `'unsafe-inline'`. Every language under `/i18n/` works this way, also those missing from `/widget.i18n.js`
- `/widget.css` brings the rule for the honeypot class `altcha-honeypot`, so a form needs no `<style>` block of its own
- A test that the published widget registers a solver for every algorithm the service issues and skips its `<style>`
  element for `altcha-css` - the two details `/widget.csp.js` relies on

### Changed

- The embed snippets in the admin UI, the README and `docs/newsletter.md` use `/widget.csp.js` and the class
  `altcha-honeypot`; the CSP snippet lists `style-src`. The language choice "English only" is gone - `/widget.csp.js`
  loads at most one language anyway

### Removed

- `GET /widget.external.js`. It lacked the solvers for the challenges this service issues (PBKDF2 and SHA), so a page
  set up as the README described could not verify. `/widget.css` and `/i18n/<lang>.js` stay

## [0.6.1] - 2026-11-19

### Security

- A rebuild for the security updates since `0.6.0`, which the image only takes in with a release: Node.js `24.22.3`
  (a security release), OpenSSL `3.5.9-r1` with the security patches Alpine added on 2026-11-18, zlib `1.4` and
  Alpine `3.24.4`. Nothing changes in behaviour

### Changed

- README: the compose example and the tag table name the current release; they still showed `0.5.0`

## [0.6.0] - 2026-11-01

### Added

- `GET /widget.external.js`, `GET /widget.css` and `GET /i18n/<lang>.js` - the widget without the `<style>` element
  it adds to the page, its styles as a file and its texts per language. A page that loads these three can drop
  `'unsafe-inline'` from `style-src`; `/widget.js` and `/widget.i18n.js` stay as they are

## [0.5.0] - 2026-10-27

### Added

- `GET /` on the public port shows a page about the service - what it does, with links to the source on GitLab and
  GitHub and to the image on Docker Hub - instead of the refusal `route_unknown`. It sets no cookies, loads nothing from
  elsewhere and carries `noindex`
- `PAGE_OPERATOR`, `PAGE_OPERATOR_URL` and `PAGE_LOGO` show on that page who runs the instance, `PAGE_IMPRINT_URL` and
  `PAGE_PRIVACY_URL` link their legal notice and privacy policy. All optional; without them the page names no operator

### Changed

- The newsletter sign-up example moved from the README to [docs/newsletter.md](docs/newsletter.md) - the README is the
  Docker Hub description, which takes at most 25,000 characters

## [0.4.0] - 2026-10-22

### Added

- The mail of a Notifuse list event carries the header `X-Altcha-Event` with its type (`list.confirmed`, …), so a mail
  filter or a program can sort the notices without reading the body. Unknown types go out without it

## [0.3.0] - 2026-10-19

### Added

- `POST /notifuse/webhook` on the admin port takes the webhook of Notifuse and mails every list event to
  `NOTIFUSE_NOTIFY_TO` - each confirmed sign-up, for example. The route needs no sign-in: every delivery is checked
  against its Standard Webhooks signature (`NOTIFUSE_WEBHOOK_SECRET`, one secret per workspace), its timestamp may be
  five minutes off at most, and a delivery id is mailed once. Events other than `list.*` are acknowledged and dropped. Setup in
  `docs/notifuse-webhook.md`
- Metric `altcha_notifuse_webhooks_total` by outcome, the example alert `AltchaNotifuseWebhookFailing`

A setup without the two new variables works as before.

## [0.2.1] - 2026-10-19

### Security

- The packages of the base image are upgraded when the image is built (`apk upgrade`), so their security fixes do not
  wait for the next `node:24-alpine`. `0.2.0` still holds OpenSSL `3.5.8` and `zlib-1.3.2-r0`; this release has
  OpenSSL `3.5.9` and `zlib-1.3.2-r1`, both security updates of Alpine, and Node.js `24.22.0`

### Changed

- ALTCHA widget `3.4.1` (was `3.3.0`): the widget can be tied to a `<form>` it is not nested in with the `form`
  attribute, plus fixes; no change to the challenges
- README: link to the changelog in the header, the license section names the third-party software in the image

## [0.2.0] - 2026-10-13

### Added

- `POST /subscribe` passes a verified newsletter sign-up on to a list in Notifuse: address, name and language, to the
  workspace and lists set for the site. Notifuse sends the double opt-in mail. An invalid address is refused before the
  solution is spent
- Site setting `subscription` (Notifuse address, workspace id, list ids) in the API and the site editor - a site can
  have a mail recipient, a newsletter list or both. Optional lists per language: a sign-up goes to the lists of the
  language tag the form sends or of a shorter one (`es-419` to `es`), else to the site's lists. Workspace and list ids
  are letters and digits, as Notifuse takes them
- Refusal reasons `subscribe_disabled` and `email_invalid`; `delivery_failed` also stands for a sign-up Notifuse refused
- Metrics `altcha_subscriptions_total` and `altcha_subscription_errors_total`, endpoint `subscribe` in
  `altcha_verified_total`, the example alert `AltchaNewsletterFailing`
- Admin UI: sign-ups in the statistics and the site list, mail and newsletter failures together as "Delivery errors",
  a newsletter form in the embed code

### Changed

- `/api/stats` and the site activity carry `subscribed` and `subscribeErrors`
- The database gets four columns for the newsletter list. An older version refuses to start on it - take a backup
  before upgrading

### Fixed

- Error texts of the mail server reach the log without mail addresses, as the README promises - for form submissions
  and the test mail

## [0.1.1] - 2026-10-09

### Changed

- The epicsoft card in the admin UI: the epicsoft logo on the link to epicsoft.one, "Source code" leads to the GitHub
  mirror, shorter wording.

## [0.1.0] - 2026-10-09

### Added

- The admin UI presents epicsoft LLC: "by epicsoft" in the header and a card at the end of the page, with links to
  epicsoft.one and the source code.

## [0.0.1] - 2026-10-08

First release.

### Added
- `GET /challenge`: ALTCHA challenges in the v3 format (PBKDF2 or SHA), deterministic mode, signed with HMAC, bound
  to the site of the requesting origin
- `POST /verify` for browsers and for backends, `POST /submit` to mail a verified form to the site's recipient
- Each solution is spent once; spent challenges are kept in the database until they expire
- `GET /widget.js` and `GET /widget.i18n.js` serve the ALTCHA widget 3.3.0, in English or with all its languages
- Sign-in on the admin port, in any combination: user name from a signing-in reverse proxy (only from
  `ADMIN_TRUSTED_PROXIES`, optionally limited to `ADMIN_ALLOWED_USERS`), Basic auth, API token for scripts. After
  10 failed attempts an address is locked out for 15 minutes
- Rate limits count IPv6 clients per /64; verifications from a backend have their own limit (`RATE_VERIFY_PER_IP`)
- Database files are created with mode `0600`; the container runs with a read-only root file system
- Admin web UI on a separate port:
  - statistics for 24 hours to 90 days, for all sites or one: totals against the period before, activity chart with
    table view, refused requests by reason
  - sites with any number of origins: search, filter, sort, switch on and off in the list, edit, delete, test mail,
    embed code with a choice of widget language and the matching Content Security Policy
  - light and dark theme, phone layout, refreshes itself every 30 seconds
- Statistics kept as hourly totals per site (`STATS_RETENTION_DAYS`, default 90)
- Prometheus metrics: requests and latency per endpoint, solve time and challenge age, mail delivery, database size,
  process and event loop
- Rate limits per client address and per site, honeypot field, optional redirect pages for plain HTML forms
- SMTP with STARTTLS, implicit TLS or plain, `AUTH PLAIN` and `AUTH LOGIN`
- SQLite database in `/data`, container health check
