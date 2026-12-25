# AGENTS.md — ALTCHA service

Guidance for coding agents working in this repository. User documentation lives in [`README.md`](README.md).

A Docker image: a Node.js service that issues and verifies ALTCHA challenges for many sites, serves the widget,
mails verified form submissions, passes newsletter sign-ups on to Notifuse, mails the list events its webhook reports,
and has an admin web UI on a second port. `php/` holds a PHP edition of the public endpoints for web hosting without
Docker or Node.js - see *PHP edition* below.

## Coordinates

| | |
|---|---|
| **Repository** | developed on `gitlab.com/epicsoft-networks/altcha` (branch `develop` → `main`), mirrored to `github.com/epicsoft-llc/altcha` |
| **Images** | `registry.gitlab.com/epicsoft-networks/altcha`, Docker Hub `epicsoft/altcha` |
| **Version** | `version` in `package.json` — the release tag has to match it |
| **Runtime** | Node.js 24 (`node:24-alpine`), ES modules; locally pinned in `.vfox.toml` |
| **Dependencies** | `altcha` (widget file, served as is) and `altcha-lib` (challenge and verification) — nothing else |
| **PHP edition** | `php/`, PHP 8.2 or newer, no runtime dependency; Composer in `php/` only for PHPUnit, PHPStan and PHP_CodeSniffer |

## Rules

- **Public repository, MIT.** No internals in any file: no internal hosts, domains, mail addresses, server names,
  vault paths or names of projects that use the service. Examples use `example.com` / `example.org`. Before
  finishing a change, search every published file (`git ls-files` plus new files) for such terms.
- **Everything in English** — code, comments, README, CHANGELOG, log lines, error messages, commit messages.
- **Do not name the AI tool** in files, commit messages or trailers, or merge request texts. The only exception is
  `.gitignore`, which keeps tool-specific local files out of the repository.
- **Never commit, push, merge, rebase or tag** — changes stay in the working tree. Proposed commit messages follow
  Conventional Commits (`feat:`, `fix:`, `ci:`, `docs:`, `refactor:`, `revert:`).
- **Only a human suppresses warnings.** No `eslint-disable`, `// @ts-ignore` or similar — fix the cause or report it.
- **No new dependency without a reason that outweighs it.** The image is scanned; every package is a finding waiting
  to happen. Node's standard library covers HTTP, TLS, SMTP, crypto and SQLite here.
- **Keep this file current** after every architectural change, new variable, CI change or new rule.

## Commands

```bash
npm ci
npm test                    # node --test "test/*.test.js" - in-process, no Docker, a few seconds
npm start                   # needs HMAC_SECRET (>= 32 chars) and a writable DATA_DIR
docker build -t altcha:dev .
npm run php:widget          # the widget files of the PHP edition, after every update of the altcha package

cd php && composer install  # PHP edition: the tools only
vendor/bin/phpunit && vendor/bin/phpstan analyse && vendor/bin/phpcs
node --test php/tests/interop.test.mjs   # from the root: both editions side by side, needs php or PHP_BINARY
```

## Architecture

```
src/
├── server.js       entry point: config, two HTTP servers, shutdown; start() is what the tests call
├── config.js       environment variables, <NAME>_FILE secrets, validation - fails the start with a clear message
├── public.js       public port: /, /widget.csp.js, /widget.js, /widget.i18n.js, /widget.css, /i18n/<lang>.js,
│                   /challenge, /verify, /submit, /subscribe
├── info.js         the page on / of the public port: about the service, the operator from PAGE_*
├── widget-csp.js   the source of /widget.csp.js, built at start with the languages under /i18n/
├── admin.js        admin port: UI, /api/*, /metrics, /healthz, CSRF header
├── notifuse.js     /notifuse/webhook on the admin port: Standard Webhooks signature, replay guard, list events by mail
├── auth.js         sign-in on the admin port: proxy header, Basic auth, API token, lockout after failures
├── altcha.js       issue and check challenges (altcha-lib, deterministic mode)
├── store.js        ALL database access (node:sqlite) - sites, origins, spent challenges, hourly statistics, migrations
├── sites.js        validation of a site from the API
├── smtp.js         SMTP client (STARTTLS / TLS / plain, AUTH PLAIN / LOGIN)
├── mail.js         builds the messages (form, list event); withoutAddresses() for error texts on their way to the log
├── ratelimit.js    sliding window in memory
├── stats.js        every event goes here: Prometheus registry + buffered hourly totals in the database, history for the UI
├── metrics.js      counter, gauge, histogram and the text exposition format - no client library
├── http.js         body reading, field parsing, client address, origin
└── healthcheck.js  container HEALTHCHECK
ui/                 admin UI: index.html (icon sprite), app.js, chart.js (SVG line chart), app.css - no framework, no build step
test/               node:test; helpers.js starts the service, an SMTP sink and a newsletter sink in-process
docs/               reference too long for the README: api.md (endpoints, refusal reasons), metrics.md, newsletter.md, notifuse-webhook.md
examples/           prometheus-alerts.yml
php/                the PHP edition - docs/php.md for users
├── public/         document root: index.php, .htaccess (everything to index.php), .user.ini
├── src/            App (routes, as public.js), Altcha, Config (+ Site, MailSettings), Request, Response, Store
│                   (SqliteStore, FileStore), RateLimiter, Message, SmtpMailer, MailFunctionMailer, Widgets, Text
├── widget/         generated by tools/build-widget.mjs from loadAssets() - never edit by hand
├── tests/          PHPUnit; interop.test.mjs runs both editions; fixtures/altcha-lib.json from make-altcha-lib.mjs
└── config.example.php
```

### Invariants — keep them when changing code

- **A browser request is mapped to a site by `Origin`** (fallback `Referer` origin). Unknown or disabled → refused.
  Only `POST /verify` may come without an origin — from a backend.
- **The site name is inside the signed challenge parameters** (`data.site`). A solution is only accepted for the site
  it was issued for (`altcha_site`).
- **Order in `checkPayload`: verify, then site, then mark as spent.** A failed verification never writes to the store,
  so garbage cannot fill it or burn someone else's challenge. `markChallengeUsed` is one `INSERT OR IGNORE` — atomic
  for two racing submissions.
- **Deterministic mode with a key signature**: verification is two HMACs, whatever `ALTCHA_COST` is. Do not drop the
  key signature secret — verification would fall back to re-deriving the key, which turns `/verify` and `/submit`
  into a CPU sink.
- **The mail recipient comes from the site, never from the request.** No visitor input in a mail header except
  `Reply-To` after `MAIL_ADDRESS` matched; subject and body are base64.
- **The newsletter list comes from the site, never from the request.** `/subscribe` sends Notifuse only `email`, `name`
  and `language`, to the site's workspace and lists - the form's `language` only picks among the site's lists.
  `/submit` and `/subscribe` share `withinLimits` and `fromHuman` (solution, then honeypot) - a new form endpoint goes
  through both.
- **Error texts from outside pass `withoutAddresses()` before the log** - the mail server and Notifuse may repeat an
  address, maybe the visitor's, and the README promises that none reaches the log.
- **Redirect targets (`successUrl`, `errorUrl`) must be on one of the site's origins** — otherwise `/submit` is an
  open redirect.
- **Changing admin requests need `X-Altcha-Admin: 1`** - the CSRF protection for Basic auth and proxy cookies; the admin
  port never answers CORS preflights. Only API-token requests are exempt: a browser never sends a bearer token itself.
  The webhook needs no header either - it is not reached through the sign-in, a forged request lacks the signature.
- **`/healthz` stays unauthenticated**, everything else on the admin port goes through `auth.js` when a sign-in is
  configured - except `/notifuse/webhook`, which exists only with `NOTIFUSE_WEBHOOK_SECRET`. Its signature is the sign-in:
  checked before anything else, then the timestamp (five minutes), then the delivery id (mailed once). The subscriber's
  address goes into the mail body only, never into a header or the log. The only header of the event is
  `X-Altcha-Event`, and only for a type of `LIST_EVENTS` - never a value as Notifuse sent it.
- **The webhook never answers `410`** - Notifuse switches the webhook off at once. A `2xx` means the event was mailed or
  deliberately dropped; anything else makes Notifuse try again, so a failed mail must not answer `2xx`.
- **The proxy header is believed only from `ADMIN_TRUSTED_PROXIES`.** Never read it from any other address, and never
  make the trusted list optional when the header is set - the config refuses to start without it.
- **The lockout is checked before the credentials.** During a lockout nothing is compared, so a correct guess looks
  exactly like a wrong one. Failures count per `rateKey` (IPv6 per /64); behind a trusted proxy per forwarded client.
- **Every rate limit key goes through `rateKey()`** - a raw IPv6 address would let a client rotate through its /64.
- **The admin UI puts API values into the page with `textContent` only.** The CSP is `script-src 'self'` and
  `style-src 'self'`: no inline scripts or handlers, and **no `style` attribute** - dynamic styles go through CSSOM
  (`node.style.setProperty`, `node.style.width = …`), which the CSP allows. `setAttribute('style', …)` is silently
  blocked.
- **Every file in `ui/` is served** under its name (types by extension in `server.js`); a new module needs nothing else.
- **`/widget.csp.js` relies on two undocumented details of the published widget:** `widget.js` registers a solver
  for every algorithm in `ALGORITHMS`, and it skips its `<style>` element while an element with the id `altcha-css`
  exists. A test checks both - after an ALTCHA update that breaks one, fix `widget-csp.js`, never drop the test.
- **The page on `/` names no operator of its own.** Who runs an instance comes only from the `PAGE_*` variables, every
  value goes through `escapeHtml`. It loads nothing: the CSP allows its inline style by hash and images as `data:` only.
- **Database access only in `store.js`.** A schema change is a new entry at the end of `MIGRATIONS`, never an edit of
  an existing one. A database newer than the code refuses to start. Numbers bound to SQL arrive as `REAL` - `CAST` where
  integer arithmetic matters (see `statBuckets`).
- **Statistics go through `stats.js`**, never straight to the store: events are buffered and flushed every 30 seconds
  in one transaction, `history()` and `activity()` flush first. Site ids come from `AUTOINCREMENT`, so a new site never
  inherits the numbers of a deleted one; id `0` is "no site".
- **Metric labels are bounded**: routes come from a fixed list (`other` for the rest), reasons are fixed strings, sites
  are configured names. Never put a path, an address or a value from the request into a label.
- **A new refusal reason** goes into the README table and into `REASONS` in `ui/app.js`, or the UI shows the raw code.

## PHP edition

The public port of the service in PHP for web hosting: `/challenge`, `/verify`, `/submit` and the widget files, sites in
a configuration file. It mirrors the Node code class by class; the invariants above hold for it as well.

- **Both editions answer alike.** A change to a route, an answer, a refusal reason, the challenge format or the mail goes
  into both, or into neither. `php/tests/interop.test.mjs` compares them - challenges across editions, mails byte for
  byte apart from date and message id, refusals including the body, widget files including the headers.
- **No runtime dependency.** A git clone has to run as it is on a host without Composer - the edition is deployed that
  way. Anything that would need a library is written here, as the Node service does it for SMTP.
- **The widget files are generated.** `npm run php:widget` writes `php/widget/` from `loadAssets()` of `src/server.js`;
  `test/php-widget.test.js` fails after a widget update until it ran. They are served through PHP, not as static files:
  a module script from another origin needs CORS headers, which a host's static file handling does not send.
- **Configuration and data live outside the checkout** - `altcha-config.php` and `altcha-data/` next to the clone, or
  `ALTCHA_CONFIG`. Never a path into the clone as default: an update would replace it, and a site's settings must
  never reach this repository.
- **Every setting is validated in `Config`**, with the limits of `src/config.js` and `src/sites.js`; unknown keys are
  refused. The request handling trusts what `Config` returns.
- **Rate limit keys are stored as keyed hashes** (`RateLimiter`), for one hour. The store has two implementations with the
  same contract: `SqliteStore` (a schema change is a new entry at the end of `MIGRATIONS`) and `FileStore`.
- **Setup errors go to the PHP error log** (`error_log`, prefix `[altcha]`), the client gets `config_invalid` or
  `internal_error`. Exception texts pass `Message::withoutAddresses()`. Refused requests are not logged.
- PHPStan level 9 and PSR-12 with 160 characters per line; PHPUnit fails on warnings, notices and deprecations.

## Adding or changing an environment variable

Three places, or it is silently wrong:

1. `Dockerfile` — `ENV` with the default. **Not for a secret itself** (`HMAC_SECRET`, `*_PASSWORD`): only its
   `_FILE` variant is declared, a secret does not belong into an image layer
2. `src/config.js` — parsing and validation (a `_FILE` variant for anything secret)
3. `README.md` — the list of variables; CI publishes the README as the Docker Hub description, which takes at most
   25,000 characters (`uploadReadme` fails above that). Long examples go to `examples/` and are linked

## CI/CD

Pipeline: `.gitlab-ci.yml`

| Job | Trigger | Action |
|---|---|---|
| `test` | every pipeline | `npm ci`, `npm test` in `node:24-alpine` |
| `php` | every pipeline | PHP edition on PHP 8.2, 8.3, 8.4 and 8.5: PHPUnit, PHPStan, PHP_CodeSniffer |
| `php-interop` | every pipeline | both editions side by side, `node:24-alpine` with Alpine's PHP package |
| `develop` | branch `develop` | image `:develop` to the GitLab registry |
| `latest` | branch `main` | image `:latest` to GitLab and Docker Hub |
| `release` | tag `X.Y.Z` | fails unless the tag equals `package.json` `version`; images `X.Y.Z`, `X.Y`, `X`, `latest` to both registries |
| `uploadReadme` | branch `main` | README as Docker Hub description |
| `github-release` | tag `X.Y.Z`, after `release` | waits for the tag on GitHub, creates the release from the `CHANGELOG.md` entry |
| `DEP:image`, `SEC:image` | default branch | warn about updates and known vulnerabilities in the published images, see [image-check](https://gitlab.com/epicsoft-networks/ci/-/blob/main/image-check/README.md) |
| `php-release` | tag `X.Y.Z` | `altcha-php-X.Y.Z.zip` (folder `altcha`, PHP edition without tests and tools) to the generic package registry, with the job token |

Images are built for `linux/amd64` and `linux/arm64`. CI variables: `DOCKER_HUB_USER`, `DOCKER_HUB_TOKEN`,
`GITHUB_TOKEN` (masked, protected — so the tags must be protected (`*.*.*`) or the job sees no token).

**GitHub mirror:** a push mirror in the GitLab project settings (Repository → Mirroring repositories) with its own
token — not part of the pipeline. `GITHUB_TOKEN` is only for `github-release`, which waits until the mirror has
pushed the tag.

## Release checklist

- `package.json`: set `version`
- `README.md`: version in the compose example and the tag table
- `CHANGELOG.md`: `## [X.Y.Z] - <date>` — `github-release` takes the notes from exactly that heading; an
  `## [Unreleased]` entry becomes that heading
- `docs/php.md`: the release in the SSH example (`git checkout X.Y.Z`)
- Tag **without `v`**: `X.Y.Z`
