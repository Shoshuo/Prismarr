<?php

namespace App\Tests\Service;

use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\Media\GluetunClient;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\Media\TmdbClient;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HealthService::diagnose('gluetun') — the Settings "Test connection" button
 * for Gluetun. It asks GluetunClient (a copy built from the typed values) for
 * its summary and maps the outcome to the usual categories, plus vpn_stopped.
 */
#[AllowMockObjectsWithoutExpectations]
class HealthServiceGluetunTest extends TestCase
{
    private const UP = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running',
        'public_ip' => '192.0.2.10', 'country' => 'Canada', 'city' => 'Toronto', 'region' => 'Ontario',
        'organization' => 'Example VPN', 'timezone' => 'America/Toronto', 'forwarded_port' => 40517, 'port_error' => null,
    ];

    private int $summaryCalls = 0;

    /** @var array<string, ?string>|null what diagnose() handed GluetunClient::withOverrides() */
    private ?array $overridesSeen = null;

    /** @param array<string, mixed>|null $summary null = no Gluetun URL saved */
    private function make(?array $summary, bool $withClient = true): HealthService
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(
            fn (string $k): ?string => $k === 'gluetun_url' && $summary !== null ? 'http://gluetun:8000' : null,
        );

        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willReturnCallback(function () use ($summary): array {
            $this->summaryCalls++;
            return $summary ?? self::UP;
        });
        $gluetun->method('withOverrides')->willReturnCallback(function (array $o) use ($gluetun): GluetunClient {
            $this->overridesSeen = $o;
            return $gluetun;
        });

        return new HealthService(
            $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class),
            $this->createMock(ProwlarrClient::class),
            $this->createMock(JellyseerrClient::class),
            $this->createMock(QBittorrentClient::class),
            $this->createMock(TmdbClient::class),
            config: $config,
            gluetun: $withClient ? $gluetun : null,
        );
    }

    /** @return iterable<string, array{array<string, mixed>, array{ok: bool, category: string, http: ?int}}> */
    public static function diagnoses(): iterable
    {
        yield 'connected'       => [[], ['ok' => true, 'category' => 'ok', 'http' => 200]];
        yield 'status unknown'  => [['status' => null], ['ok' => true, 'category' => 'ok', 'http' => 200]];
        yield 'login refused'   => [['ok' => false, 'error' => 'auth', 'http' => 401, 'public_ip' => null], ['ok' => false, 'category' => 'auth', 'http' => 401]];
        yield 'forbidden'       => [['ok' => false, 'error' => 'auth', 'http' => 403, 'public_ip' => null], ['ok' => false, 'category' => 'auth', 'http' => 403]];
        yield 'unreachable'     => [['ok' => false, 'error' => 'unreachable', 'http' => null, 'public_ip' => null], ['ok' => false, 'category' => 'network', 'http' => null]];
        yield 'wrong path'      => [['ok' => false, 'error' => 'http', 'http' => 404, 'public_ip' => null], ['ok' => false, 'category' => 'not_found', 'http' => 404]];
        yield 'server error'    => [['ok' => false, 'error' => 'http', 'http' => 502, 'public_ip' => null], ['ok' => false, 'category' => 'server_error', 'http' => 502]];
        yield 'odd answer'      => [['ok' => false, 'error' => 'http', 'http' => 418, 'public_ip' => null], ['ok' => false, 'category' => 'unknown', 'http' => 418]];
        yield 'vpn not running' => [['status' => 'stopped'], ['ok' => false, 'category' => 'vpn_stopped', 'http' => 200]];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array{ok: bool, category: string, http: ?int} $expected
     */
    #[DataProvider('diagnoses')]
    public function testDiagnose(array $summary, array $expected): void
    {
        $this->assertSame($expected, $this->make($summary + self::UP)->diagnose('gluetun'));
    }

    public function testProbesTheTypedValues(): void
    {
        $typed = ['gluetun_url' => 'http://192.0.2.20:8000', 'gluetun_user' => 'bob', 'gluetun_password' => 'pw'];
        $result = $this->make(self::UP)->diagnose('gluetun', $typed);

        $this->assertSame($typed, $this->overridesSeen);
        $this->assertTrue($result['ok']);
    }

    public function testATypedUrlIsEnoughWhenNothingIsSaved(): void
    {
        $result = $this->make(null)->diagnose('gluetun', ['gluetun_url' => 'http://192.0.2.10:8000']);

        $this->assertSame(['ok' => true, 'category' => 'ok', 'http' => 200], $result);
    }

    public function testNothingSavedOrTypedIsUnconfigured(): void
    {
        $this->assertSame(['ok' => false, 'category' => 'unconfigured', 'http' => null], $this->make(null)->diagnose('gluetun'));
        $this->assertSame(0, $this->summaryCalls);
    }

    public function testWithoutAClientIsUnconfigured(): void
    {
        $this->assertSame(['ok' => false, 'category' => 'unconfigured', 'http' => null], $this->make(self::UP, withClient: false)->diagnose('gluetun'));
    }

    /**
     * The typed URL goes through the same SSRF guard as every other service's
     * Test (urlBlockedReason) and is never probed when blocked.
     *
     * @return iterable<string, array{string}>
     */
    public static function blockedUrls(): iterable
    {
        yield 'cloud metadata'  => ['http://169.254.169.254/latest/meta-data/'];
        yield 'file scheme'     => ['file:///etc/passwd'];
        yield 'gopher'          => ['gopher://127.0.0.1:70/'];
        yield 'ipv6 link-local' => ['http://[fe80::1]:8000/'];
    }

    #[DataProvider('blockedUrls')]
    public function testRefusesBlockedUrls(string $url): void
    {
        $result = $this->make(self::UP)->diagnose('gluetun', ['gluetun_url' => $url]);

        $this->assertSame(['ok' => false, 'category' => 'network', 'http' => null], $result);
        $this->assertNull($this->overridesSeen, 'never probed');
        $this->assertSame(0, $this->summaryCalls);
    }

    public function testAClientExceptionIsANetworkFailure(): void
    {
        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willThrowException(new \RuntimeException('boom'));
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturn('http://gluetun:8000');

        $health = new HealthService(
            $this->createMock(RadarrClient::class),
            $this->createMock(SonarrClient::class),
            $this->createMock(ProwlarrClient::class),
            $this->createMock(JellyseerrClient::class),
            $this->createMock(QBittorrentClient::class),
            $this->createMock(TmdbClient::class),
            config: $config,
            gluetun: $gluetun,
        );

        $this->assertSame(['ok' => false, 'category' => 'network', 'http' => null], $health->diagnose('gluetun'));
    }
}
