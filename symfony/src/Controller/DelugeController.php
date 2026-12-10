<?php

namespace App\Controller;

use App\Controller\Concerns\ApiClientErrorTrait;
use App\Service\ConfigService;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\TorrentResolverService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use App\Service\HealthService;

#[IsGranted('ROLE_ADMIN')]
#[Route('/deluge', name: 'app_deluge_')]
class DelugeController extends AbstractController
{
    use ApiClientErrorTrait;

    public function __construct(
        private readonly DelugeClient $deluge,
        private readonly TorrentResolverService $resolver,
        private readonly ConfigService $config,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        // Optional: Gluetun VPN card. Last and nullable so callers that predate it still build.
        private readonly ?GluetunClient $gluetun = null,
    ) {}

    /**
     * Gluetun VPN card data, or null when Gluetun is not configured (no card).
     * Gluetun being down or refusing the login still yields a card (ok=false),
     * so the admin sees a red dot instead of a card that silently vanished.
     *
     * @return array<string, mixed>|null
     */
    private function vpnCard(): ?array
    {
        if ($this->gluetun === null || ($this->config->get('gluetun_url') ?? '') === '') {
            return null;
        }
        $summary = $this->gluetun->getSummary();

        $delugePort = null;
        try {
            $delugePort = $this->deluge->getListenPort();
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge getListenPort failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
        $forwarded = $summary['forwarded_port'] ?? null;

        return array_merge($summary, [
            'configured'  => true,
            'deluge_port' => $delugePort,
            'port_sync'   => $forwarded !== null && $delugePort !== null ? $forwarded === $delugePort : null,
        ]);
    }

    /** Polled every 30 s by the VPN card. */
    #[Route('/api/vpn', name: 'api_vpn', methods: ['GET'])]
    public function apiVpn(): JsonResponse
    {
        try {
            return $this->json($this->vpnCard() ?? ['configured' => false]);
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge VPN card failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            return $this->json(['configured' => true, 'ok' => false, 'port_sync' => null]);
        }
    }

    /** Lightweight endpoint for the global poll (sidebar badge + toasts). */
    #[Route('/api/poll-summary', name: 'api_poll_summary', methods: ['GET'])]
    public function apiPollSummary(): JsonResponse
    {
        try {
            $torrents = $this->deluge->getTorrents();
            if ($torrents === [] && $this->clientFailed($this->deluge)) {
                return $this->jsonClientError('Deluge', $this->deluge, 'unreachable', 502); // C1
            }
            $active   = 0;
            $items    = [];
            foreach ($torrents as $t) {
                $state = $t['state'] ?? '';
                if ($state === 'downloading') $active++;
                if (in_array($state, ['completed', 'error', 'downloading', 'seeding'], true)) {
                    $items[] = [
                        'hash'  => $t['hash'] ?? '',
                        'state' => $state,
                        'name'  => $t['name'] ?? '—',
                        'size'  => (int) ($t['size'] ?? 0),
                    ];
                }
            }
            return $this->json(['active' => $active, 'items' => $items]);
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge poll-summary failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Main page
    // ══════════════════════════════════════════════════════════════════════════

    #[Route('', name: 'index')]
    public function index(): Response
    {
        $torrents   = [];
        $stats      = [];
        $categories = [];
        $error      = false;

        try {
            if ($this->deluge->getVersion() === null) {
                $error = true;
            } else {
                $all      = $this->deluge->getTorrents();
                $torrents = array_slice($all, 0, 50);
                $stats    = $this->deluge->getStats($all);
                // Labels shaped like qBit categories (name => {savePath}) so the
                // copied template's category sidebar works untouched.
                $categories = array_fill_keys($this->deluge->getLabels(), ['savePath' => '']);
            }
        } catch (\Throwable $e) {
            $error = true;
            $this->logger->warning('Deluge index failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        $vpn = null;
        try {
            $vpn = $this->vpnCard();
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge VPN card failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        return $this->render('deluge/index.html.twig', [
            'torrents'    => $torrents,
            'stats'       => $stats,
            'categories'  => $categories,
            'error'       => $error,
            'vpn'         => $vpn,
            'service_url' => $this->config->get('deluge_url'),
        ]);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  JSON API — real-time refresh
    // ══════════════════════════════════════════════════════════════════════════

    #[Route('/api/torrents', name: 'api_torrents', methods: ['GET'])]
    public function apiTorrents(Request $request): JsonResponse
    {
        try {
            $page     = max(1, (int) $request->query->get('page', 1));
            $perPage  = max(1, min(500, (int) $request->query->get('perPage', 50)));
            $filter   = (string) $request->query->get('filter', 'all');
            $search   = trim((string) $request->query->get('search', ''));
            $category = trim((string) $request->query->get('category', ''));
            $sort     = (string) $request->query->get('sort', 'added');
            $desc     = $request->query->get('desc', '1') === '1';

            $all   = $this->deluge->getTorrents();
            if ($all === [] && $this->clientFailed($this->deluge)) {
                return $this->jsonClientError('Deluge', $this->deluge, 'unreachable', 502); // C1: an outage is not an empty list
            }
            $stats = $this->deluge->getStats($all);

            if ($filter === 'active') {
                $all = array_values(array_filter($all, fn($t) => ($t['dlspeed'] ?? 0) > 0 || ($t['upspeed'] ?? 0) > 0));
            } elseif ($filter === 'completed') {
                $all = array_values(array_filter($all, fn($t) => ($t['progress'] ?? 0) >= 100));
            } elseif ($filter !== 'all') {
                $all = array_values(array_filter($all, fn($t) => $t['state'] === $filter));
            }
            if ($category !== '') {
                $all = array_values(array_filter($all, fn($t) => ($t['category'] ?? '') === $category));
            }
            if ($search !== '') {
                $needle = mb_strtolower($search);
                $all = array_values(array_filter($all, fn($t) => str_contains(mb_strtolower($t['name'] ?? ''), $needle)));
            }

            $sortKey = match ($sort) {
                'name'      => 'name',
                'size'      => 'size',
                'progress'  => 'progress',
                'dlspeed'   => 'dlspeed',
                'upspeed'   => 'upspeed',
                'ratio'     => 'ratio',
                'uploaded'  => 'uploaded',
                'completed' => 'completion_on',
                'seeds'     => 'num_seeds',
                'category'  => 'category',
                default     => 'added_on',
            };
            usort($all, function ($a, $b) use ($sortKey, $desc) {
                $va = $a[$sortKey] ?? 0;
                $vb = $b[$sortKey] ?? 0;
                if ($sortKey === 'name' || $sortKey === 'category') {
                    return $desc ? strcmp((string) $vb, (string) $va) : strcmp((string) $va, (string) $vb);
                }
                return $desc ? ($vb <=> $va) : ($va <=> $vb);
            });

            $total      = count($all);
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page       = min($page, $totalPages);
            $slice      = array_slice($all, ($page - 1) * $perPage, $perPage);

            return $this->json([
                'torrents'   => $slice,
                'stats'      => $stats,
                'pagination' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'totalPages' => $totalPages],
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge torrents listing failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }

    /** Resolve a torrent to its Radarr movie / Sonarr series — same service the qBit tab uses. */
    #[Route('/api/resolve/{pipeline}/{hash}', name: 'api_resolve', methods: ['GET'], requirements: ['pipeline' => 'radarr|sonarr', 'hash' => '[a-fA-F0-9]{40}'])]
    public function apiResolve(string $pipeline, string $hash): JsonResponse
    {
        try {
            $torrent = null;
            foreach ($this->deluge->getTorrents() as $t) {
                if (($t['hash'] ?? '') === $hash) { $torrent = $t; break; }
            }
            if (!$torrent) return $this->json(['found' => false, 'error' => $this->translator->trans('deluge.api.torrent_not_found')], 404);

            return $this->json($this->resolver->resolve($pipeline, $torrent['name'] ?? ''));
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge torrent resolve failed', ['pipeline' => $pipeline, 'hash' => $hash, 'exception' => $e::class, 'message' => $e->getMessage()]);
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }

    #[Route('/api/torrent/{hash}', name: 'api_torrent_detail', methods: ['GET'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function apiTorrentDetail(string $hash): JsonResponse
    {
        try {
            $detail = $this->deluge->getTorrentDetail($hash);
            if ($detail === null) {
                return $this->json(['error' => $this->translator->trans('deluge.api.torrent_not_found')], 404);
            }
            return $this->json($detail);
        } catch (\Throwable $e) {
            $this->logger->warning('Deluge torrent detail failed', ['hash' => $hash, 'exception' => $e::class, 'message' => $e->getMessage()]);
            return $this->json(['error' => $e->getMessage()], 500);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Single-item actions
    // ══════════════════════════════════════════════════════════════════════════

    #[Route('/api/torrent/{hash}/pause', name: 'api_pause', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function pause(string $hash): JsonResponse
    {
        $ok = $this->deluge->pauseTorrents([$hash]);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/resume', name: 'api_resume', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function resume(string $hash): JsonResponse
    {
        $ok = $this->deluge->resumeTorrents([$hash]);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/delete', name: 'api_delete', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function delete(Request $request, string $hash): JsonResponse
    {
        $deleteFiles = (bool) ($request->toArray()['deleteFiles'] ?? false);
        $ok = $this->deluge->deleteTorrents([$hash], $deleteFiles);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/recheck', name: 'api_recheck', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function recheck(string $hash): JsonResponse
    {
        $ok = $this->deluge->recheckTorrents([$hash]);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/reannounce', name: 'api_reannounce', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function reannounce(string $hash): JsonResponse
    {
        $ok = $this->deluge->reannounceTorrents([$hash]);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/location', name: 'api_set_location', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function setLocation(Request $request, string $hash): JsonResponse
    {
        $location = trim((string) ($request->toArray()['location'] ?? ''));
        if ($location === '') return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.empty_location')], 400);
        $ok = $this->deluge->setTorrentLocation($hash, $location);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/torrent/{hash}/limit', name: 'api_set_limit', methods: ['POST'], requirements: ['hash' => '[a-fA-F0-9]{40}'])]
    public function setLimit(Request $request, string $hash): JsonResponse
    {
        $data = $request->toArray();
        $ok = true;
        if (isset($data['dl'])) $ok = $ok && $this->deluge->setTorrentDownloadLimit([$hash], (int) $data['dl']);
        if (isset($data['up'])) $ok = $ok && $this->deluge->setTorrentUploadLimit([$hash], (int) $data['up']);
        return $this->json(['ok' => $ok]);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Bulk actions
    // ══════════════════════════════════════════════════════════════════════════

    /** Deluge hashes are exactly 40 hex chars — no 'all' sentinel (unlike qBit). */
    private static function sanitizeHashes(mixed $raw): array
    {
        if (!is_array($raw)) return [];
        return array_values(array_filter($raw, static fn($h) => is_string($h)
            && preg_match('/^[a-fA-F0-9]{40}$/', $h) === 1
        ));
    }

    #[Route('/api/bulk/pause', name: 'api_bulk_pause', methods: ['POST'])]
    public function bulkPause(Request $request): JsonResponse
    {
        $hashes = self::sanitizeHashes($request->toArray()['hashes'] ?? []);
        if (empty($hashes)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.no_valid_hash')], 400);
        $ok = $this->deluge->pauseTorrents($hashes);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/bulk/resume', name: 'api_bulk_resume', methods: ['POST'])]
    public function bulkResume(Request $request): JsonResponse
    {
        $hashes = self::sanitizeHashes($request->toArray()['hashes'] ?? []);
        if (empty($hashes)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.no_valid_hash')], 400);
        $ok = $this->deluge->resumeTorrents($hashes);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/bulk/delete', name: 'api_bulk_delete', methods: ['POST'])]
    public function bulkDelete(Request $request): JsonResponse
    {
        $data        = $request->toArray();
        $hashes      = self::sanitizeHashes($data['hashes'] ?? []);
        $deleteFiles = (bool) ($data['deleteFiles'] ?? false);
        if (empty($hashes)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.no_valid_hash')], 400);
        $ok = $this->deluge->deleteTorrents($hashes, $deleteFiles);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/bulk/recheck', name: 'api_bulk_recheck', methods: ['POST'])]
    public function bulkRecheck(Request $request): JsonResponse
    {
        $hashes = self::sanitizeHashes($request->toArray()['hashes'] ?? []);
        if (empty($hashes)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.no_valid_hash')], 400);
        $ok = $this->deluge->recheckTorrents($hashes);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/pause-all', name: 'api_pause_all', methods: ['POST'])]
    public function pauseAll(): JsonResponse
    {
        $ok = $this->deluge->pauseAll();
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    #[Route('/api/resume-all', name: 'api_resume_all', methods: ['POST'])]
    public function resumeAll(): JsonResponse
    {
        $ok = $this->deluge->resumeAll();
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Add torrent
    // ══════════════════════════════════════════════════════════════════════════

    #[Route('/api/add', name: 'api_add', methods: ['POST'])]
    public function addTorrent(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $urls     = (string) ($data['urls'] ?? '');
        $savepath = isset($data['savepath']) && $data['savepath'] !== '' ? (string) $data['savepath'] : null;
        $paused   = (bool) ($data['paused'] ?? false);

        if ($urls === '') return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.invalid_url')], 400);

        $violation = self::validateTorrentUrlsStatic($urls);
        if ($violation !== null) {
            $key = $violation === 'forbidden_host' ? 'deluge.upload.forbidden_host' : 'deluge.upload.invalid_url';
            return $this->json(['ok' => false, 'error' => $this->translator->trans($key)], 400);
        }

        $ok = $this->deluge->addTorrentFromUrl($urls, $savepath, $paused);
        return $ok ? $this->json(['ok' => true]) : $this->jsonClientError('Deluge', $this->deluge);
    }

    /**
     * SSRF guard — same policy as QBittorrentController::validateTorrentUrls
     * (deluge-web fetches whichever URL we hand it): http(s)/magnet only,
     * cloud metadata hosts blocked, LAN allowed. Static + translator-free so
     * it unit-tests without a container; returns a violation marker
     * ('invalid_url' | 'forbidden_host'), null when safe.
     */
    private static function validateTorrentUrlsStatic(string $raw): ?string
    {
        $blockedHosts = [
            '169.254.169.254',
            'fd00:ec2::254',
            'metadata.google.internal',
            'metadata.goog',
            'metadata.azure.com',
            'metadata.azure.net',
        ];

        foreach (preg_split('/[\r\n|]+/', trim($raw)) as $url) {
            $url = trim($url);
            if ($url === '') continue;
            if (stripos($url, 'magnet:') === 0) continue;

            $parts = parse_url($url);
            $scheme = strtolower($parts['scheme'] ?? '');
            if (!in_array($scheme, ['http', 'https'], true)) {
                return 'invalid_url';
            }
            $host = strtolower(trim($parts['host'] ?? '', '[]'));
            if ($host === '') {
                return 'invalid_url';
            }
            if (in_array($host, $blockedHosts, true)) {
                return 'forbidden_host';
            }
            // DC-10 (review 2026-11-06): the literal list above misses other
            // spellings of the metadata address (decimal or hex IPv4, an
            // IPv4-mapped IPv6 literal, a trailing dot, a DNS name pointing at
            // it). The shared guard the Usenet add box uses resolves the host
            // and catches them; LAN addresses stay allowed.
            $reason = HealthService::urlBlockedReason($url);
            if ($reason !== null) {
                return $reason === 'link-local' ? 'forbidden_host' : 'invalid_url';
            }
        }
        return null;
    }

    /** Upload one or more .torrent files (multipart/form-data). */
    #[Route('/api/add-file', name: 'api_add_file', methods: ['POST'])]
    public function addTorrentFile(Request $request): JsonResponse
    {
        $uploaded = $request->files->all()['torrents'] ?? [];
        if (!is_array($uploaded)) $uploaded = [$uploaded];
        $uploaded = array_filter($uploaded);

        if (empty($uploaded)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.no_file')], 400);

        $files = [];
        foreach ($uploaded as $file) {
            /** @var \Symfony\Component\HttpFoundation\File\UploadedFile $file */
            if (!$file->isValid()) continue;
            if ($file->getSize() > 10 * 1024 * 1024) {
                return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.too_large')], 400);
            }
            if (strtolower($file->getClientOriginalExtension()) !== 'torrent') {
                return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.invalid_format')], 400);
            }
            $content = file_get_contents($file->getPathname());
            if ($content === false || $content === '') {
                return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.unreadable')], 400);
            }
            // Bencoded torrent: starts with 'd' + contains "info"/"announce" early
            if (!str_starts_with($content, 'd') || (!str_contains(substr($content, 0, 4096), 'info') && !str_contains(substr($content, 0, 4096), 'announce'))) {
                return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.upload.invalid_format')], 400);
            }
            $origName  = $file->getClientOriginalName() ?: 'upload.torrent';
            $cleanName = basename(str_replace("\0", '', $origName));
            $files[] = ['content' => $content, 'name' => $cleanName !== '' ? $cleanName : 'upload.torrent'];
        }

        if (empty($files)) return $this->json(['ok' => false, 'error' => $this->translator->trans('deluge.api.no_valid_file')], 400);

        $savepath = $request->request->get('savepath') ?: null;
        $paused   = $request->request->get('paused') === 'true';

        $ok = $this->deluge->addTorrentFromFiles($files, $savepath, $paused);
        return $ok
            ? $this->json(['ok' => true, 'count' => count($files)])
            : $this->jsonClientError('Deluge', $this->deluge);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Global speed limits
    // ══════════════════════════════════════════════════════════════════════════

    #[Route('/api/global-limit', name: 'api_global_limit', methods: ['POST'])]
    public function setGlobalLimit(Request $request): JsonResponse
    {
        $data = $request->toArray();
        $ok = true;
        if (isset($data['dl'])) $ok = $ok && $this->deluge->setGlobalDownloadLimit((int) $data['dl']);
        if (isset($data['up'])) $ok = $ok && $this->deluge->setGlobalUploadLimit((int) $data['up']);
        return $this->json(['ok' => $ok]);
    }
}
