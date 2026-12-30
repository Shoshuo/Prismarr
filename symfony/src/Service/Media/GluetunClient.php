<?php

namespace App\Service\Media;

use App\Service\ConfigService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Client for the Gluetun control API (HTTP Control Server).
 * Optional service — if `gluetun.url` is not configured, calls return null
 * without exception (Gluetun is not required to use Prismarr).
 * Docs: https://github.com/qdm12/gluetun-wiki/blob/main/setup/advanced/control-server.md
 */
class GluetunClient implements ResetInterface
{
    /** Short cache for /publicip/ip (rarely changes, but it's a light call). */
    private ?array $publicIpCache = null;
    private float  $publicIpCacheAt = 0.0;
    private const PUBLIC_IP_TTL = 30.0;

    /** VPN status cache (running/stopped) — stable across VPN reconnections. */
    private ?string $statusCache = null;
    private float   $statusCacheAt = 0.0;
    private const STATUS_TTL = 10.0;

    /** Forwarded port cache (may change on every VPN reconnection but rarely does). */
    private ?int $portCache = null;
    private float $portCacheAt = 0.0;
    private const PORT_TTL = 10.0;

    /**
     * Why the last get() failed, and the failures behind a null public IP /
     * forwarded port (see getSummary()). Shape: {error, http}.
     *
     * @var array{error: string, http: ?int}|null
     */
    private ?array $lastFailure = null;
    /** @var array{error: string, http: ?int}|null */
    private ?array $publicIpFailure = null;
    /** @var array{error: string, http: ?int}|null */
    private ?array $portFailure = null;

    private ?string $baseUrl = null;
    private string $apiKey = '';
    private string $username = '';
    private string $password = '';
    private bool $configLoaded = false;

    /** Off for "Test connection" copies (withOverrides), like every other service's Test probe. */
    private bool $followRedirects = true;

    public function __construct(
        private readonly ConfigService $config,
        private readonly LoggerInterface $logger,
    ) {}

    private function ensureConfig(): void
    {
        if ($this->configLoaded) return;
        $this->baseUrl  = $this->config->get('gluetun_url');
        $this->apiKey   = $this->config->get('gluetun_api_key') ?? '';
        $this->username = $this->config->get('gluetun_user') ?? '';
        $this->password = $this->config->get('gluetun_password') ?? '';
        $this->configLoaded = true;
    }

    /**
     * A copy that talks to Gluetun with the values typed in Settings, for the
     * "Test connection" button (before they're saved). Keys absent or empty
     * in $overrides keep their saved value; this client is left untouched.
     *
     * Security: when the typed URL points at another origin than the saved
     * one, the saved API key / username / password are NOT carried over —
     * only what was typed goes to the new host. Redirects aren't followed.
     *
     * @param array<string, ?string> $overrides gluetun_url / gluetun_api_key / gluetun_user / gluetun_password
     */
    public function withOverrides(array $overrides): static
    {
        $this->ensureConfig();
        $copy = clone $this;
        $copy->publicIpCache = null;
        $copy->statusCache   = null;
        $copy->portCache     = null;
        $copy->lastFailure = $copy->publicIpFailure = $copy->portFailure = null;
        $copy->followRedirects = false;

        $typed = static fn (string $key): ?string => ($overrides[$key] ?? '') !== '' ? (string) $overrides[$key] : null;
        $copy->baseUrl = $typed('gluetun_url') ?? $this->baseUrl;
        $sameOrigin = self::origin((string) $copy->baseUrl) === self::origin((string) $this->baseUrl);
        $secret = static fn (string $key, string $saved): string => $typed($key) ?? ($sameOrigin ? $saved : '');
        $copy->apiKey   = $secret('gluetun_api_key', $this->apiKey);
        $copy->username = $secret('gluetun_user', $this->username);
        $copy->password = $secret('gluetun_password', $this->password);
        return $copy;
    }

    /** scheme://host:port, lower-cased, default port filled in — '' when unparsable. */
    private static function origin(string $url): string
    {
        $p = parse_url(trim($url));
        if (!is_array($p) || !isset($p['host'])) {
            return '';
        }
        $scheme = strtolower($p['scheme'] ?? 'http');
        $port   = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($p['host']) . ':' . $port;
    }

    public function reset(): void
    {
        $this->configLoaded    = false;
        $this->baseUrl         = null;
        $this->apiKey          = '';
        $this->username        = '';
        $this->password        = '';
        $this->publicIpCache   = null;
        $this->publicIpCacheAt = 0.0;
        $this->statusCache     = null;
        $this->statusCacheAt   = 0.0;
        $this->portCache       = null;
        $this->portCacheAt     = 0.0;
        $this->lastFailure     = null;
        $this->publicIpFailure = null;
        $this->portFailure     = null;
    }

    /**
     * Returns public IP + location + organization (VPN provider).
     * Format: { public_ip, region, country, city, organization, ... }
     */
    public function getPublicIp(): ?array
    {
        $now = microtime(true);
        if ($this->publicIpCache !== null && ($now - $this->publicIpCacheAt) < self::PUBLIC_IP_TTL) {
            return $this->publicIpCache;
        }

        $data = $this->get('/v1/publicip/ip');
        if ($data === null) {
            $this->publicIpFailure = $this->lastFailure;
            return $this->publicIpCache;
        }

        $this->publicIpFailure = null;
        $this->publicIpCache   = $data;
        $this->publicIpCacheAt = $now;
        return $data;
    }

    /**
     * VPN status — 'running', 'stopped', 'crashed'.
     * Uses the unified /v1/vpn/status (protocol-agnostic, Gluetun v3.40+), then
     * falls back to the legacy /v1/openvpn/status for pre-v3.40 OpenVPN installs.
     * 10s cache (avoids sequential cURL requests on every /api/vpn).
     */
    public function getVpnStatus(): ?string
    {
        $now = microtime(true);
        if ($this->statusCache !== null && ($now - $this->statusCacheAt) < self::STATUS_TTL) {
            return $this->statusCache;
        }

        foreach ($this->statusPaths() as $path) {
            $data = $this->get($path);
            if ($data !== null && isset($data['status'])) {
                $this->statusCache   = (string)$data['status'];
                $this->statusCacheAt = $now;
                return $this->statusCache;
            }
        }
        return $this->statusCache;
    }

    private function statusPaths(): array
    {
        return ['/v1/vpn/status', '/v1/openvpn/status'];
    }

    /**
     * Port forwarded by the VPN provider (the one Gluetun should push to qBit via port-update).
     * Gluetun v3.40+ exposes the unified /v1/portforward (protected by default — HTTP_CONTROL_SERVER_AUTH_CONFIG_FILEPATH config required).
     * Falls back to the legacy /v1/openvpn/portforwarded endpoint.
     * 10s cache.
     */
    public function getForwardedPort(): ?int
    {
        $now = microtime(true);
        if ($this->portCache !== null && ($now - $this->portCacheAt) < self::PORT_TTL) {
            return $this->portCache;
        }

        $failures = [];
        foreach ($this->portPaths() as $path) {
            $data = $this->get($path);
            if ($data !== null && isset($data['port'])) {
                $this->portFailure = null;
                // {"port":0} = port forwarding is off in Gluetun: no port, not port 0.
                $port = (int) $data['port'];
                $this->portCache   = $port > 0 ? $port : null;
                $this->portCacheAt = $now;
                return $this->portCache;
            }
            if ($this->lastFailure !== null) {
                $failures[] = $this->lastFailure;
            }
        }
        $this->portFailure = self::mostTelling($failures);
        return $this->portCache;
    }

    /**
     * Of several failed attempts (unified path, then legacy fallback), the one
     * that best explains the outcome: a refused login, then no connection,
     * then the first HTTP error. A legacy 404 must not hide a unified 401.
     *
     * @param list<array{error: string, http: ?int}> $failures
     * @return array{error: string, http: ?int}|null
     */
    private static function mostTelling(array $failures): ?array
    {
        foreach (['auth', 'unreachable'] as $kind) {
            foreach ($failures as $f) {
                if ($f['error'] === $kind) {
                    return $f;
                }
            }
        }
        return $failures[0] ?? null;
    }

    private function portPaths(): array
    {
        return ['/v1/portforward', '/v1/openvpn/portforwarded'];
    }

    /**
     * Full aggregate ready for the UI.
     *
     * `error` says why `ok` is false: 'auth' (Gluetun answered 401/403: wrong
     * credentials, or the role doesn't allow the route), 'unreachable' (no
     * HTTP answer) or 'http' (any other status, in `http`). `port_error` is
     * the same for the forwarded-port routes, which a role can refuse while
     * allowing the IP route.
     */
    public function getSummary(): array
    {
        $ip     = $this->getPublicIp();
        $status = $this->getVpnStatus();
        $port   = $this->getForwardedPort();
        return [
            'ok'             => $ip !== null,
            'error'          => $ip === null ? ($this->publicIpFailure['error'] ?? null) : null,
            'http'           => $ip === null ? ($this->publicIpFailure['http'] ?? null) : null,
            'status'         => $status,
            'public_ip'      => $ip['public_ip'] ?? null,
            'country'        => $ip['country'] ?? null,
            'city'           => $ip['city'] ?? null,
            'region'         => $ip['region'] ?? null,
            'organization'   => $ip['organization'] ?? null,
            'timezone'       => $ip['timezone'] ?? null,
            'forwarded_port' => $port,
            'port_error'     => $port === null ? ($this->portFailure['error'] ?? null) : null,
        ];
    }

    /**
     * Why the VPN isn't known to be up, null when it is. `ok` only means that
     * Gluetun answered the IP route: it clears its address when the tunnel goes
     * down and still answers 200. A status route the role refuses (null) is no
     * problem as long as there is an address.
     *
     * @param array<string, mixed> $summary getSummary()
     * @return 'auth'|'unreachable'|'http'|'stopped'|'no_ip'|null
     */
    public static function problemOf(array $summary): ?string
    {
        $error = $summary['error'] ?? null;
        if (!($summary['ok'] ?? false)) {
            return in_array($error, ['auth', 'http'], true) ? $error : 'unreachable';
        }
        $status = $summary['status'] ?? null;
        if (is_string($status) && $status !== '' && $status !== 'running') {
            return 'stopped';
        }
        return ($summary['public_ip'] ?? '') === '' ? 'no_ip' : null;
    }

    /**
     * @return array{error: string, http: ?int}
     */
    private static function classifyFailure(bool $transportFailed, int $code): array
    {
        if ($transportFailed || $code === 0) {
            return ['error' => 'unreachable', 'http' => null];
        }
        return ['error' => in_array($code, [401, 403], true) ? 'auth' : 'http', 'http' => $code];
    }

    private function get(string $path): ?array
    {
        $this->ensureConfig();
        if ($this->baseUrl === null || $this->baseUrl === '') {
            return null;
        }
        $res  = $this->request($path);
        $body = $res['body'];
        $code = $res['code'];

        if ($body === false || $code !== 200) {
            $this->lastFailure = self::classifyFailure($body === false, $code);
            $this->logger->debug('GluetunClient GET failed', ['path' => $path, 'code' => $code]);
            return null;
        }
        $this->lastFailure = null;
        return json_decode($body, true) ?: null;
    }

    /**
     * One authenticated GET against the control server. Separate from get()
     * so tests can answer without a live Gluetun.
     *
     * @return array{body: string|false, code: int}
     */
    protected function request(string $path): array
    {
        $url = rtrim((string) $this->baseUrl, '/') . $path;
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
            // /v1/openvpn/portforwarded redirects to /v1/portforward. Off for Test copies.
            CURLOPT_FOLLOWLOCATION => $this->followRedirects,
            // Only follow redirects within http(s) — blocks file:// / gopher:// / dict:// SSRF.
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        $headers = $this->authHeaders();
        if ($headers !== []) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        $opts = $this->authOptions() + $opts;
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['body' => is_string($body) ? $body : false, 'code' => $code];
    }

    /**
     * cURL header list carrying the Gluetun API key, or [] when no key is set.
     */
    private function authHeaders(): array
    {
        $this->ensureConfig();
        return $this->apiKey !== '' ? ['X-API-Key: ' . $this->apiKey] : [];
    }

    /**
     * cURL options for a control-server role with `auth = "basic"`, or [] when
     * no username is set. Sent alongside the API key when both are configured:
     * Gluetun lets a request through when any matching role authenticates it.
     * USERNAME/PASSWORD rather than USERPWD so a ':' in the password survives.
     *
     * @return array<int, mixed>
     */
    private function authOptions(): array
    {
        $this->ensureConfig();
        if ($this->username === '') {
            return [];
        }
        return [
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $this->username,
            CURLOPT_PASSWORD => $this->password,
        ];
    }
}
