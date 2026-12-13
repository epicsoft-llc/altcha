<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\Tests\Support\Http;
use AltchaService\Tests\Support\HttpResponse;
use AltchaService\Tests\Support\Message as Received;
use AltchaService\Tests\Support\Server;
use AltchaService\Tests\Support\SmtpSink;
use AltchaService\Tests\Support\Solver;
use AltchaService\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/** The endpoints through the built-in server, with the store in SQLite - AppFileStoreTest runs the same with the JSON file. */
class AppTest extends TestCase
{
    protected const STORE = 'sqlite';
    private const EXAMPLE = 'https://example.com';

    private static string $dir;
    private static SmtpSink $sink;
    private static Server $server;
    private static int $clients = 0;
    private static int $solvers = 0;

    /** Every test speaks from an address of its own, so the rate limits of one test never touch another. */
    private string $client;

    public static function setUpBeforeClass(): void
    {
        self::$dir = TempDir::create();
        self::$sink = SmtpSink::start('none');
        $site = static fn (string $name, array $more = []): array
            => $more + ['name' => $name, 'origins' => ["https://{$name}.example.com"], 'recipient' => 'office@example.com'];
        $config = TempDir::writeConfig(self::$dir, [
            'store' => static::STORE,
            'altcha' => ['cost' => 1, 'counterMin' => 1, 'counterMax' => 20],
            'rate' => ['challengePerIp' => 3, 'submitPerIp' => 4, 'verifyPerIp' => 6],
            'trustProxy' => 1,
            'mail' => [
                'transport' => 'smtp', 'from' => 'forms@example.com', 'fromName' => 'Forms',
                'host' => '127.0.0.1', 'port' => self::$sink->port, 'security' => 'none',
            ],
            'sites' => [
                [
                    'name' => 'example', 'origins' => [self::EXAMPLE], 'recipient' => 'office@example.com', 'subjectPrefix' => '[example.com]',
                    'successUrl' => 'https://example.com/thanks', 'errorUrl' => 'https://example.com/contact?topic=a&error=old#form',
                ],
                $site('second'),
                $site('quiet', ['recipient' => '']),
                $site('off', ['enabled' => false]),
                $site('blocked', ['recipient' => 'blocked@example.com']),
                $site('limited', ['submitPerHour' => 1]),
            ],
        ]);
        self::$server = Server::start($config);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        self::$sink->stop();
        TempDir::remove(self::$dir);
    }

    protected function setUp(): void
    {
        self::$clients++;
        $this->client = '198.51.100.' . self::$clients;
    }

    public function testServesTheWidgetWithCorsForModuleScripts(): void
    {
        $response = $this->get('/widget.js');

        self::assertSame(200, $response->status);
        self::assertSame('text/javascript; charset=utf-8', $response->header('content-type'));
        self::assertSame('*', $response->header('access-control-allow-origin'));
        self::assertSame('cross-origin', $response->header('cross-origin-resource-policy'));
        self::assertSame((string) file_get_contents(dirname(__DIR__) . '/widget/widget.js'), $response->body);
        $etag = (string) $response->header('etag');
        self::assertSame(304, $this->get('/widget.js', ['If-None-Match' => $etag])->status);
        self::assertSame('', Http::request('HEAD', self::$server->base . '/widget.js')->body);
        self::assertStringContainsString("'altcha-css'", $this->get('/widget.csp.js')->body);
        self::assertSame(200, $this->get('/i18n/de.js')->status);
        self::assertStringContainsString('.altcha-honeypot', $this->get('/widget.css')->body);
    }

    public function testIssuesAChallengeForAKnownOrigin(): void
    {
        $response = $this->get('/challenge', ['Origin' => self::EXAMPLE]);

        self::assertSame(200, $response->status);
        self::assertSame(self::EXAMPLE, $response->header('access-control-allow-origin'));
        self::assertSame('Origin', $response->header('vary'));
        self::assertSame('no-store', $response->header('cache-control'));
        $parameters = $response->json()['parameters'];
        self::assertIsArray($parameters);
        self::assertSame(['site' => 'example'], $parameters['data']);
    }

    public function testRefusesForeignAndDisabledOrigins(): void
    {
        $foreign = $this->get('/challenge', ['Origin' => 'https://evil.example.org']);
        self::assertSame([403, 'origin_unknown'], [$foreign->status, $foreign->error()]);
        self::assertNull($foreign->header('access-control-allow-origin'));
        self::assertSame([403, 'site_disabled'], self::outcome($this->get('/challenge', ['Origin' => 'https://off.example.com'])));
        self::assertSame([403, 'origin_unknown'], self::outcome($this->get('/challenge')));
        // a page that sends no Origin is mapped by its Referer
        self::assertSame(200, $this->get('/challenge', ['Referer' => 'https://example.com/contact'])->status);
    }

    public function testAnswersPreflightsForKnownOriginsOnly(): void
    {
        $known = $this->request('OPTIONS', '/submit', ['Origin' => self::EXAMPLE]);
        self::assertSame(204, $known->status);
        self::assertSame('GET, POST, OPTIONS', $known->header('access-control-allow-methods'));
        self::assertSame(403, $this->request('OPTIONS', '/submit', ['Origin' => 'https://evil.example.org'])->status);
    }

    public function testMailsAVerifiedForm(): void
    {
        $marker = 'mail-' . bin2hex(random_bytes(4));

        $response = $this->submit(self::EXAMPLE, ['name' => 'Ada', 'email' => 'ada@example.org', 'message' => $marker, 'website' => '']);

        self::assertSame(['ok' => true], $response->json());
        $mail = $this->mailWith($marker);
        self::assertNotNull($mail);
        self::assertSame('[example.com] Form submission', $mail->headers['subject']);
        self::assertSame('ada@example.org', $mail->headers['reply-to']);
        $expected = "name: Ada\r\nemail: ada@example.org\r\nmessage: {$marker}\r\n\r\n--\r\nSite: example\r\nOrigin: https://example.com\r\n";
        self::assertStringStartsWith($expected, $mail->body);
        self::assertStringNotContainsString('altcha', $mail->body);
    }

    public function testRefusesASolutionTwice(): void
    {
        $payload = $this->solvedPayload(self::EXAMPLE);

        self::assertSame(200, $this->post('/submit', self::EXAMPLE, ['altcha' => $payload, 'message' => 'first'])->status);
        self::assertSame([403, 'altcha_replay'], self::outcome($this->post('/submit', self::EXAMPLE, ['altcha' => $payload, 'message' => 'again'])));
    }

    public function testAnswersABotLikeAPersonButMailsNothing(): void
    {
        $marker = 'honeypot-' . bin2hex(random_bytes(4));

        self::assertSame(['ok' => true], $this->submit(self::EXAMPLE, ['message' => $marker, 'website' => 'https://spam.example'])->json());
        self::assertNull($this->mailWith($marker));
    }

    public function testRefusesASolutionOfAnotherSite(): void
    {
        $payload = $this->solvedPayload(self::EXAMPLE);

        self::assertSame([403, 'altcha_site'], self::outcome($this->post('/submit', 'https://second.example.com', ['altcha' => $payload])));
    }

    public function testRedirectsAPlainFormPostBackToTheSite(): void
    {
        $form = ['Origin' => self::EXAMPLE, 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'text/html'];

        $sent = $this->request('POST', '/submit', $form, http_build_query(['altcha' => $this->solvedPayload(self::EXAMPLE), 'message' => 'plain form']));
        $refused = $this->request('POST', '/submit', $form, 'message=no+solution');

        self::assertSame([303, 'https://example.com/thanks'], [$sent->status, $sent->header('location')]);
        self::assertSame([303, 'https://example.com/contact?topic=a&error=altcha_missing#form'], [$refused->status, $refused->header('location')]);
    }

    public function testVerifiesForABrowserAndForABackend(): void
    {
        $verified = ['ok' => true, 'verified' => true, 'site' => 'example'];

        self::assertSame($verified, $this->post('/verify', self::EXAMPLE, ['altcha' => $this->solvedPayload(self::EXAMPLE)])->json());
        self::assertSame($verified, $this->backendVerify(['altcha' => $this->solvedPayload(self::EXAMPLE), 'site' => 'example'])->json());
        self::assertSame($verified, $this->backendVerify(['altcha' => $this->solvedPayload(self::EXAMPLE)])->json());
        self::assertSame([403, 'altcha_site'], self::outcome($this->backendVerify(['altcha' => $this->solvedPayload(self::EXAMPLE), 'site' => 'second'])));
        self::assertSame([403, 'site_unknown'], self::outcome($this->backendVerify(['altcha' => $this->solvedPayload(self::EXAMPLE), 'site' => 'nobody'])));
    }

    public function testRefusesToMailForASiteWithoutRecipient(): void
    {
        self::assertSame([404, 'submit_disabled'], self::outcome($this->post('/submit', 'https://quiet.example.com', ['message' => 'x'])));
    }

    public function testReportsAFailedDeliveryWithoutTheAddress(): void
    {
        $response = $this->submit('https://blocked.example.com', ['message' => 'x']);

        self::assertSame([502, 'delivery_failed'], self::outcome($response));
        self::assertStringContainsString('mail for site=blocked not delivered: RCPT TO -> 550 5.1.1 <<address>>', self::$server->log());
        self::assertStringNotContainsString('blocked@example.com', self::$server->log());
    }

    public function testLimitsChallengesPerClient(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(200, $this->get('/challenge', ['Origin' => self::EXAMPLE])->status);
        }
        self::assertSame([429, 'rate_challenge'], self::outcome($this->get('/challenge', ['Origin' => self::EXAMPLE])));
    }

    public function testLimitsSubmissionsPerSite(): void
    {
        self::assertSame(200, $this->submit('https://limited.example.com', ['message' => 'once'])->status);
        $this->client .= '0';
        self::assertSame([429, 'rate_site'], self::outcome($this->post('/submit', 'https://limited.example.com', ['message' => 'twice'])));
    }

    public function testRefusesBodiesItDoesNotTake(): void
    {
        $json = ['Origin' => self::EXAMPLE, 'Content-Type' => 'application/json'];
        $multipart = ['Origin' => self::EXAMPLE, 'Content-Type' => 'multipart/form-data; boundary=x'];

        self::assertSame([415, 'unsupported_media_type'], self::outcome($this->request('POST', '/verify', $multipart, "--x--\r\n")));
        self::assertSame([413, 'body_too_large'], self::outcome($this->request('POST', '/verify', $json, str_repeat(' ', 40000))));
        self::assertSame([400, 'body_malformed'], self::outcome($this->request('POST', '/verify', $json, '{"altcha":')));
    }

    public function testAnswersUnknownRoutesAndTheNewsletter(): void
    {
        self::assertSame([404, 'route_unknown'], self::outcome($this->get('/')));
        self::assertSame([404, 'route_unknown'], self::outcome($this->get('/index.php', ['Origin' => self::EXAMPLE])));
        self::assertSame([404, 'subscribe_disabled'], self::outcome($this->post('/subscribe', self::EXAMPLE, ['email' => 'ada@example.org'])));
    }

    public function testAnswersConfigInvalidAndLogsWhy(): void
    {
        $dir = TempDir::create();
        $server = Server::start(TempDir::writeConfig($dir, ['sites' => [['name' => 'Not Valid']]]));
        try {
            self::assertSame([500, 'config_invalid'], self::outcome(Http::request('GET', $server->base . '/challenge', ['Origin' => self::EXAMPLE])));
            self::assertStringContainsString('[altcha] configuration: sites[0].name: lowercase letters', $server->log());
        } finally {
            $server->stop();
            TempDir::remove($dir);
        }
    }

    public function testMailsThroughTheMailFunctionOfTheHost(): void
    {
        $dir = TempDir::create();
        $outbox = $dir . '/outbox.jsonl';
        $config = TempDir::writeConfig($dir, [
            'altcha' => ['cost' => 1, 'counterMin' => 1, 'counterMax' => 20],
            'mail' => ['transport' => 'mail', 'from' => 'forms@example.com', 'fromName' => 'Formulare für example.com'],
            'sites' => [['name' => 'example', 'origins' => [self::EXAMPLE], 'recipient' => 'office@example.com']],
        ]);
        $sendmail = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Support/sendmail.php') . ' ' . escapeshellarg($outbox);
        $server = Server::start($config, ['sendmail_path' => $sendmail]);
        try {
            $challenge = Http::request('GET', $server->base . '/challenge', ['Origin' => self::EXAMPLE])->json();
            $fields = ['altcha' => Solver::payload($challenge), 'email' => 'ada@example.org', 'subject' => 'Grüße'];
            $response = Http::postJson($server->base . '/submit', self::EXAMPLE, $fields);

            self::assertSame(['ok' => true], $response->json(), $server->log());
            $sent = json_decode((string) file_get_contents($outbox), true);
            self::assertIsArray($sent);
            self::assertSame(['-fforms@example.com'], $sent['args']);
            self::assertIsString($sent['message']);
            $mail = Received::parse($sent['message']);
            self::assertSame('office@example.com', $mail->headers['to']);
            self::assertSame('Grüße', $mail->headers['subject']);
            self::assertSame('Formulare für example.com <forms@example.com>', $mail->headers['from']);
            self::assertSame('ada@example.org', $mail->headers['reply-to']);
            self::assertStringStartsWith("email: ada@example.org\r\nsubject: Grüße\r\n", $mail->body);
        } finally {
            $server->stop();
            TempDir::remove($dir);
        }
    }

    /**
     * @param non-empty-string $method
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, array $headers = [], ?string $body = null): HttpResponse
    {
        return Http::request($method, self::$server->base . $path, $headers + ['X-Forwarded-For' => $this->client], $body);
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(string $path, array $headers = []): HttpResponse
    {
        return $this->request('GET', $path, $headers);
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, string $origin, array $fields): HttpResponse
    {
        return $this->request('POST', $path, ['Origin' => $origin, 'Content-Type' => 'application/json'], (string) json_encode($fields));
    }

    /**
     * @param array<string, string> $fields
     */
    private function backendVerify(array $fields): HttpResponse
    {
        return $this->request('POST', '/verify', ['Content-Type' => 'application/json'], (string) json_encode($fields));
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(string $origin, array $fields): HttpResponse
    {
        return $this->post('/submit', $origin, ['altcha' => $this->solvedPayload($origin)] + $fields);
    }

    /** A solution from an address of its own, so solving leaves the challenge limit of the test's client alone. */
    private function solvedPayload(string $origin): string
    {
        self::$solvers++;
        $response = $this->get('/challenge', ['Origin' => $origin, 'X-Forwarded-For' => '2001:db8:' . dechex(self::$solvers) . '::1']);
        self::assertSame(200, $response->status, $response->body);
        return Solver::payload($response->json());
    }

    private function mailWith(string $marker): ?Received
    {
        foreach (self::$sink->messages() as $message) {
            $mail = Received::parse($message['data']);
            if (str_contains($mail->body, $marker)) {
                return $mail;
            }
        }
        return null;
    }

    /** @return array{int, mixed} */
    private static function outcome(HttpResponse $response): array
    {
        return [$response->status, $response->error()];
    }
}
