<?php

namespace App\Tests\EventSubscriber;

use App\Entity\ServiceInstance;
use App\EventSubscriber\ServiceRouteGuardSubscriber;
use App\Service\ConfigService;
use App\Service\HealthService;
use App\Service\ServiceInstanceProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AllowMockObjectsWithoutExpectations]
class ServiceRouteGuardSubscriberTest extends TestCase
{
    private function event(string $routeName, ?string $controller = null, string $path = '/whatever'): RequestEvent
    {
        $request = Request::create($path);
        $request->attributes->set('_route', $routeName);
        if ($controller !== null) {
            $request->attributes->set('_controller', $controller);
        }
        $request->setSession(new Session(new MockArraySessionStorage()));
        $kernel = $this->createMock(HttpKernelInterface::class);
        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function subscriber(
        array $configuredKeys = [],
        array $healthy = [],
        array $disabled = [],
    ): ServiceRouteGuardSubscriber {
        $config = $this->createMock(ConfigService::class);
        $config->method('has')->willReturnCallback(fn(string $k) => in_array($k, $configuredKeys, true));
        $config->method('get')->willReturnCallback(
            fn(string $k) => str_ends_with($k, '_enabled') && in_array(substr($k, 0, -8), $disabled, true) ? '0' : null
        );

        // v1.1.0 — radarr/sonarr now go through ServiceInstanceProvider.
        // Mirror the old "configuredKeys" semantics: presence of the api_key
        // marker → at least one enabled instance exists. The `radarr_url`
        // marker on its own is intentionally NOT enough (mirrors the v1.0
        // "url + api_key both required" rule, kept by testPartiallyConfigured).
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('hasAnyEnabled')->willReturnCallback(
            fn(string $type) => match ($type) {
                ServiceInstance::TYPE_RADARR =>
                    in_array('radarr_api_key', $configuredKeys, true)
                    && in_array('radarr_url',     $configuredKeys, true),
                ServiceInstance::TYPE_SONARR =>
                    in_array('sonarr_api_key', $configuredKeys, true)
                    && in_array('sonarr_url',     $configuredKeys, true),
                default => false,
            }
        );

        $health = $this->createMock(HealthService::class);
        $health->method('isHealthy')->willReturnCallback(fn(string $s) => in_array($s, $healthy, true));

        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(fn(string $name) => '/_route/' . $name);

        return new ServiceRouteGuardSubscriber(
            $config,
            $instances,
            $health,
            $urls,
            $this->createMock(\Symfony\Contracts\Translation\TranslatorInterface::class),
        );
    }

    public function testUnmatchedRouteIsLetThrough(): void
    {
        $event = $this->event('app_home');
        ($this->subscriber())->onKernelRequest($event);
        $this->assertFalse($event->hasResponse());
    }

    public function testUnconfiguredServiceRedirectsToServicesSettings(): void
    {
        $event = $this->event('radarr_index');
        ($this->subscriber())->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    public function testDisabledServiceRedirectsHomeEvenWhenCredentialsArePresent(): void
    {
        // Issue #15 — Prowlarr URL + key are set, but the kill switch is off.
        $event = $this->event('prowlarr_indexers');
        $sub = $this->subscriber(
            configuredKeys: ['prowlarr_api_key', 'prowlarr_url'],
            healthy: ['prowlarr'],
            disabled: ['prowlarr'],
        );
        $sub->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('app_home', $response->getTargetUrl());
    }

    public function testDisabledRadarrInstanceRedirectsHomeNamedAfterTheInstance(): void
    {
        $disabled = new ServiceInstance(ServiceInstance::TYPE_RADARR, 'radarr-4k', 'Radarr 4K', 'http://r4k.lan');
        $disabled->setEnabled(false);

        $config = $this->createMock(ConfigService::class);
        $config->method('has')->willReturn(true);
        $config->method('get')->willReturn(null);
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('hasAnyEnabled')->willReturn(true);
        $instances->method('getBySlug')->willReturnCallback(
            fn(string $t, string $s) => ($t === ServiceInstance::TYPE_RADARR && $s === 'radarr-4k') ? $disabled : null
        );
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(fn(string $n) => '/_route/' . $n);
        $sub = new ServiceRouteGuardSubscriber(
            $config, $instances, $this->createMock(HealthService::class), $urls,
            $this->createMock(\Symfony\Contracts\Translation\TranslatorInterface::class),
        );

        $request = Request::create('/medias/radarr-4k/films');
        $request->attributes->set('_route', 'app_media_films');
        $request->attributes->set('slug', 'radarr-4k');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $event = new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $sub->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('app_home', $response->getTargetUrl());
    }

    public function testConfiguredAndHealthyLetsThroughAnySubRoute(): void
    {
        $event = $this->event('radarr_calendar');
        $sub = $this->subscriber(
            configuredKeys: ['radarr_api_key', 'radarr_url'],
            healthy: ['radarr']
        );
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testConfiguredButUnhealthyRedirectsToIndex(): void
    {
        // Not the index itself → redirects to index (which shows the banner).
        $event = $this->event('radarr_calendar');
        $sub = $this->subscriber(
            configuredKeys: ['radarr_api_key', 'radarr_url'],
            healthy: [] // radarr not healthy
        );
        $sub->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringContainsString('app_media_films', $response->getTargetUrl());
    }

    public function testUnhealthyOnIndexItselfDoesNotLoop(): void
    {
        // The index handles its own banner: subscriber must not redirect.
        $event = $this->event('app_media_films');
        $sub = $this->subscriber(
            configuredKeys: ['radarr_api_key', 'radarr_url'],
            healthy: []
        );
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testPartiallyConfiguredRedirectsToServicesSettings(): void
    {
        // Only radarr_api_key set, radarr_url missing → still treated as "not configured".
        $event = $this->event('radarr_index');
        $sub = $this->subscriber(
            configuredKeys: ['radarr_api_key']
        );
        $sub->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    public function testTmdbPrefixMatches(): void
    {
        $event = $this->event('tmdb_discover');
        ($this->subscriber())->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    /**
     * The global quick-look (_quicklook.html.twig) fetches the watchlist index
     * on every full page load. It is read from the local watchlist table, not
     * TMDb, so a missing TMDb key must not turn it into a 503 (and a browser
     * console error) on every page.
     */
    public function testWatchlistStatusIsLetThroughWithoutTmdbKey(): void
    {
        $event = $this->event('tmdb_watchlist_status', 'App\Controller\TmdbController::watchlistStatus', '/decouverte/watchlist/status');
        ($this->subscriber())->onKernelRequest($event);
        $this->assertFalse($event->hasResponse());
    }

    public function testOtherWatchlistRoutesStayGuardedWithoutTmdbKey(): void
    {
        $event = $this->event('tmdb_watchlist_toggle', 'App\Controller\TmdbController::watchlistToggle', '/decouverte/watchlist/toggle');
        ($this->subscriber())->onKernelRequest($event);
        $this->assertTrue($event->hasResponse());
    }

    public function testQbittorrentPrefixMatches(): void
    {
        $event = $this->event('app_qbittorrent_add');
        ($this->subscriber())->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    public function testQbittorrentUrlOnlyLetsThrough(): void
    {
        // Reverse-proxy mode (#10): the proxy in front of qBit (qui, forward
        // auth, …) injects credentials, so user and password are both empty.
        // HealthService::isConfigured() accepts URL-only since #10; the guard
        // must agree, otherwise the page redirects back to settings forever.
        $event = $this->event('app_qbittorrent_index');
        $sub = $this->subscriber(
            configuredKeys: ['qbittorrent_url'],
            healthy: ['qbittorrent'],
        );
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testDelugeUnconfiguredRedirectsToServicesSettings(): void
    {
        $event = $this->event('app_deluge_index');
        ($this->subscriber())->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    public function testTransmissionUnconfiguredRedirectsToServicesSettings(): void
    {
        $event = $this->event('app_transmission_add');
        ($this->subscriber())->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/_route/app_configure_services', $response->getTargetUrl());
    }

    public function testDelugeConfiguredLetsThrough(): void
    {
        $event = $this->event('app_deluge_index');
        $sub = $this->subscriber(
            configuredKeys: ['deluge_url'],
            healthy: ['deluge'],
        );
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testTransmissionConfiguredAndHealthyLetsThrough(): void
    {
        $event = $this->event('app_transmission_index');
        $sub = $this->subscriber(
            configuredKeys: ['transmission_url'],
            healthy: ['transmission'],
        );
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testRunsAfterTheFirewall(): void
    {
        // Review 2026-11-06 (S5): anonymous requests used to get
        // state-dependent answers (302 settings / 302 index / 404 / flash)
        // before the firewall could send them to /login.
        $prio = ServiceRouteGuardSubscriber::getSubscribedEvents()[\Symfony\Component\HttpKernel\KernelEvents::REQUEST][1];
        $this->assertLessThan(8, $prio, 'the Symfony firewall listener runs at priority 8');
    }

    public function testUnknownInstanceSlugIsNotProbed(): void
    {
        // A random slug on a non-index route reached isHealthy() before the
        // binder's 404 and pooled a bogus {status:null} forever.
        $config    = $this->createMock(ConfigService::class);
        $instances = $this->createMock(ServiceInstanceProvider::class);
        $instances->method('hasAnyEnabled')->willReturn(true);
        $instances->method('getBySlug')->willReturn(null);
        $health = $this->createMock(HealthService::class);
        $health->expects($this->never())->method('isHealthy');
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $sub = new ServiceRouteGuardSubscriber($config, $instances, $health, $urls, $this->createMock(\Symfony\Contracts\Translation\TranslatorInterface::class));

        $event = $this->event('radarr_files');
        $event->getRequest()->attributes->set('slug', 'does-not-exist');
        $sub->onKernelRequest($event);

        $this->assertFalse($event->hasResponse(), 'left to MultiInstanceBinderSubscriber, which answers 404');
    }

    public function testQbittorrentUrlOnlyCountsAsConfigured(): void
    {
        // H7 (issue #10 follow-up): qBittorrent behind an auth-injecting
        // proxy has a URL and no username. isConfigured()/SERVICE_KEYS/
        // login() all accept that; the route guard demanded a username and
        // bounced every /qbittorrent* route to the configure page.
        $event = $this->event('app_qbittorrent_index');
        $this->subscriber(configuredKeys: ['qbittorrent_url'], healthy: ['qbittorrent'])->onKernelRequest($event);
        $this->assertFalse($event->hasResponse());

        $event = $this->event('qbittorrent_api_poll');
        $this->subscriber(configuredKeys: ['qbittorrent_url'], healthy: ['qbittorrent'])->onKernelRequest($event);
        $this->assertFalse($event->hasResponse());
    }

    public function testServiceIdForRouteKnowsEveryGuardedService(): void
    {
        // AS-5: the home "last visited" pre-check used its own six-service
        // list, so a cookie pointing at a Deluge/Tautulli/Bazarr/
        // Tracearr/Transmission page looped once that service was switched
        // off. One list: the guard's.
        $this->assertSame('deluge',       ServiceRouteGuardSubscriber::serviceIdForRoute('app_deluge_index'));
        $this->assertSame('transmission', ServiceRouteGuardSubscriber::serviceIdForRoute('app_transmission_index'));
        $this->assertSame('tautulli',     ServiceRouteGuardSubscriber::serviceIdForRoute('app_tautulli_index'));
        $this->assertSame('bazarr',       ServiceRouteGuardSubscriber::serviceIdForRoute('app_bazarr_index'));
        $this->assertSame('tracearr',     ServiceRouteGuardSubscriber::serviceIdForRoute('app_tracearr_index'));
        $this->assertSame('radarr',       ServiceRouteGuardSubscriber::serviceIdForRoute('app_media_films'));
        $this->assertSame('sonarr',       ServiceRouteGuardSubscriber::serviceIdForRoute('sonarr_calendar'));
        $this->assertSame('qbittorrent',  ServiceRouteGuardSubscriber::serviceIdForRoute('app_qbittorrent_index'));
        $this->assertNull(ServiceRouteGuardSubscriber::serviceIdForRoute('app_dashboard'));
    }

    public function testUnhealthyJsonEndpointAnswers503JsonInsteadOfRedirect(): void
    {
        // The sidebar polls qBittorrent every few seconds: a redirect made
        // each poll download the full /qbittorrent page (~300 KB of HTML).
        $event = $this->event('app_qbittorrent_api_poll_summary', 'App\Controller\QBittorrentController::apiPollSummary');
        $this->subscriber(configuredKeys: ['qbittorrent_url'], healthy: [])->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(503, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertFalse($body['ok']);
        $this->assertSame('service_unreachable', $body['reason']);
        $this->assertSame('qBittorrent', $body['service']);
        $this->assertSame([], $event->getRequest()->getSession()->getFlashBag()->peekAll());
    }

    public function testUnconfiguredJsonEndpointAnswers503JsonWithoutFlash(): void
    {
        $event = $this->event('jellyseerr_api_pending_count', 'App\Controller\JellyseerrController::apiPendingCount');
        $this->subscriber()->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('service_not_configured', json_decode((string) $response->getContent(), true)['reason']);
        $this->assertSame([], $event->getRequest()->getSession()->getFlashBag()->peekAll());
    }

    public function testDisabledJsonEndpointAnswers503Json(): void
    {
        $event = $this->event('app_deluge_api_poll_summary', 'App\Controller\DelugeController::apiPollSummary');
        $this->subscriber(configuredKeys: ['deluge_url'], healthy: ['deluge'], disabled: ['deluge'])->onKernelRequest($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('service_disabled', json_decode((string) $response->getContent(), true)['reason']);
    }

    public function testApiPathWithoutJsonReturnTypeIsTreatedAsJson(): void
    {
        $event = $this->event('app_qbittorrent_whatever', null, '/qbittorrent/api/whatever');
        $this->subscriber(configuredKeys: ['qbittorrent_url'], healthy: [])->onKernelRequest($event);

        $this->assertInstanceOf(JsonResponse::class, $event->getResponse());
    }

    public function testUnhealthyHtmlPageStillRedirectsToIndex(): void
    {
        $event = $this->event('radarr_calendar', 'App\Controller\RadarrController::updates');
        $this->subscriber(configuredKeys: ['radarr_api_key', 'radarr_url'], healthy: [])->onKernelRequest($event);

        $this->assertInstanceOf(RedirectResponse::class, $event->getResponse());
    }
}
