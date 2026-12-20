<?php

namespace App\Tests\Service;

use App\Entity\ServiceInstance;
use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\Http\ConcurrentCurl;
use App\Service\Media\BazarrClient;
use App\Service\Media\DelugeClient;
use App\Service\Media\EmbyClient;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\ServiceHealthCache;
use App\Service\Media\SonarrClient;
use App\Service\Media\TautulliClient;
use App\Service\Media\TmdbClient;
use App\Service\Media\TracearrClient;
use App\Service\Media\TransmissionClient;
use App\Service\Media\Usenet\NzbgetClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Service\HealthCatalog;
use App\Service\ServiceInstanceProvider;
use App\Tests\Support\LocalHttp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * End-to-end proof with the REAL media clients (their own auth headers,
 * breaker reads/writes, response parsing) pointed at a local server that
 * answers every call after ~250 ms: the concurrent cold sweep must produce
 * exactly the statuses the one-at-a-time sweep produces, in a fraction of
 * the time. If a client's ping path stops going through
 * ConcurrentCurl::exec(), its transfer serializes and the timing bound
 * catches it.
 *
 * (TMDb is left unconfigured: its base URL is fixed to the public API.)
 */
#[AllowMockObjectsWithoutExpectations]
class HealthServiceRealClientsSweepTest extends TestCase
{
    private const DELAY_MS = 250;

    /** Every configured target: 11 flat services + one Radarr and one Sonarr instance. */
    private const TARGETS = 13;

    private ?ServiceInstanceProvider $provider = null;

    private function build(string $base, ?ConcurrentCurl $runner): HealthService
    {
        $url = $base . 'd' . self::DELAY_MS;
        $settings = [];
        foreach (['prowlarr', 'jellyseerr', 'sabnzbd', 'tautulli', 'bazarr', 'tracearr', 'emby'] as $svc) {
            $settings[$svc . '_url']     = $url;
            $settings[$svc . '_api_key'] = 'k';
        }
        foreach (['qbittorrent', 'deluge', 'transmission', 'nzbget'] as $svc) {
            $settings[$svc . '_url'] = $url; // URL-only (reverse-proxy style) setups
        }

        $config = $this->getMockBuilder(ConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $config->method('get')->willReturnCallback(fn (string $k) => $settings[$k] ?? null);

        $instances = [
            ServiceInstance::TYPE_RADARR => new ServiceInstance(ServiceInstance::TYPE_RADARR, 'r1', 'Radarr 1', $url, 'k'),
            ServiceInstance::TYPE_SONARR => new ServiceInstance(ServiceInstance::TYPE_SONARR, 's1', 'Sonarr 1', $url, 'k'),
        ];
        $provider = $this->provider = $this->createMock(ServiceInstanceProvider::class);
        $provider->method('getEnabled')->willReturnCallback(fn (string $t) => isset($instances[$t]) ? [$instances[$t]] : []);
        $provider->method('getDefault')->willReturnCallback(fn (string $t) => $instances[$t] ?? null);
        $provider->method('getBySlug')->willReturnCallback(fn (string $t, string $s) => ($instances[$t] ?? null)?->getSlug() === $s ? $instances[$t] : null);
        $provider->method('hasAnyEnabled')->willReturnCallback(fn (string $t) => isset($instances[$t]));

        $log     = new NullLogger();
        $breaker = new ServiceHealthCache(new ArrayAdapter());

        return new HealthService(
            new RadarrClient($provider, $log, $breaker),
            new SonarrClient($provider, $log, $breaker),
            new ProwlarrClient($config, $log, $breaker),
            new JellyseerrClient($config, $log, $breaker),
            new QBittorrentClient($config, $log, $breaker),
            $this->createMock(TmdbClient::class),
            config: $config,
            serviceHealthCache: $breaker,
            instances: $provider,
            sabnzbd: new SabnzbdClient($config, $log, $breaker),
            nzbget: new NzbgetClient($config, $log, $breaker),
            tautulli: new TautulliClient($config, $log, $breaker),
            statusPool: new ArrayAdapter(),
            deluge: new DelugeClient($config, $log, $breaker),
            transmission: new TransmissionClient($config, $log, $breaker),
            bazarr: new BazarrClient($config, $log, $breaker),
            tracearr: new TracearrClient($config, $log, $breaker),
            emby: new EmbyClient($config, $log, $breaker),
            concurrent: $runner,
        );
    }

    /**
     * The dashboard's services_health loop: warmAll(), then each instance,
     * then each catalog service; null statuses dropped.
     *
     * @return array<string, array{status: string, latencyMs: ?int}>
     */
    private function sweepAll(HealthService $svc): array
    {
        $svc->warmAll();

        $out = [];
        foreach ([ServiceInstance::TYPE_RADARR, ServiceInstance::TYPE_SONARR] as $type) {
            foreach ($this->provider?->getEnabled($type) ?? [] as $inst) {
                $s = $svc->statusFor($type, $inst->getSlug());
                if ($s['status'] !== null) {
                    $out[$type . ':' . $inst->getSlug()] = $s;
                }
            }
        }
        foreach (array_keys(HealthCatalog::FLAT_SERVICES) as $service) {
            $s = $svc->statusFor($service);
            if ($s['status'] !== null) {
                $out[$service] = $s;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array{status: string, latencyMs: ?int}> $statuses
     * @return list<string>
     */
    private static function summary(array $statuses): array
    {
        $out = [];
        foreach ($statuses as $key => $s) {
            $out[] = $key . '|' . $s['status'];
        }
        return $out;
    }

    /**
     * Emby's and Tracearr's pings must suspend on ConcurrentCurl::exec()
     * instead of blocking in curl_exec(): a blocking ping serializes its
     * round-trip into the multi loop and stalls every in-flight probe.
     */
    public function testEmbyAndTracearrPingsAreCooperative(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }
        $delay    = 600;
        $url      = $base . 'd' . $delay;
        $settings = ['emby_url' => $url, 'emby_api_key' => 'k', 'tracearr_url' => $url, 'tracearr_api_key' => 'k'];
        $config   = $this->getMockBuilder(ConfigService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $config->method('get')->willReturnCallback(fn (string $k) => $settings[$k] ?? null);
        $log = new NullLogger();

        $emby     = new EmbyClient($config, $log);
        $tracearr = new TracearrClient($config, $log);

        // Deterministic witness, independent of timing: tasks run in order
        // until their first transfer, so a cooperative ping is still in
        // flight when the next task starts; a blocking one has finished.
        $finished = [];
        $ping = static function (string $name, \Closure $p) use (&$finished): bool {
            $r = $p();
            $finished[$name] = true;
            return $r;
        };

        $t   = hrtime(true);
        $out = (new ConcurrentCurl())->run([
            'emby'     => static fn (): bool => $ping('emby', $emby->ping(...)),
            'tracearr' => static function () use ($ping, $tracearr, &$finished): array {
                $embyDoneFirst = isset($finished['emby']);
                return [$embyDoneFirst, $ping('tracearr', $tracearr->ping(...))];
            },
            'other'    => static function () use ($base, $delay, &$finished): array {
                $tracearrDoneFirst = isset($finished['tracearr']);
                return [$tracearrDoneFirst, ConcurrentCurl::exec(LocalHttp::serverHandle($base, $delay))];
            },
        ]);
        $ms = (hrtime(true) - $t) / 1e6;

        self::assertSame([
            'emby'     => ['value' => true],
            'tracearr' => ['value' => [false, true]],
            'other'    => ['value' => [false, 'ok']],
        ], $out, 'Emby/Tracearr ping must suspend on ConcurrentCurl::exec(), not block in curl_exec()');
        // Overlapped ≈ one delay, serial = three; the order witness above is the strict check.
        self::assertLessThan(2.5 * $delay, $ms, "3 x {$delay} ms pings took {$ms} ms");
    }

    public function testConcurrentSweepMatchesSerialSweepWithRealClients(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }

        $t        = hrtime(true);
        $serial   = $this->sweepAll($this->build($base, null));
        $serialMs = (hrtime(true) - $t) / 1e6;

        $t       = hrtime(true);
        $overlap = $this->sweepAll($this->build($base, new ConcurrentCurl()));
        $fastMs  = (hrtime(true) - $t) / 1e6;

        self::assertCount(self::TARGETS, $serial, implode(', ', self::summary($serial)));
        self::assertSame(self::summary($serial), self::summary($overlap));
        foreach ($overlap as $key => $s) {
            if ($s['latencyMs'] !== null) {
                self::assertGreaterThanOrEqual(self::DELAY_MS - 20, $s['latencyMs'], $key);
            }
        }
        // 13 services x >=250 ms serially; overlapped ≈ the slowest one.
        // Relative bound: a busy runner slows both runs alike (about 0.5 s vs 3.7 s when idle).
        self::assertGreaterThan(self::TARGETS * self::DELAY_MS, $serialMs);
        self::assertLessThan($serialMs / 2, $fastMs, sprintf('serial %.0f ms, concurrent %.0f ms', $serialMs, $fastMs));
    }
}
