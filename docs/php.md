# PHP edition

Part of the [ALTCHA service](https://gitlab.com/epicsoft-networks/altcha). The public endpoints of the service in PHP,
for web hosting without Docker and Node.js — shared hosting with Plesk, cPanel or a plain Apache. A static site there
gets protected forms without a service hosted elsewhere: form data and client addresses stay with the site's own
hosting.

- `GET /challenge`, `POST /verify` and `POST /submit` with the requests and answers of the Docker image — see the
  [API reference](https://gitlab.com/epicsoft-networks/altcha/-/blob/main/docs/api.md). A page embeds the widget the
  same way for both editions.
- Challenges in the format of the Docker image. With the same secret, a challenge of one edition verifies in the other.
- The widget files `/widget.csp.js`, `/widget.js`, `/widget.i18n.js`, `/widget.css` and `/i18n/<lang>.js`, the same
  files the Docker image serves.
- Mail through the host's `mail()` or an SMTP server.
- No runtime dependency: a git clone or the release ZIP runs as it is. PHP 8.2 or newer; `pdo_sqlite` is used when the
  host has it, `openssl` is needed for SMTP with TLS.

## Differences to the Docker image

| | Docker image | PHP edition |
|---|---|---|
| Sites | admin UI and API, kept in the database | `sites` in the configuration file |
| `POST /subscribe` (Notifuse) | yes | not yet — answers `subscribe_disabled` |
| Statistics, metrics, health check, page on `/` | yes | no — `/` answers `route_unknown` |
| Mail | SMTP | the host's `mail()` or SMTP |
| Rate limits | in memory | in the data directory |
| A setup that cannot work | the container does not start | `500` with `config_invalid` or `internal_error`, the reason in the PHP error log |

## Layout

The configuration and the data directory live next to the clone, not in it: an update replaces the clone and leaves
them alone, and nothing of a site ever reaches the repository.

```
<webspace>/
├── altcha/                the clone or the unpacked ZIP
│   └── php/public/        document root of the (sub)domain - nothing else is served
├── altcha-config.php      the configuration, from altcha/php/config.example.php
└── altcha-data/           secret, spent challenges, rate limits - created on the first request
```

`ALTCHA_CONFIG` (environment, or `SetEnv` in Apache) names another file. Relative paths in the file, and the default
`altcha-data`, start at the directory of the file.

## Installation

### Plesk with Git

| Step | Where | What |
|---|---|---|
| 1 | Websites & Domains → the domain → Git | Remote repository `https://gitlab.com/epicsoft-networks/altcha.git`, branch `main`, deployment mode *manual*, deployment path `/altcha` — no key, the repository is public |
| 2 | Websites & Domains → Add Subdomain | for example `forms.example.com`, document root `altcha/php/public` |
| 3 | File Manager | copy `altcha/php/config.example.php` to `/altcha-config.php` (the webspace root, next to `altcha`) and fill in `sites` and `mail` |
| 4 | PHP Settings of the subdomain | PHP 8.2 or newer |
| 5 | SSL/TLS Certificates of the subdomain | a certificate, for example from Let's Encrypt |
| 6 | Browser | `https://forms.example.com/widget.js` loads, `https://forms.example.com/challenge` answers `{"ok":false,"error":"origin_unknown"}` - a browser sends no Origin for an address typed in |

An update is *Pull updates*, then *Deploy* in the Git page of the domain, after a look at the
[changelog](https://gitlab.com/epicsoft-networks/altcha/-/blob/main/CHANGELOG.md).

### SSH

```bash
cd ~                                   # the webspace root, above the document roots
git clone --branch main https://gitlab.com/epicsoft-networks/altcha.git altcha
cp altcha/php/config.example.php altcha-config.php
git -C altcha pull                     # an update
git -C altcha checkout 0.8.0           # or a release: tags X.Y.Z
```

### ZIP

Every release has `altcha-php-X.Y.Z.zip` in the
[package registry](https://gitlab.com/epicsoft-networks/altcha/-/packages): the folder `altcha` without tests and tools.
Unpack it into the webspace root; the layout is the one above.

### Web servers

Apache: `php/public/.htaccess` sends every request to `index.php` with `mod_rewrite`. Below a path of its own, like
`https://example.com/forms/`, add `RewriteBase /forms/` there. nginx with PHP-FPM:

```nginx
root /var/www/example/altcha/php/public;
location / {
  try_files $uri /index.php$is_args$args;
}
```

The widget files go through PHP on purpose: a module script loaded from another origin needs CORS headers, which a
host's handling of static files does not send.

## Embedding

As for the Docker image, with the address of the PHP edition - see
[Embedding](https://gitlab.com/epicsoft-networks/altcha#embedding):

```html
<script type="module" src="https://forms.example.com/widget.csp.js"></script>

<form action="https://forms.example.com/submit" method="post">
  <input name="email" type="email" required>
  <textarea name="message" required></textarea>
  <input name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="altcha-honeypot">
  <altcha-widget challenge="https://forms.example.com/challenge"></altcha-widget>
  <button type="submit">Send</button>
</form>
```

A page with a Content Security Policy allows the edition's origin as described under
[Pages with a Content Security Policy](https://gitlab.com/epicsoft-networks/altcha#pages-with-a-content-security-policy):
`script-src`, `style-src` and `connect-src`, `worker-src blob:` for the solver, `form-action` for a form that posts
straight to `/submit`.

## Configuration

A PHP file that returns an array; `php/config.example.php` shows every key with its default. Unknown keys are refused,
so a misspelt setting does not fall back to its default without a word.

| Key | Default | Docker image | |
|---|---|---|---|
| `dataDir` | `altcha-data` | `DATA_DIR` | outside every document root |
| `secret`, `secretFile` | generated | `HMAC_SECRET`, `HMAC_SECRET_FILE` | at least 32 characters. Without either, one is generated on the first request and kept in `dataDir/secret`. Two instances with the same secret accept each other's challenges |
| `store` | `auto` | – | `sqlite`, or `file` for a JSON file under a lock; `auto` takes SQLite when PDO has it |
| `altcha.algorithm` | `PBKDF2/SHA-256` | `ALTCHA_ALGORITHM` | also `PBKDF2/SHA-384`, `PBKDF2/SHA-512`, `SHA-256`, `SHA-384`, `SHA-512` |
| `altcha.cost` | `5000` | `ALTCHA_COST` | |
| `altcha.counterMin`, `altcha.counterMax` | `5000`, `10000` | `ALTCHA_COUNTER_MIN`, `ALTCHA_COUNTER_MAX` | |
| `altcha.expires` | `600` | `ALTCHA_EXPIRES` | seconds |
| `rate.challengePerIp` | `60` | `RATE_CHALLENGE_PER_IP` | per client address and hour, `0` switches a limit off |
| `rate.submitPerIp` | `10` | `RATE_SUBMIT_PER_IP` | `/submit` and `/verify` from a page |
| `rate.verifyPerIp` | `3600` | `RATE_VERIFY_PER_IP` | `/verify` from a backend |
| `maxBodyBytes` | `32768` | `MAX_BODY_BYTES` | |
| `honeypotField` | `website` | `HONEYPOT_FIELD` | |
| `trustProxy` | `0` | `TRUST_PROXY` | proxies in front of PHP that append to `X-Forwarded-For` |
| `mail` | `null` | – | `null` switches `/submit` off |
| `mail.transport` | – | – | `mail` for the host's `mail()`, `smtp` for an SMTP server |
| `mail.from`, `mail.fromName` | –, empty | `SMTP_FROM`, `SMTP_FROM_NAME` | the sender, also the envelope sender of `mail()` |
| `mail.host`, `mail.port` | –, `587` or `465` | `SMTP_HOST`, `SMTP_PORT` | only for `smtp`, as everything below |
| `mail.security` | `starttls` | `SMTP_SECURITY` | `starttls`, `tls` or `none` for a relay on the same host |
| `mail.tlsServername` | `mail.host` | `SMTP_TLS_SERVERNAME` | the name in the server's certificate |
| `mail.username`, `mail.password` or `mail.passwordFile` | – | `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_PASSWORD_FILE` | |
| `mail.helo`, `mail.timeout` | `altcha`, `20` | `SMTP_HELO`, `SMTP_TIMEOUT` | |
| `sites` | `[]` | the site API | a list of sites, see below |

A site takes the fields of the [site API](https://gitlab.com/epicsoft-networks/altcha/-/blob/main/docs/api.md#admin-port)
except `subscription`: `name`, `origins`, `recipient`, `subjectPrefix`, `submitPerHour` (`200`), `successUrl`,
`errorUrl`, `enabled` (`true`) and `note`, with the same rules. The name is part of every challenge: renaming a site
invalidates the challenges already handed out for it.

## What is stored and logged

- No cookies, nothing in the browser.
- `dataDir` holds the secret, spent challenges until they expire, and the hits of the rate limits for one hour. The
  client addresses behind the rate limits are stored as keyed hashes only. Form contents are mailed, never stored.
- The PHP error log gets a setup that cannot work and a mail that was not delivered - never a mail address, never form
  contents. Refused requests are not logged.

## When something is wrong

| Answer | Look at |
|---|---|
| `500` `config_invalid` | the PHP error log: `[altcha] configuration: …` names the setting |
| `500` `internal_error` | the PHP error log - often a `dataDir` that is not writable |
| `403` `origin_unknown` | the page's origin is missing in `origins`: scheme and host as the browser shows them |
| `502` `delivery_failed` | the PHP error log: the reply of the mail server, or `mail()` refused |
| the widget does not load | `/widget.js` has to reach `index.php`, so the answer carries `Access-Control-Allow-Origin` |

## Development

`php/` holds the edition: `src/` the classes, `public/` the document root, `widget/` the widget files written by
`npm run php:widget` from what the Docker image serves (`test/php-widget.test.js` fails until they match), `tests/` the
PHPUnit tests.

```bash
cd php
composer install                       # the tools only - the edition itself needs none
vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
cd ..
node --test php/tests/interop.test.mjs # both editions side by side - needs php on the PATH or PHP_BINARY
```
