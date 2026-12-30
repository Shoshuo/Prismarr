<?php

namespace App\Tests\Service\Media;

use App\Service\ConfigService;
use App\Service\Media\GluetunClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Regression suite for the Gluetun control-server integration:
 *
 *  1. The client used to authenticate with `Authorization: Bearer <key>`, but
 *     Gluetun reads the key from the `X-API-Key` header, so any configured key
 *     would not work and the integration only worked if the authentication was
 *     set to "none".
 *  2. The endpoint fallbacks `/v1/wireguard/status` and
 *     `/v1/wireguard/portforwarded` don't exist.
 */
#[AllowMockObjectsWithoutExpectations]
class GluetunClientTest extends TestCase
{
    private function makeClient(?string $apiKey, ?string $user = null, ?string $password = null): GluetunClient
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnMap([
            ['gluetun_url', 'http://gluetun:8000'],
            ['gluetun_api_key', $apiKey],
            ['gluetun_user', $user],
            ['gluetun_password', $password],
        ]);

        return new GluetunClient($config, $this->createMock(LoggerInterface::class));
    }

    private function invokePrivate(GluetunClient $client, string $method): mixed
    {
        return (new \ReflectionMethod($client, $method))->invoke($client);
    }

    public function testAuthHeaderUsesXApiKeyNotBearer(): void
    {
        $headers = $this->invokePrivate($this->makeClient('s3cret-key'), 'authHeaders');

        $this->assertSame(['X-API-Key: s3cret-key'], $headers);
        $this->assertStringNotContainsStringIgnoringCase(
            'authorization',
            implode("\n", $headers),
            'Gluetun does not accept Authorization: Bearer'
        );
    }

    public function testNoAuthHeaderWhenKeyIsBlank(): void
    {
        foreach (['', null] as $blank) {
            $headers = $this->invokePrivate($this->makeClient($blank), 'authHeaders');
            $this->assertSame([], $headers);
        }
    }

    /**
     * Gluetun's control-server roles can use `auth = "basic"` (username +
     * password) instead of an API key. Before, the client only knew the
     * X-API-Key header, so a basic-auth setup answered 401 to every call.
     */
    public function testBasicAuthOptionsWhenUsernameIsSet(): void
    {
        $opts = $this->invokePrivate($this->makeClient(null, 'admin', 'pa:ss'), 'authOptions');

        $this->assertSame(CURLAUTH_BASIC, $opts[CURLOPT_HTTPAUTH] ?? null);
        $this->assertSame('admin', $opts[CURLOPT_USERNAME] ?? null);
        // Separate USERNAME/PASSWORD options, so a ':' in the password survives.
        $this->assertSame('pa:ss', $opts[CURLOPT_PASSWORD] ?? null);
        $this->assertArrayNotHasKey(CURLOPT_USERPWD, $opts);
    }

    public function testBasicAuthWithEmptyPasswordStillSendsUsername(): void
    {
        $opts = $this->invokePrivate($this->makeClient(null, 'admin', null), 'authOptions');

        $this->assertSame('admin', $opts[CURLOPT_USERNAME] ?? null);
        $this->assertSame('', $opts[CURLOPT_PASSWORD] ?? null);
    }

    public function testNoBasicAuthOptionsWhenUsernameIsBlank(): void
    {
        foreach (['', null] as $blank) {
            $opts = $this->invokePrivate($this->makeClient('key', $blank, 'ignored'), 'authOptions');
            $this->assertSame([], $opts);
        }
    }

    /**
     * Both configured: send both. Gluetun accepts a request when any role
     * whose routes match authenticates it, so the extra credential is harmless.
     */
    public function testApiKeyAndBasicAuthCanBeSentTogether(): void
    {
        $client = $this->makeClient('s3cret-key', 'admin', 'pw');

        $this->assertSame(['X-API-Key: s3cret-key'], $this->invokePrivate($client, 'authHeaders'));
        $this->assertSame('admin', $this->invokePrivate($client, 'authOptions')[CURLOPT_USERNAME] ?? null);
    }

    public function testResetForgetsBasicAuthCredentials(): void
    {
        $client = $this->makeClient(null, 'admin', 'pw');
        $this->invokePrivate($client, 'authOptions');
        $client->reset();

        $ref = new \ReflectionClass($client);
        $this->assertSame('', $ref->getProperty('username')->getValue($client));
        $this->assertSame('', $ref->getProperty('password')->getValue($client));
    }

    /**
     * A client whose HTTP layer answers from a path => [body|false, code] map
     * (unlisted paths: 404). false = transport failure (code 0).
     *
     * @param array<string, array{0: string|false, 1: int}> $answers
     */
    private function clientAnswering(array $answers): GluetunClient
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnMap([['gluetun_url', 'http://gluetun:8000']]);

        return new class($config, $this->createMock(LoggerInterface::class), $answers) extends GluetunClient {
            /** @param array<string, array{0: string|false, 1: int}> $answers */
            public function __construct(ConfigService $c, LoggerInterface $l, private array $answers)
            {
                parent::__construct($c, $l);
            }

            protected function request(string $path): array
            {
                [$body, $code] = $this->answers[$path] ?? ['404 page not found', 404];
                return ['body' => $body, 'code' => $code];
            }
        };
    }

    private const IP_JSON = '{"public_ip":"203.0.113.7","country":"Netherlands","city":"Amsterdam","organization":"Example VPN"}';

    public function testSummaryHasNoErrorWhenGluetunAnswers(): void
    {
        $s = $this->clientAnswering([
            '/v1/publicip/ip'  => [self::IP_JSON, 200],
            '/v1/vpn/status'   => ['{"status":"running"}', 200],
            '/v1/portforward'  => ['{"port":51413}', 200],
        ])->getSummary();

        $this->assertTrue($s['ok']);
        $this->assertNull($s['error']);
        $this->assertNull($s['http']);
        $this->assertSame(51413, $s['forwarded_port']);
        $this->assertNull($s['port_error']);
    }

    /** @return iterable<string, array{int}> */
    public static function authCodes(): iterable
    {
        yield '401' => [401];
        yield '403' => [403];
    }

    /** The case the dot could not tell apart: Gluetun is up but refuses the login. */
    #[\PHPUnit\Framework\Attributes\DataProvider('authCodes')]
    public function testRefusedLoginIsReportedAsAuth(int $code): void
    {
        $s = $this->clientAnswering([
            '/v1/publicip/ip' => ['Unauthorized', $code],
            '/v1/vpn/status'  => ['Unauthorized', $code],
            '/v1/portforward' => ['Unauthorized', $code],
            '/v1/openvpn/portforwarded' => ['Unauthorized', $code],
        ])->getSummary();

        $this->assertFalse($s['ok']);
        $this->assertSame('auth', $s['error']);
        $this->assertSame($code, $s['http']);
        $this->assertSame('auth', $s['port_error']);
    }

    public function testConnectionFailureIsReportedAsUnreachable(): void
    {
        $s = $this->clientAnswering([
            '/v1/publicip/ip' => [false, 0],
            '/v1/vpn/status'  => [false, 0],
            '/v1/openvpn/status' => [false, 0],
            '/v1/portforward' => [false, 0],
            '/v1/openvpn/portforwarded' => [false, 0],
        ])->getSummary();

        $this->assertFalse($s['ok']);
        $this->assertSame('unreachable', $s['error']);
        $this->assertNull($s['http']);
    }

    public function testOtherHttpErrorsKeepTheirCode(): void
    {
        $s = $this->clientAnswering(['/v1/publicip/ip' => ['oops', 500]])->getSummary();

        $this->assertSame('http', $s['error']);
        $this->assertSame(500, $s['http']);
    }

    /**
     * A role that allows the IP route but not /v1/portforward: the VPN is
     * fine, only the port check is blind. The legacy fallback answering 404
     * must not hide that the unified route was refused.
     */
    public function testRefusedPortRouteIsReportedSeparately(): void
    {
        $s = $this->clientAnswering([
            '/v1/publicip/ip' => [self::IP_JSON, 200],
            '/v1/vpn/status'  => ['{"status":"running"}', 200],
            '/v1/portforward' => ['Unauthorized', 401],
        ])->getSummary();

        $this->assertTrue($s['ok']);
        $this->assertNull($s['error']);
        $this->assertNull($s['forwarded_port']);
        $this->assertSame('auth', $s['port_error']);
    }

    /**
     * "Test connection" probes the values typed in Settings before they're
     * saved: a copy with those values, the configured client untouched.
     * Keys absent from the overrides keep their saved value.
     */
    public function testWithOverridesUsesTheUnsavedValues(): void
    {
        $saved = $this->makeClient('saved-key', 'saved-user', 'saved-pw');
        // Same origin as the saved URL (another host drops the saved secrets: see below).
        $typed = $saved->withOverrides(['gluetun_url' => 'http://gluetun:8000/', 'gluetun_user' => 'bob', 'gluetun_password' => 'typed-pw']);

        $this->assertNotSame($saved, $typed);
        $prop = fn (GluetunClient $c, string $p) => (new \ReflectionProperty(GluetunClient::class, $p))->getValue($c);

        $this->assertSame('http://gluetun:8000/', $prop($typed, 'baseUrl'));
        $this->assertSame('bob', $prop($typed, 'username'));
        $this->assertSame('typed-pw', $prop($typed, 'password'));
        $this->assertSame('saved-key', $prop($typed, 'apiKey'), 'not overridden: the saved key');

        $this->invokePrivate($saved, 'authOptions');
        $this->assertSame('http://gluetun:8000', $prop($saved, 'baseUrl'), 'the configured client is untouched');
        $this->assertSame('saved-user', $prop($saved, 'username'));
    }

    /**
     * Security review: a Test against a DIFFERENT host must not carry the
     * saved credentials there — only what was typed for it.
     */
    public function testWithOverridesNeverSendsSavedSecretsToAnotherHost(): void
    {
        $saved = $this->makeClient('saved-key', 'saved-user', 'saved-pw');
        $prop = fn (GluetunClient $c, string $p) => (new \ReflectionProperty(GluetunClient::class, $p))->getValue($c);

        $other = $saved->withOverrides(['gluetun_url' => 'http://elsewhere.example:8000']);
        $this->assertSame('', $prop($other, 'apiKey'));
        $this->assertSame('', $prop($other, 'username'));
        $this->assertSame('', $prop($other, 'password'));
        $this->assertSame([], $this->invokePrivate($other, 'authHeaders'));
        $this->assertSame([], $this->invokePrivate($other, 'authOptions'));

        $typed = $saved->withOverrides(['gluetun_url' => 'http://elsewhere.example:8000', 'gluetun_password' => 'typed-pw', 'gluetun_user' => 'typed-user']);
        $this->assertSame('typed-user', $prop($typed, 'username'));
        $this->assertSame('typed-pw', $prop($typed, 'password'));
        $this->assertSame('', $prop($typed, 'apiKey'), 'the saved key still stays home');
    }

    /** Same origin (only the path or a trailing slash differs): the saved secrets still apply. */
    public function testWithOverridesKeepsSavedSecretsForTheSameOrigin(): void
    {
        $saved = $this->makeClient('saved-key', 'saved-user', 'saved-pw');
        $same = $saved->withOverrides(['gluetun_url' => 'HTTP://Gluetun:8000/']);

        $this->assertSame('saved-key', (new \ReflectionProperty(GluetunClient::class, 'apiKey'))->getValue($same));
        $this->assertSame('saved-pw', (new \ReflectionProperty(GluetunClient::class, 'password'))->getValue($same));
    }

    /** Test probes don't follow redirects (same as every other service's Test). */
    public function testOverrideProbesDoNotFollowRedirects(): void
    {
        $saved = $this->makeClient(null);
        $prop = new \ReflectionProperty(GluetunClient::class, 'followRedirects');

        $this->assertTrue($prop->getValue($saved), 'the configured client keeps following the legacy redirect');
        $this->assertFalse($prop->getValue($saved->withOverrides(['gluetun_user' => 'x'])));
    }

    public function testResetForgetsTheLastFailure(): void
    {
        $client = $this->clientAnswering(['/v1/publicip/ip' => ['Unauthorized', 401]]);
        $client->getSummary();
        $client->reset();

        // The private properties live on GluetunClient, not on the test subclass.
        $ref = new \ReflectionClass(GluetunClient::class);
        foreach (['lastFailure', 'publicIpFailure', 'portFailure'] as $prop) {
            $this->assertNull($ref->getProperty($prop)->getValue($client), $prop);
        }
    }

    /** Gluetun answers {"port":0} when port forwarding is off: not a port. */
    public function testPortZeroMeansNoForwardedPort(): void
    {
        $s = $this->clientAnswering([
            '/v1/publicip/ip' => [self::IP_JSON, 200],
            '/v1/portforward' => ['{"port":0}', 200],
        ])->getSummary();

        $this->assertNull($s['forwarded_port']);
        $this->assertNull($s['port_error']);
    }

    public function testStatusPathsAreUnifiedFirstWithNoWireguardEndpoint(): void
    {
        $paths = $this->invokePrivate($this->makeClient(null), 'statusPaths');

        $this->assertSame(['/v1/vpn/status', '/v1/openvpn/status'], $paths);
        $this->assertNoWireguardPath($paths);
    }

    public function testPortPathsAreUnifiedFirstWithNoWireguardEndpoint(): void
    {
        $paths = $this->invokePrivate($this->makeClient(null), 'portPaths');

        $this->assertSame(['/v1/portforward', '/v1/openvpn/portforwarded'], $paths);
        $this->assertNoWireguardPath($paths);
    }

    private function assertNoWireguardPath(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertStringNotContainsString(
                '/wireguard/',
                $path,
                'Gluetun does not have /v1/wireguard/* control endpoints.'
            );
        }
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function problems(): iterable
    {
        $up = ['ok' => true, 'error' => null, 'status' => 'running', 'public_ip' => '203.0.113.7'];
        yield 'connected'                       => [$up, null];
        yield 'status route refused, has an IP' => [['status' => null] + $up, null];
        // Gluetun clears its address when the tunnel goes down and still answers 200.
        yield 'stopped'                         => [['status' => 'stopped', 'public_ip' => ''] + $up, 'stopped'];
        yield 'starting'                        => [['status' => 'starting', 'public_ip' => ''] + $up, 'stopped'];
        yield 'stopped, old address'            => [['status' => 'stopped'] + $up, 'stopped'];
        yield 'running, no address yet'         => [['public_ip' => ''] + $up, 'no_ip'];
        yield 'login refused'                   => [['ok' => false, 'error' => 'auth', 'status' => null, 'public_ip' => null], 'auth'];
        yield 'unreachable'                     => [['ok' => false, 'error' => 'unreachable', 'status' => null, 'public_ip' => null], 'unreachable'];
        yield 'HTTP error'                      => [['ok' => false, 'error' => 'http', 'http' => 500, 'status' => 'running', 'public_ip' => null], 'http'];
        yield 'answer without a reason'         => [['ok' => false], 'unreachable'];
    }

    /** @param array<string, mixed> $summary */
    #[DataProvider('problems')]
    public function testProblemOf(array $summary, ?string $expected): void
    {
        $this->assertSame($expected, GluetunClient::problemOf($summary));
    }
}
