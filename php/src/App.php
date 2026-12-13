<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * The public endpoints of the service, as public.js of the Docker image: widget, challenge, verify and submit. A browser
 * request is mapped to a site by its Origin (or Referer); CORS only lets the browser read the answer, the protection is
 * the check on this side.
 */
final class App
{
    private const ROUTES = ['GET /challenge', 'POST /verify', 'POST /submit', 'POST /subscribe'];

    private ?Store $openedStore = null;
    private readonly RateLimiter $limiter;

    public function __construct(
        private readonly Config $config,
        private readonly Altcha $altcha,
        private readonly ?Mailer $mailer,
        private readonly Widgets $widgets,
    ) {
        $this->limiter = new RateLimiter($this->store(...), $config->secret);
    }

    /** Answers the request of this PHP process; problems of the setup go to the PHP error log, never to the client. */
    public static function run(string $configPath): void
    {
        header_remove('X-Powered-By');
        $request = Request::fromGlobals();
        try {
            $response = self::create(Config::load($configPath))->handle($request);
        } catch (ConfigError $e) {
            error_log('[altcha] configuration: ' . $e->getMessage());
            $response = Response::refused(500, 'config_invalid');
        } catch (\Throwable $e) {
            error_log('[altcha] ' . $e::class . ': ' . Message::withoutAddresses($e->getMessage()));
            $response = Response::refused(500, 'internal_error');
        }
        $response->send($request->method === 'HEAD');
    }

    public static function create(Config $config): self
    {
        $mailer = match ($config->mail?->transport) {
            null => null,
            'smtp' => new SmtpMailer($config->mail),
            default => new MailFunctionMailer($config->mail),
        };
        return new self($config, Altcha::fromConfig($config), $mailer, Widgets::load(dirname(__DIR__) . '/widget'));
    }

    public function handle(Request $request): Response
    {
        if (($request->method === 'GET' || $request->method === 'HEAD') && $this->widgets->has($request->path)) {
            return $this->widgets->serve($request->path, $request);
        }

        $origin = $request->origin();
        $site = $origin === '' ? null : $this->config->siteByOrigin($origin);
        $known = $site !== null && $site->enabled;
        $cors = $known ? [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ] : [];

        return $this->route($request, $origin, $site, $known)->with($cors);
    }

    private function route(Request $request, string $origin, ?Site $site, bool $known): Response
    {
        if ($request->method === 'OPTIONS') {
            return new Response($known ? 204 : 403, ['Cache-Control' => 'no-store']);
        }
        $route = $request->method . ' ' . $request->path;
        if (!in_array($route, self::ROUTES, true)) {
            return $this->reject($request, 404, 'route_unknown', $known ? $site : null);
        }
        // Only /verify may come without an Origin - from a backend. An Origin that is there but unknown is a browser on a
        // foreign page and is refused everywhere.
        if ($site !== null && !$site->enabled) {
            return $this->reject($request, 403, 'site_disabled', $site);
        }
        if ($site === null && !($route === 'POST /verify' && $origin === '')) {
            return $this->reject($request, 403, 'origin_unknown', null);
        }

        try {
            return match ($route) {
                'GET /challenge' => $this->challenge($request, $site),
                'POST /verify' => $this->verify($request, $site),
                'POST /submit' => $this->submit($request, $site),
                default => $this->reject($request, 404, 'subscribe_disabled', $site),
            };
        } catch (BodyError $e) {
            return $this->reject($request, $e->status, $e->reason, $site);
        }
    }

    private function challenge(Request $request, ?Site $site): Response
    {
        if ($site === null || !$this->limiter->allow('c:' . $this->client($request), $this->config->challengePerIp)) {
            return $this->reject($request, 429, 'rate_challenge', $site);
        }
        return Response::json(200, $this->altcha->issue($site->name));
    }

    /**
     * Without an Origin this is a backend asking on behalf of its own form. It can send `site` to make sure the solution
     * was issued for that site and not another one. A backend speaks for all its visitors from one address, hence its
     * own, higher limit.
     */
    private function verify(Request $request, ?Site $site): Response
    {
        $allowed = $site !== null
            ? $this->limiter->allow('s:' . $this->client($request), $this->config->submitPerIp)
            : $this->limiter->allow('v:' . $this->client($request), $this->config->verifyPerIp);
        if (!$allowed) {
            return $this->reject($request, 429, 'rate_ip', $site);
        }
        $fields = $request->fields($this->config->maxBodyBytes);
        $expected = $site;
        if ($expected === null && ($fields['site'] ?? '') !== '') {
            $expected = $this->config->siteByName($fields['site']);
            if ($expected === null || !$expected->enabled) {
                return $this->reject($request, 403, 'site_unknown', null);
            }
        }
        [$reason, $verified] = $this->checkPayload($fields, $expected);
        if ($verified === null) {
            return $this->reject($request, 403, $reason, $expected);
        }
        return Response::json(200, ['ok' => true, 'verified' => true, 'site' => $verified->name]);
    }

    private function submit(Request $request, ?Site $site): Response
    {
        if ($site === null || $site->recipient === null || $this->mailer === null || $this->config->mail === null) {
            return $this->reject($request, 404, 'submit_disabled', $site);
        }
        // the limits count before the body is read, failed attempts included
        if (!$this->limiter->allow('s:' . $this->client($request), $this->config->submitPerIp)) {
            return $this->reject($request, 429, 'rate_ip', $site);
        }
        if (!$this->limiter->allow('d:' . $site->name, $site->submitPerHour)) {
            return $this->reject($request, 429, 'rate_site', $site);
        }
        $fields = $request->fields($this->config->maxBodyBytes);
        [$reason] = $this->checkPayload($fields, $site);
        if ($reason !== '') {
            return $this->reject($request, 403, $reason, $site);
        }
        // a bot that filled the honeypot gets the same answer as everybody else
        $honeypot = $fields[$this->config->honeypotField] ?? '';
        unset($fields['altcha'], $fields[$this->config->honeypotField]);
        if ($honeypot !== '') {
            return $this->succeed($request, $site);
        }

        $message = Message::forSubmission($this->config->mail, $site, $request->origin(), $fields, new \DateTimeImmutable());
        try {
            $this->mailer->send($message);
        } catch (MailError $e) {
            error_log("[altcha] mail for site={$site->name} not delivered: " . Message::withoutAddresses($e->getMessage()));
            return $this->reject($request, 502, 'delivery_failed', $site);
        }
        return $this->succeed($request, $site);
    }

    /**
     * Verified, issued for an enabled site - the expected one, if the caller knows it - and not spent before. In this
     * order: a failed verification never writes to the store, so garbage cannot fill it or burn someone else's challenge.
     *
     * @param array<string, string> $fields
     * @return array{string, ?Site} the reason and null, or '' and the site
     */
    private function checkPayload(array $fields, ?Site $expected): array
    {
        $result = $this->altcha->check($fields['altcha'] ?? null);
        if ($result->reason !== null) {
            return [$result->reason, null];
        }
        $site = $expected ?? $this->config->siteByName($result->site);
        if ($site === null || !$site->enabled) {
            return ['site_unknown', null];
        }
        if ($result->site !== $site->name) {
            return ['altcha_site', null];
        }
        if (!$this->store()->spend($result->nonce, $result->expiresAt, microtime(true))) {
            return ['altcha_replay', null];
        }
        return ['', $site];
    }

    private function reject(Request $request, int $status, string $reason, ?Site $site): Response
    {
        if ($site?->errorUrl !== null && $request->wantsRedirect()) {
            return Response::redirect(self::withError($site->errorUrl, $reason));
        }
        return Response::refused($status, $reason);
    }

    private function succeed(Request $request, Site $site): Response
    {
        if ($site->successUrl !== null && $request->wantsRedirect()) {
            return Response::redirect($site->successUrl);
        }
        return Response::json(200, ['ok' => true]);
    }

    /** The key the rate limits count under - an IPv6 client by its /64. */
    private function client(Request $request): string
    {
        return Request::rateKey($request->clientIp($this->config->trustProxy));
    }

    private function store(): Store
    {
        return $this->openedStore ??= Store::open($this->config);
    }

    /** The error page with ?error=<reason>, replacing an error parameter the URL may already have. */
    private static function withError(string $url, string $reason): string
    {
        $parts = explode('#', $url, 2);
        $fragment = $parts[1] ?? null;
        [$base, $query] = array_pad(explode('?', $parts[0], 2), 2, '');
        $pairs = array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== '' && urldecode(explode('=', $pair, 2)[0]) !== 'error');
        $pairs[] = 'error=' . rawurlencode($reason);
        return $base . '?' . implode('&', $pairs) . ($fragment === null ? '' : '#' . $fragment);
    }
}
