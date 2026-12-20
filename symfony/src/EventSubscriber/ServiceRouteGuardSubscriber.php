<?php

namespace App\EventSubscriber;

use App\Entity\ServiceInstance;
use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\ServiceInstanceProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use App\Util\JsonEndpoint;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Two guard levels for service sections:
 *   1. If the service is NOT configured (key missing in DB) → redirect to the Services settings.
 *   2. If the service is configured but UNREACHABLE → redirect to the section
 *      index (which displays the banner) — avoids landing on a broken sub-page.
 *
 * The health-check is cached per-process via HealthService (1 ping per worker).
 * The index routes themselves are exempt from the health-check (they handle
 * their own banner, otherwise we would create a redirect loop).
 *
 * v1.1.0 — radarr/sonarr rules use `instance_type` (queried via
 * ServiceInstanceProvider) instead of `keys` (queried via ConfigService),
 * since their config moved to the service_instance table.
 */
class ServiceRouteGuardSubscriber implements EventSubscriberInterface
{
    /**
     * `exclude_prefix` (optional) carves a sub-tree out of the rule's own
     * route prefix: matching routes are left completely alone by this guard.
     * Used for JSON API endpoints, which must answer with their controller's
     * JSON error shape — a 302 to an HTML page turns a background fetch into
     * an unparseable response, silently drops POST bodies, and leaks a flash
     * message into the next page the user happens to load.
     *
     * @var array<string, array{service: string, service_id: string, keys?: list<string>, instance_type?: string, exclude_prefix?: string, index: string}>
     */
    private const RULES = [
        'radarr_'           => ['service' => 'Radarr',      'service_id' => 'radarr',      'instance_type' => ServiceInstance::TYPE_RADARR,    'index' => 'app_media_films'],
        'app_media_films'   => ['service' => 'Radarr',      'service_id' => 'radarr',      'instance_type' => ServiceInstance::TYPE_RADARR,    'index' => 'app_media_films'],
        'app_media_radarr'  => ['service' => 'Radarr',      'service_id' => 'radarr',      'instance_type' => ServiceInstance::TYPE_RADARR,    'index' => 'app_media_films'],
        'sonarr_'           => ['service' => 'Sonarr',      'service_id' => 'sonarr',      'instance_type' => ServiceInstance::TYPE_SONARR,    'index' => 'app_media_series'],
        'app_media_series'  => ['service' => 'Sonarr',      'service_id' => 'sonarr',      'instance_type' => ServiceInstance::TYPE_SONARR,    'index' => 'app_media_series'],
        'app_media_sonarr'  => ['service' => 'Sonarr',      'service_id' => 'sonarr',      'instance_type' => ServiceInstance::TYPE_SONARR,    'index' => 'app_media_series'],
        'prowlarr_'         => ['service' => 'Prowlarr',    'service_id' => 'prowlarr',    'keys' => ['prowlarr_api_key', 'prowlarr_url'],     'index' => 'prowlarr_index'],
        'jellyseerr_'       => ['service' => 'Jellyseerr',  'service_id' => 'jellyseerr',  'keys' => ['jellyseerr_api_key', 'jellyseerr_url'], 'index' => 'jellyseerr_index'],
        // H7 (review 2026-11-06): URL only, like isConfigured()/SERVICE_KEYS/
        // login() — an auth-injecting reverse proxy (issue #10) has no user.
        'qbittorrent_'      => ['service' => 'qBittorrent', 'service_id' => 'qbittorrent', 'keys' => ['qbittorrent_url'],                       'index' => 'app_qbittorrent_index'],
        'app_qbittorrent'   => ['service' => 'qBittorrent', 'service_id' => 'qbittorrent', 'keys' => ['qbittorrent_url'],                       'index' => 'app_qbittorrent_index'],
        'deluge_'           => ['service' => 'Deluge',      'service_id' => 'deluge',      'keys' => ['deluge_url'],                            'index' => 'app_deluge_index'],
        'app_deluge'        => ['service' => 'Deluge',      'service_id' => 'deluge',      'keys' => ['deluge_url'],                            'index' => 'app_deluge_index'],
        'transmission_'     => ['service' => 'Transmission', 'service_id' => 'transmission', 'keys' => ['transmission_url'],                   'index' => 'app_transmission_index'],
        'app_transmission'  => ['service' => 'Transmission', 'service_id' => 'transmission', 'keys' => ['transmission_url'],                   'index' => 'app_transmission_index'],
        // tmdb_watchlist_status reads the local watchlist table only, and the
        // global quick-look fetches it on every full page load: guarding it
        // answered a 503 (and a console error) on every page of an install
        // without a TMDb key.
        'tmdb_'             => ['service' => 'TMDb',        'service_id' => 'tmdb',        'keys' => ['tmdb_api_key'],                         'exclude_prefix' => 'tmdb_watchlist_status', 'index' => 'tmdb_index'],
        'app_tautulli_index' => ['service' => 'Tautulli',   'service_id' => 'tautulli',    'keys' => ['tautulli_url', 'tautulli_api_key'],      'index' => 'app_tautulli_index'],
        'app_bazarr_'       => ['service' => 'Bazarr',      'service_id' => 'bazarr',      'keys' => ['bazarr_url', 'bazarr_api_key'],          'exclude_prefix' => 'app_bazarr_api_', 'index' => 'app_bazarr_index'],
        'app_tracearr_index' => ['service' => 'Tracearr',   'service_id' => 'tracearr',    'keys' => ['tracearr_url', 'tracearr_api_key'],      'index' => 'app_tracearr_index'],
    ];

    public function __construct(
        private readonly ConfigService $config,
        private readonly ServiceInstanceProvider $instances,
        private readonly HealthService $health,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // Priority 7: after SetupRedirectSubscriber (prio 20) and after the
        // Symfony firewall (prio 8), so anonymous requests are sent to /login
        // before this guard can answer with a state-dependent redirect / 404
        // (review 2026-11-06, S5: integrations, instance slugs and up/down
        // status were enumerable without a session).
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || $route === '') {
            return;
        }

        $rule = self::matchRule($route);
        if ($rule === null) {
            return;
        }

        // 0. Service explicitly disabled (issue #15 — flat services only;
        //    radarr/sonarr toggle per instance). Bounce home and say so, so
        //    the user knows it's a toggle, not a missing config.
        if ($this->isDisabled($rule)) {
            $this->deny($event, $rule['service'], 'service_disabled',
                $this->translator->trans('error.service_not_configured.service_disabled_flash', ['service' => $rule['service']]),
                $this->urls->generate('app_home'));
            return;
        }

        // 0b. URL targets a disabled Radarr/Sonarr instance — same treatment,
        //     named after the instance. (Unknown slug stays a 404, handled by
        //     MultiInstanceBinderSubscriber which runs after this one.)
        if (isset($rule['instance_type'])) {
            $slug = $event->getRequest()->attributes->get('slug');
            if (is_string($slug) && $slug !== '') {
                $instance = $this->instances->getBySlug($rule['instance_type'], $slug);
                if ($instance !== null && !$instance->isEnabled()) {
                    $this->deny($event, $instance->getName(), 'service_disabled',
                        $this->translator->trans('error.service_not_configured.service_disabled_flash', ['service' => $instance->getName()]),
                        $this->urls->generate('app_home'));
                    return;
                }
            }
        }

        // 1. Service not configured → Services section of the settings page
        if (!$this->isConfigured($rule)) {
            // app_configure_services sends admins to the Services settings and
            // everyone else home (the route checks roles; this guard stays
            // role-agnostic).
            $this->deny($event, $rule['service'], 'service_not_configured',
                $this->translator->trans('error.service_not_configured.service_unavailable_flash', ['service' => $rule['service']]),
                $this->urls->generate('app_configure_services'));
            return;
        }

        // 2. Service configured but unreachable → redirect to section index
        //    (skip if we ARE already on the index, which has its own banner).
        //    Strict comparison: isHealthy() now also returns null for
        //    unconfigured services, but step 1 above already redirects those
        //    to the settings page, so only "true down" should trigger this redirect.
        //    v1.1.0 — pass the slug so the health probe targets THIS instance,
        //    not the default. Without it, breaking Radarr 4K would also flag
        //    Radarr 1 as down (shared cache key). The redirect target also
        //    needs the slug since /medias/{slug}/films expects it.
        $slug = is_string($event->getRequest()->attributes->get('slug'))
            ? $event->getRequest()->attributes->get('slug')
            : null;
        if (isset($rule['instance_type']) && $slug !== null
            && $this->instances->getBySlug($rule['instance_type'], $slug) === null) {
            // Unknown slug: MultiInstanceBinderSubscriber answers 404 right
            // after us. Probing would pool a bogus status for a made-up slug
            // (one file per slug in cache.app, never pruned).
            return;
        }
        if ($route !== $rule['index'] && $this->health->isHealthy($rule['service_id'], $slug) === false) {
            $params = $slug !== null ? ['slug' => $slug] : [];
            if (JsonEndpoint::expected($event->getRequest())) {
                $this->deny($event, $rule['service'], 'service_unreachable',
                    $this->translator->trans('error.service_banner.title_unreachable', ['service' => $rule['service']]),
                    '');
                return;
            }
            $event->setResponse(new RedirectResponse($this->urls->generate($rule['index'], $params)));
        }
    }

    /**
     * Block the request. Pages get a flash message and a redirect; JSON
     * endpoints (polls, quick actions) get a 503 in the controllers' error
     * shape and no flash, so a background fetch never downloads an HTML
     * page nor leaves a message for the next page the user opens.
     */
    private function deny(RequestEvent $event, string $service, string $reason, string $message, string $redirectTo): void
    {
        if (JsonEndpoint::expected($event->getRequest())) {
            $event->setResponse(new JsonResponse([
                'ok'      => false,
                'error'   => $message,
                'reason'  => $reason,
                'service' => $service,
            ], Response::HTTP_SERVICE_UNAVAILABLE));
            return;
        }

        $this->flash($event, $message);
        $event->setResponse(new RedirectResponse($redirectTo));
    }

    /**
     * The service id a route name is guarded under, or null for routes not
     * tied to a connected service (review 2026-11-06, AS-5: HomeController's
     * "last visited" pre-check used its own six-service copy of this list).
     */
    public static function serviceIdForRoute(string $route): ?string
    {
        return self::matchRule($route)['service_id'] ?? null;
    }

    /**
     * @return array{service: string, service_id: string, keys?: list<string>, instance_type?: string, exclude_prefix?: string, index: string}|null
     */
    private static function matchRule(string $route): ?array
    {
        foreach (self::RULES as $prefix => $rule) {
            if (!str_starts_with($route, $prefix)) {
                continue;
            }
            // Carve-out wins over the rule it belongs to: the route is exempt
            // from the guard entirely (see RULES' doc block).
            if (isset($rule['exclude_prefix']) && str_starts_with($route, $rule['exclude_prefix'])) {
                return null;
            }
            return $rule;
        }
        return null;
    }

    /**
     * @param array{service_id?: string} $rule
     */
    private function isDisabled(array $rule): bool
    {
        $id = $rule['service_id'] ?? null;
        return is_string($id)
            && in_array($id, HealthService::TOGGLEABLE_SERVICES, true)
            && $this->config->get($id . '_enabled') === '0';
    }

    /**
     * @param array{keys?: list<string>, instance_type?: string} $rule
     */
    private function isConfigured(array $rule): bool
    {
        if (isset($rule['instance_type'])) {
            return $this->instances->hasAnyEnabled($rule['instance_type']);
        }
        foreach ($rule['keys'] ?? [] as $key) {
            if (!$this->config->has($key)) {
                return false;
            }
        }
        return true;
    }

    private function flash(RequestEvent $event, string $message): void
    {
        $session = $event->getRequest()->hasSession() ? $event->getRequest()->getSession() : null;
        if ($session !== null && method_exists($session, 'getFlashBag')) {
            $session->getFlashBag()->add('warning', $message);
        }
    }
}
