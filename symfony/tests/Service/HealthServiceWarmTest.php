<?php

namespace App\Tests\Service;

use App\Controller\HealthController;
use App\Entity\ServiceInstance;
use App\Service\ConfigService;
use App\Service\HealthCatalog;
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
use App\Service\ServiceInstanceProvider;
use App\Tests\Support\LocalHttp;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\LockRegistry;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * HealthService::warmAll(), the concurrent cold sweep. Both status loops
 * (the dashboard's services_health and /api/health/services) call it first;
 * it probes every cache miss at once through ConcurrentCurl and stores the
 * results exactly where statusFor() would, so the loops' statusFor() /
 * isHealthy() calls are then memo hits. Results must be identical to the
 * one-at-a-time path; only wall time changes.
 */
#[AllowMockObjectsWithoutExpectations]
class HealthServiceWarmTest extends TestCase
{
    /** @var array<string, \PHPUnit\Framework\MockObject\MockObject> */
    private array $clients = [];

    /** Null = the one-at-a-time path. */
    private ?ConcurrentCurl $runner = null;

    /** @var list<list<string>> keys of every run() batch */
    private array $batches = [];

    /** The instance provider the last make() wired (controller-level tests reuse it). */
    private ?ServiceInstanceProvider $provider = null;

    protected function setUp(): void
    {
        $this->runner = $this->recordingRunner();
    }

    private function recordingRunner(): ConcurrentCurl
    {
        $batches = &$this->batches;

        return new class ($batches) extends ConcurrentCurl {
            /** @param list<list<string>> $batches */
            public function __construct(private array &$batches) {}

            public function run(array $tasks): array
            {
                $this->batches[] = array_map('strval', array_keys($tasks));
                return parent::run($tasks);
            }
        };
    }

    /**
     * @param array<string, ?string>               $settings
     * @param array<string, bool|\Closure|null>     $pings   service or "radarr:slug" => ping result / callback (null = never pinged)
     * @param array<string, list<string>>           $instances type => enabled slugs
     */
    private function make(
        array $settings,
        array $pings,
        array $instances = [],
        ?ServiceHealthCache $breaker = null,
        ?CacheInterface $pool = null,
        ?\Closure $instancesHook = null,
    ): HealthService {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnCallback(fn (string $k) => $settings[$k] ?? null);
        $config->method('has')->willReturnCallback(fn (string $k) => ($settings[$k] ?? '') !== '');

        $byType = [];
        foreach ($instances as $type => $slugs) {
            foreach ($slugs as $slug) {
                $byType[$type][$slug] = new ServiceInstance($type, $slug, ucfirst($type) . ' ' . strtoupper($slug), 'http://' . $slug, 'k');
            }
        }
        $provider = $this->provider = $this->createMock(ServiceInstanceProvider::class);
        $provider->method('getEnabled')->willReturnCallback(fn (string $t) => array_values($byType[$t] ?? []));
        $provider->method('getBySlug')->willReturnCallback(fn (string $t, string $s) => $byType[$t][$s] ?? null);
        $provider->method('hasAnyEnabled')->willReturnCallback(function (string $t) use ($byType, $instancesHook) {
            if ($instancesHook !== null) {
                $instancesHook($t);
            }
            return ($byType[$t] ?? []) !== [];
        });

        $classes = [
            'radarr' => RadarrClient::class, 'sonarr' => SonarrClient::class, 'prowlarr' => ProwlarrClient::class,
            'jellyseerr' => JellyseerrClient::class, 'qbittorrent' => QBittorrentClient::class, 'tmdb' => TmdbClient::class,
            'sabnzbd' => SabnzbdClient::class, 'nzbget' => NzbgetClient::class, 'tautulli' => TautulliClient::class,
            'deluge' => DelugeClient::class, 'transmission' => TransmissionClient::class, 'bazarr' => BazarrClient::class,
            'tracearr' => TracearrClient::class, 'emby' => EmbyClient::class,
        ];
        $this->clients = [];
        foreach ($classes as $svc => $class) {
            $this->clients[$svc] = $this->pingMock($class, $pings[$svc] ?? null);
        }
        foreach (['radarr' => RadarrClient::class, 'sonarr' => SonarrClient::class] as $type => $class) {
            $perInstance = [];
            foreach (array_keys($byType[$type] ?? []) as $slug) {
                $perInstance[$slug] = $this->pingMock($class, $pings[$type . ':' . $slug] ?? null);
            }
            $this->clients[$type]->method('withInstance')->willReturnCallback(
                fn (ServiceInstance $i) => $perInstance[$i->getSlug()],
            );
        }

        return new HealthService(
            $this->clients['radarr'], $this->clients['sonarr'], $this->clients['prowlarr'],
            $this->clients['jellyseerr'], $this->clients['qbittorrent'], $this->clients['tmdb'],
            config: $config,
            serviceHealthCache: $breaker,
            instances: $provider,
            sabnzbd: $this->clients['sabnzbd'],
            nzbget: $this->clients['nzbget'],
            tautulli: $this->clients['tautulli'],
            statusPool: $pool,
            deluge: $this->clients['deluge'],
            transmission: $this->clients['transmission'],
            bazarr: $this->clients['bazarr'],
            tracearr: $this->clients['tracearr'],
            emby: $this->clients['emby'],
            concurrent: $this->runner,
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     */
    private function pingMock(string $class, bool|\Closure|null $ping): \PHPUnit\Framework\MockObject\MockObject
    {
        $mock = $this->createMock($class);
        if ($ping === null) {
            $mock->expects(self::never())->method('ping');
        } elseif ($ping instanceof \Closure) {
            $mock->expects(self::once())->method('ping')->willReturnCallback($ping);
        } else {
            $mock->expects(self::once())->method('ping')->willReturn($ping);
        }
        return $mock;
    }

    /**
     * The dashboard's services_health loop: warmAll(), then every enabled
     * Radarr/Sonarr instance (an exception → down), then every catalog
     * service (an exception → dropped); null statuses are dropped.
     *
     * @return array<string, array{status: string, latencyMs: ?int}> memo key => status
     */
    private function sweepAll(HealthService $svc): array
    {
        $svc->warmAll();

        $out = [];
        foreach ([ServiceInstance::TYPE_RADARR, ServiceInstance::TYPE_SONARR] as $type) {
            foreach ($this->provider?->getEnabled($type) ?? [] as $inst) {
                try {
                    $s = $svc->statusFor($type, $inst->getSlug());
                } catch (\Throwable) {
                    $s = ['status' => 'down', 'latencyMs' => null];
                }
                if ($s['status'] !== null) {
                    $out[$type . ':' . $inst->getSlug()] = $s;
                }
            }
        }
        foreach (array_keys(HealthCatalog::FLAT_SERVICES) as $service) {
            try {
                $s = $svc->statusFor($service);
            } catch (\Throwable) {
                continue;
            }
            if ($s['status'] !== null) {
                $out[$service] = $s;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array{status: string, latencyMs: ?int}> $statuses
     * @return list<string> "key|status"
     */
    private static function summary(array $statuses): array
    {
        $out = [];
        foreach ($statuses as $key => $s) {
            $out[] = $key . '|' . $s['status'];
        }
        return $out;
    }

    /** A ping that holds a real ~$ms transfer open, then reports up. */
    private static function slowPing(int $ms): \Closure
    {
        return static function () use ($ms): bool {
            ConcurrentCurl::exec(LocalHttp::blackholeHandle($ms));
            return true;
        };
    }

    /**
     * cache.app as FrankenPHP runs it. Since Symfony 8.1 a pool only wraps
     * get() callbacks in LockRegistry outside the cli/phpdbg/embed SAPIs, so
     * under PHPUnit (cli) a plain pool never locks. FrankenPHP reports its own
     * SAPI ("frankenphp", classic and worker mode), so production does lock:
     * install the same wrapper explicitly to model it.
     */
    private static function lockingFilesystemPool(string $dir): FilesystemAdapter
    {
        $pool = new FilesystemAdapter('', 0, $dir);
        $pool->setCallbackWrapper(LockRegistry::compute(...));

        return $pool;
    }

    public function testColdSweepOverlapsThePings(): void
    {
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'sabnzbd_url' => 'http://s', 'sabnzbd_api_key' => 'k', 'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => self::slowPing(400),
            'radarr:r2' => self::slowPing(400),
            'sonarr:s1' => self::slowPing(400),
            'prowlarr'  => self::slowPing(400),
            'tmdb'      => self::slowPing(400),
            'sabnzbd'   => self::slowPing(400),
            'bazarr'    => self::slowPing(400),
        ], ['radarr' => ['r1', 'r2'], 'sonarr' => ['s1']]);

        $t        = hrtime(true);
        $statuses = $this->sweepAll($svc);
        $ms       = (hrtime(true) - $t) / 1e6;

        self::assertCount(7, $statuses);
        // One-at-a-time this is ~2800 ms; overlapped it is ~one ping. The
        // bound sits halfway, so a busy CI runner has room either way.
        self::assertLessThan(1600, $ms, "cold sweep of 7 x 400 ms pings took {$ms} ms");
        foreach ($statuses as $key => $s) {
            // Latency is still each service's OWN round-trip, not the batch total.
            self::assertSame('up', $s['status'], $key);
            self::assertGreaterThanOrEqual(350, $s['latencyMs'], $key);
            self::assertLessThan(750, $s['latencyMs'], $key);
        }
    }

    public function testSweepMatchesTheSerialPath(): void
    {
        $settings = [
            'prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k',
            'tmdb_api_key' => 'k',
            'jellyseerr_url' => '',                                  // unconfigured: never pinged, dropped
            'deluge_url' => 'http://d', 'deluge_enabled' => '0',      // disabled: never pinged, dropped
            'qbittorrent_url' => 'http://q',
            'sabnzbd_url' => 'http://s', 'sabnzbd_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k',
        ];
        $pings = [
            'radarr:r1' => true, 'radarr:r2' => false, 'sonarr:s1' => true,
            'prowlarr' => true, 'tmdb' => false, 'qbittorrent' => true,
            'sabnzbd' => static fn (): bool => throw new \RuntimeException('client blew up'), // computeStatus maps it to down
            'bazarr' => true,
        ];
        $instances = ['radarr' => ['r1', 'r2'], 'sonarr' => ['s1']];

        $this->runner = null;
        $serial = self::summary($this->sweepAll($this->make($settings, $pings, $instances)));

        $this->runner = $this->recordingRunner();
        $concurrent = self::summary($this->sweepAll($this->make($settings, $pings, $instances)));

        self::assertSame([
            'radarr:r1|up', 'radarr:r2|down', 'sonarr:s1|up',
            'tmdb|down', 'prowlarr|up', 'qbittorrent|up', 'sabnzbd|down', 'bazarr|up',
        ], $serial);
        self::assertSame($serial, $concurrent);
        self::assertCount(1, $this->batches);
    }

    public function testWarmAllCoversExactlyWhatTheLoopsAsk(): void
    {
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $svc = $this->make(
            $settings,
            ['radarr:r1' => true, 'radarr:r2' => true, 'sonarr:s1' => true, 'prowlarr' => true, 'tmdb' => true],
            ['radarr' => ['r1', 'r2'], 'sonarr' => ['s1']],
        );

        $svc->warmAll();

        self::assertCount(1, $this->batches);
        $expected = array_merge(['radarr:r1', 'radarr:r2', 'sonarr:s1'], array_keys(HealthCatalog::FLAT_SERVICES));
        $batch    = $this->batches[0];
        sort($expected);
        sort($batch);
        self::assertSame($expected, $batch);

        // Both loops' reads are now memo hits: the ping mocks (expects once)
        // fail the test if any of these pings again.
        $this->sweepAll($svc);
        self::assertTrue($svc->isHealthy('radarr', 'r1'));
        self::assertTrue($svc->isHealthy('prowlarr'));
        self::assertCount(1, $this->batches);
    }

    public function testOnlyPoolMissesAreProbedAndInOneBatch(): void
    {
        $pool     = new ArrayAdapter();
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];

        // An earlier request already cached Prowlarr.
        $this->make($settings, ['prowlarr' => true], pool: $pool)->statusFor('prowlarr');
        $this->batches = [];

        $svc = $this->make($settings, ['radarr:r1' => true, 'sonarr:s1' => false, 'tmdb' => true, 'bazarr' => true],
            ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool);

        self::assertSame(
            ['radarr:r1|up', 'sonarr:s1|down', 'tmdb|up', 'prowlarr|up', 'bazarr|up'],
            self::summary($this->sweepAll($svc)),
        );
        // Unconfigured services ride along (they resolve to null without a
        // ping); the cached one does not.
        self::assertCount(1, $this->batches);
        self::assertContains('radarr:r1', $this->batches[0]);
        self::assertContains('sonarr:s1', $this->batches[0]);
        self::assertContains('tmdb', $this->batches[0]);
        self::assertContains('bazarr', $this->batches[0]);
        self::assertNotContains('prowlarr', $this->batches[0]);
    }

    public function testFewerThanTwoMissesSkipsTheRunner(): void
    {
        $pool     = new ArrayAdapter();
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k'];
        // An earlier request pooled every target but Prowlarr.
        $this->runner = null;
        $warm = $this->make($settings, ['radarr:r1' => true], ['radarr' => ['r1']], pool: $pool);
        foreach (array_keys(HealthCatalog::FLAT_SERVICES) as $service) {
            if ($service !== 'prowlarr') {
                $warm->statusFor($service);
            }
        }
        $warm->statusFor('radarr', 'r1');

        $this->runner = $this->recordingRunner();
        $svc = $this->make($settings, ['prowlarr' => true], ['radarr' => ['r1']], pool: $pool);
        $svc->warmAll();

        self::assertSame([], $this->batches);
        self::assertSame(['radarr:r1|up', 'prowlarr|up'], self::summary($this->sweepAll($svc)));
    }

    public function testNoRunnerKeepsTheSerialPath(): void
    {
        $this->runner = null;
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $svc = $this->make($settings, ['prowlarr' => true, 'tmdb' => true]);

        $svc->warmAll(); // no runner: nothing is probed here

        self::assertSame(['tmdb|up', 'prowlarr|up'], self::summary($this->sweepAll($svc)));
    }

    public function testSweepWorksThroughTheProductionFilesystemPool(): void
    {
        // cache.app is a FilesystemAdapter whose get() runs callbacks under
        // LockRegistry: the sweep lock, the read-only probes and the writes
        // all nest inside it. Prove the round-trip on the real adapter.
        $dir  = sys_get_temp_dir() . '/prismarr-health-pool-' . bin2hex(random_bytes(4));
        $pool = self::lockingFilesystemPool($dir);
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        try {
            $first = $this->sweepAll($this->make($settings, ['radarr:r1' => true, 'prowlarr' => false, 'tmdb' => true], ['radarr' => ['r1']], pool: $pool));
            self::assertCount(1, $this->batches);
            self::assertSame(['radarr:r1|up', 'tmdb|up', 'prowlarr|down'], self::summary($first));

            // Next request: everything pooled → no pings (mocks forbid them), no batch.
            $this->batches = [];
            $second = $this->sweepAll($this->make($settings, [], ['radarr' => ['r1']], pool: $pool));
            self::assertSame(self::summary($first), self::summary($second));
            self::assertSame($first['radarr:r1']['latencyMs'], $second['radarr:r1']['latencyMs']);
            self::assertSame([], $this->batches);
        } finally {
            $pool->clear();
            @rmdir($dir);
        }
    }

    public function testASecondRequestWaitsForAnInFlightSweepInsteadOfReprobing(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('needs pcntl/posix to run two "requests" at once');
        }
        $dir      = sys_get_temp_dir() . '/prismarr-health-pool-' . bin2hex(random_bytes(4));
        $ready    = $dir . '.sweeping';
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child = request A: cold sweep with slow pings. Fresh lock-file
            // handles: inherited ones would share the parent's flock state.
            try {
                LockRegistry::setFiles(LockRegistry::setFiles([]));
                // A probe runs only inside the sweep, i.e. while A holds the
                // sweep lock: its first call tells the parent A is mid-sweep.
                $slow = static function () use ($ready): bool {
                    touch($ready);
                    return self::slowPing(600)();
                };
                $this->sweepAll($this->make($settings, ['radarr:r1' => $slow, 'prowlarr' => $slow, 'tmdb' => $slow], ['radarr' => ['r1']], pool: self::lockingFilesystemPool($dir)));
            } finally {
                posix_kill(getmypid(), SIGKILL); // the child must never return into PHPUnit
            }
        }

        try {
            // Request B arrives while A is mid-sweep (however slow the runner is to get A there).
            $deadline = hrtime(true) + 10_000_000_000;
            while (!file_exists($ready) && hrtime(true) < $deadline) {
                usleep(5_000);
            }
            self::assertFileExists($ready, 'request A never started its sweep');
            $t        = hrtime(true);
            $statuses = $this->sweepAll($this->make($settings, [], ['radarr' => ['r1']], pool: self::lockingFilesystemPool($dir)));
            $ms       = (hrtime(true) - $t) / 1e6;

            // B pinged nothing (mocks forbid it), ran no batch, waited for A
            // and served A's verdicts.
            self::assertSame(['radarr:r1|up', 'tmdb|up', 'prowlarr|up'], self::summary($statuses));
            self::assertSame([], $this->batches);
            self::assertGreaterThan(200, $ms, "B returned after {$ms} ms: it did not wait for A's sweep");
        } finally {
            pcntl_waitpid($pid, $status);
            (new FilesystemAdapter('', 0, $dir))->clear();
            @rmdir($dir);
            @unlink($ready);
        }
    }

    public function testWarmCacheMakesNoBatch(): void
    {
        $pool     = new ArrayAdapter();
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $this->sweepAll($this->make($settings, ['prowlarr' => true, 'tmdb' => true], pool: $pool));
        $this->batches = [];

        $this->sweepAll($this->make($settings, [], pool: $pool));

        self::assertSame([], $this->batches);
    }

    /** A fully cached call must not queue behind another request's sweep lock. */
    public function testAWarmCallNeverTouchesTheSweepLock(): void
    {
        $keys = [];
        $pool = new class ($keys) extends ArrayAdapter {
            /** @param list<string> $keys */
            public function __construct(private array &$keys) { parent::__construct(); }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                $this->keys[] = $key;

                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $pings    = ['radarr:r1' => true, 'sonarr:s1' => true, 'prowlarr' => true, 'tmdb' => true];
        $this->sweepAll($this->make($settings, $pings, ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool)); // cold: sweeps
        $keys = [];

        $this->sweepAll($this->make($settings, [], ['radarr' => ['r1'], 'sonarr' => ['s1']], pool: $pool)); // warm: no ping may run

        self::assertSame([], array_values(array_filter($keys, static fn (string $k): bool => str_contains($k, 'sweep_lock'))));
    }

    /**
     * Work a probe does synchronously before its transfer (the SSRF guard's
     * DNS lookup in Bazarr/Tautulli) blocks the whole multi loop. Those
     * probes start FIRST, so the stall happens before any other service's
     * clock starts: healthy services are not charged for it.
     */
    public function testASynchronousStallInOneProbeIsNotChargedToTheOthers(): void
    {
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => self::slowPing(300),
            'sonarr:s1' => self::slowPing(300),
            'prowlarr'  => self::slowPing(300),
            'tmdb'      => self::slowPing(300),
            'bazarr'    => static function (): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                ConcurrentCurl::exec(LocalHttp::blackholeHandle(100));
                return true;
            },
        ], ['radarr' => ['r1'], 'sonarr' => ['s1']]);

        $statuses = $this->sweepAll($svc);
        self::assertCount(5, $statuses);
        foreach ($statuses as $key => $s) {
            if ($key === 'bazarr') {
                continue;
            }
            self::assertSame('up', $s['status'], $key . ' must not be marked slow by another probe\'s stall');
            self::assertLessThan(750, $s['latencyMs'], $key);
        }
    }

    /**
     * A synchronous stall in a probe that comes AFTER healthy ones in the
     * catalog (Emby, after Radarr/Sonarr/Prowlarr) must neither time out their
     * transfers (CURLE_OPERATION_TIMEDOUT would read as "down") nor count in
     * their latency.
     */
    public function testAStallInALaterProbeNeitherTimesOutNorSlowsEarlierOnes(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }
        // A real transfer whose total timeout (400 ms) is far below the stall.
        $ping = static function () use ($base): bool {
            $ch = LocalHttp::serverHandle($base, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 400);

            return ConcurrentCurl::exec($ch) !== false;
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k',
            'emby_url' => 'http://e', 'emby_api_key' => 'k'];
        $svc = $this->make($settings, [
            'radarr:r1' => $ping,
            'sonarr:s1' => $ping,
            'prowlarr'  => $ping,
            'emby'      => static function () use ($ping): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                return $ping();
            },
        ], ['radarr' => ['r1'], 'sonarr' => ['s1']]);

        $statuses = $this->sweepAll($svc);
        self::assertCount(4, $statuses);
        foreach ($statuses as $key => $s) {
            if ($key === 'emby') {
                continue;
            }
            self::assertSame('up', $s['status'], $key . ' must not be timed out or slowed by Emby\'s stall');
            self::assertLessThan(750, $s['latencyMs'], $key);
        }
    }

    /**
     * Ordering only protects probes started AFTER a stall. Tautulli (in the
     * sync-setup group, before Bazarr) must not time out while Bazarr's
     * blocking lookup runs; only its latency may include the stall.
     */
    public function testAStallInTheSetupGroupDoesNotTimeOutAnEarlierMemberOfIt(): void
    {
        $base = LocalHttp::serverUrl();
        if ($base === null) {
            self::markTestSkipped('PHP built-in server unavailable here');
        }
        $ping = static function () use ($base): bool {
            $ch = LocalHttp::serverHandle($base, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 400);

            return ConcurrentCurl::exec($ch) !== false;
        };
        $settings = ['tautulli_url' => 'http://t', 'tautulli_api_key' => 'k',
            'bazarr_url' => 'http://b', 'bazarr_api_key' => 'k'];
        $svc = $this->make($settings, [
            'tautulli' => $ping,
            'bazarr'   => static function () use ($ping): bool {
                usleep(900_000); // a blocking DNS lookup before the transfer
                return $ping();
            },
        ]);

        $statuses = $this->sweepAll($svc);
        self::assertCount(2, $statuses);
        self::assertNotSame('down', $statuses['tautulli']['status'], 'Tautulli\'s transfer must not time out during Bazarr\'s stall');
        self::assertNotSame('down', $statuses['bazarr']['status']);
    }

    public function testAThrowingProbeFallsBackToTheSerialResult(): void
    {
        // statusFor() itself throwing (here: the "configured" lookup blows up)
        // inside the runner: the sweep skips it, statusFor() re-runs it the
        // usual way and the loop maps it exactly as on the serial path.
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $hook = static fn (string $t) => throw new \RuntimeException('db gone');

        $this->runner = null;
        $serial = self::summary($this->sweepAll($this->make($settings, ['prowlarr' => true, 'tmdb' => true], ['radarr' => ['r1']], instancesHook: $hook)));

        $this->runner = $this->recordingRunner();
        $concurrent = self::summary($this->sweepAll($this->make($settings, ['prowlarr' => true, 'tmdb' => true], ['radarr' => ['r1']], instancesHook: $hook)));

        self::assertSame(['radarr:r1|down', 'tmdb|up', 'prowlarr|up'], $serial);
        self::assertSame($serial, $concurrent);
    }

    public function testAnOpenBreakerIsNotPingedBySweep(): void
    {
        $breaker = $this->createMock(ServiceHealthCache::class);
        $breaker->method('isDown')->willReturnCallback(static fn (string $s, ?string $slug = null): bool => $s === 'prowlarr');
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        // Prowlarr has no ping entry: its mock forbids any call.
        $statuses = $this->sweepAll($this->make($settings, ['radarr:r1' => true, 'tmdb' => true], ['radarr' => ['r1']], breaker: $breaker));

        self::assertSame(['radarr:r1|up', 'tmdb|up', 'prowlarr|degraded'], self::summary($statuses));
        self::assertCount(1, $this->batches);
    }

    public function testPoolFailureFallsBackToSerial(): void
    {
        $pool = new class extends ArrayAdapter {
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if (str_ends_with($key, 'sweep_lock')) {
                    throw new \RuntimeException('cache backend down');
                }
                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        $statuses = $this->sweepAll($this->make($settings, ['radarr:r1' => true, 'prowlarr' => false, 'tmdb' => true], ['radarr' => ['r1']], pool: $pool));

        self::assertSame(['radarr:r1|up', 'tmdb|up', 'prowlarr|down'], self::summary($statuses));
        self::assertSame([], $this->batches);
    }

    public function testAPoolWriteFailureKeepsTheSweptResults(): void
    {
        // Every status key is read twice by the sweep (the read-only pass,
        // then again under the lock) and written once. Fail every write: the
        // probes already ran, so their results must be kept for this request
        // instead of being thrown away and re-pinged (the mocks allow one
        // ping each).
        $pool = new class extends ArrayAdapter {
            /** @var array<string, int> */
            private array $calls = [];

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if (str_contains($key, 'health.status.') && !str_ends_with($key, 'sweep_lock')
                    && ($this->calls[$key] = ($this->calls[$key] ?? 0) + 1) === 3) {
                    throw new \RuntimeException('cache backend full');
                }
                return parent::get($key, $callback, $beta, $metadata);
            }
        };
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];

        $statuses = $this->sweepAll($this->make($settings, ['radarr:r1' => true, 'prowlarr' => false, 'tmdb' => true], ['radarr' => ['r1']], pool: $pool));

        self::assertSame(['radarr:r1|up', 'tmdb|up', 'prowlarr|down'], self::summary($statuses));
        self::assertCount(1, $this->batches);
    }

    public function testTopbarEndpointSweepsOnce(): void
    {
        // /api/health/services reads every service and instance once; the
        // cold sweep covers them all in one batch and the reads are memo hits.
        $settings = ['prowlarr_url' => 'http://p', 'prowlarr_api_key' => 'k', 'tmdb_api_key' => 'k'];
        $health   = $this->make($settings, ['radarr:r1' => true, 'radarr:r2' => false, 'prowlarr' => true, 'tmdb' => false],
            ['radarr' => ['r1', 'r2']]);

        $controller = new HealthController();
        $checker    = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(false);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(fn (string $id) => $id === 'security.authorization_checker' ? $checker : null);
        $controller->setContainer($container);

        self::assertNotNull($this->provider);
        $payload = json_decode((string) $controller->servicesHealth($health, $this->provider)->getContent(), true);

        self::assertCount(1, $this->batches);
        self::assertContains('radarr:r1', $this->batches[0]);
        self::assertContains('prowlarr', $this->batches[0]);
        self::assertTrue($payload['services']['prowlarr']);
        self::assertFalse($payload['services']['tmdb']);
        self::assertNull($payload['services']['jellyseerr']);
        self::assertFalse($payload['services']['radarr']); // AND of r1 (up) and r2 (down)
        self::assertSame([true, false], array_column($payload['instances']['radarr'], 'state'));
        self::assertSame(2, $payload['ok']);
        self::assertSame(4, $payload['total']);
    }
}
