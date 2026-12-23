<?php

namespace App\Controller;

use App\Dashboard\DashboardSections;
use App\Entity\ServiceInstance;
use App\EventSubscriber\LocaleSubscriber;
use App\Repository\SettingRepository;
use App\Repository\UserRepository;
use App\Service\ConfigService;
use App\Service\DashboardLayoutService;
use App\Service\HealthService;
use App\Service\Media\MediaLibraryCache;
use App\Service\Media\BazarrSubtitleIndex;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\ServiceInstanceProvider;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;

/**
 * Admin-only page to edit service configuration without replaying the full
 * setup wizard. Every field is pre-filled from the `setting` DB table; on
 * save, the ConfigService + HealthService caches are invalidated so the
 * new values take effect on the next request.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/settings', name: 'admin_settings_')]
class AdminSettingsController extends AbstractController
{
    /**
     * Grouped field declarations. Each group maps to a card in the template.
     * `clearable: true` opts a field into the explicit "Clear" button — used
     * for qBittorrent user/password where leaving them empty is a legitimate
     * setup (reverse-proxy injects auth, issue #10) and the default
     * empty-value guard would otherwise silently restore the previous value.
     * @var array<string, list<array{key: string, type: string, label: string, placeholder?: string, clearable?: bool}>>
     */
    private const FIELDS = [
        'tmdb' => [
            ['key' => 'tmdb_api_key', 'type' => 'password', 'label' => 'admin.field.tmdb.api_key', 'placeholder' => '7a2f4…'],
        ],
        'radarr' => [
            ['key' => 'radarr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:7878'],
            ['key' => 'radarr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'sonarr' => [
            ['key' => 'sonarr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:8989'],
            ['key' => 'sonarr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'prowlarr' => [
            ['key' => 'prowlarr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:9696'],
            ['key' => 'prowlarr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'jellyseerr' => [
            ['key' => 'jellyseerr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:5055'],
            ['key' => 'jellyseerr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'qbittorrent' => [
            ['key' => 'qbittorrent_url',      'type' => 'text',     'label' => 'admin.field.url',             'placeholder' => 'http://host.docker.internal:8080'],
            ['key' => 'qbittorrent_user',     'type' => 'text',     'label' => 'admin.field.username',  'clearable' => true],
            ['key' => 'qbittorrent_password', 'type' => 'password', 'label' => 'admin.field.password',  'clearable' => true],
        ],
        'deluge' => [
            ['key' => 'deluge_url',      'type' => 'text',     'label' => 'admin.field.url',      'placeholder' => 'http://host.docker.internal:8112'],
            ['key' => 'deluge_password', 'type' => 'password', 'label' => 'admin.field.password', 'clearable' => true],
        ],
        'transmission' => [
            ['key' => 'transmission_url',      'type' => 'text',     'label' => 'admin.field.url',             'placeholder' => 'http://host.docker.internal:9091'],
            ['key' => 'transmission_user',     'type' => 'text',     'label' => 'admin.field.username',  'clearable' => true],
            ['key' => 'transmission_password', 'type' => 'password', 'label' => 'admin.field.password',  'clearable' => true],
        ],
        'sabnzbd' => [
            ['key' => 'sabnzbd_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:8080'],
            ['key' => 'sabnzbd_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'nzbget' => [
            ['key' => 'nzbget_url',      'type' => 'text',     'label' => 'admin.field.url',      'placeholder' => 'http://host.docker.internal:6789'],
            ['key' => 'nzbget_user',     'type' => 'text',     'label' => 'admin.field.username', 'clearable' => true],
            ['key' => 'nzbget_password', 'type' => 'password', 'label' => 'admin.field.password', 'clearable' => true],
        ],
        'gluetun' => [
            ['key' => 'gluetun_url',      'type' => 'text',     'label' => 'admin.field.url'],
            ['key' => 'gluetun_api_key',  'type' => 'password', 'label' => 'admin.field.api_key_if_protected'],
            // Alternative to the key for a control-server role with auth = "basic".
            ['key' => 'gluetun_user',     'type' => 'text',     'label' => 'admin.field.username_if_protected', 'clearable' => true],
            ['key' => 'gluetun_password', 'type' => 'password', 'label' => 'admin.field.password_if_protected', 'clearable' => true],
        ],
        'tautulli' => [
            ['key' => 'tautulli_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:8181'],
            ['key' => 'tautulli_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'bazarr' => [
            ['key' => 'bazarr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:6767'],
            ['key' => 'bazarr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
        'tracearr' => [
            ['key' => 'tracearr_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:3000'],
            ['key' => 'tracearr_api_key', 'type' => 'password', 'label' => 'admin.field.api_key', 'placeholder' => 'trr_pub_…'],
        ],
        'emby' => [
            ['key' => 'emby_url',     'type' => 'text',     'label' => 'admin.field.url',     'placeholder' => 'http://host.docker.internal:8096'],
            ['key' => 'emby_api_key', 'type' => 'password', 'label' => 'admin.field.api_key'],
        ],
    ];

    /**
     * Curated language lists for services that don't expose a /language
     * endpoint (Prowlarr, Jellyseerr). Values are the codes the service
     * actually accepts; labels are translated client-side via Twig (we
     * keep the native autonyms here so they stay readable in any locale).
     *
     * @var array<string, string>
     */
    private const PROWLARR_UI_LANGUAGES = [
        'en' => 'English',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'es' => 'Español',
        'it' => 'Italiano',
        'pt' => 'Português',
    ];

    /**
     * @var array<string, string>
     */
    private const JELLYSEERR_UI_LANGUAGES = [
        'en' => 'English',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'es' => 'Español',
        'it' => 'Italiano',
        'pt' => 'Português',
        'ja' => '日本語',
        'ko' => '한국어',
        'zh' => '中文',
        'ru' => 'Русский',
    ];

    private const SERVICE_LABELS = [
        'tmdb'        => 'TMDb',
        'radarr'      => 'Radarr',
        'sonarr'      => 'Sonarr',
        'prowlarr'    => 'Prowlarr',
        'jellyseerr'  => 'Seerr',
        'qbittorrent' => 'qBittorrent',
        'deluge'      => 'Deluge',
        'transmission' => 'Transmission',
        'sabnzbd'     => 'SABnzbd',
        'nzbget'      => 'NZBGet',
        'gluetun'     => 'Gluetun',
        'tautulli'    => 'Tautulli',
        'bazarr'      => 'Bazarr',
        'tracearr'    => 'Tracearr',
        'emby'        => 'Emby',
    ];

    /**
     * Internal features — aggregated pages without their own API key/URL.
     * Same visibility-toggle pattern as SERVICE_LABELS, but no fields to edit
     * and no "Test connection" button.
     *
     * @var array<string, array{label: string, subtitle: string}>
     */
    private const INTERNAL_FEATURES = [
        'calendar' => [
            'label'    => 'admin.internal.calendar.label',
            'subtitle' => 'admin.internal.calendar.subtitle',
        ],
    ];

    /**
     * Display preferences — stored in DB under `display_*` keys, surfaced as
     * selects/switches/swatches in the "Affichage" section. Source of truth
     * for defaults and allowed values — DisplayPreferencesService reads the
     * same constants at runtime to validate incoming values.
     *
     * @var array<string, array{label: string, type: string, default: string, options?: array<string|int, string>, help?: string, hidden?: bool}>
     */
    public const DISPLAY_OPTIONS = [
        'display_home_page' => [
            'label'   => 'admin.display.home_page.label',
            'type'    => 'select',
            'default' => 'dashboard',
            'options' => [
                'dashboard'   => 'admin.display.home_page.options.dashboard',
                'discovery'   => 'admin.display.home_page.options.discovery',
                'films'       => 'admin.display.home_page.options.films',
                'series'      => 'admin.display.home_page.options.series',
                'qbittorrent' => 'admin.display.home_page.options.qbittorrent',
                'last'        => 'admin.display.home_page.options.last',
            ],
            'help' => 'admin.display.home_page.help',
        ],
        'display_toasts' => [
            'label'   => 'admin.display.toasts.label',
            'type'    => 'switch',
            'default' => '1',
            'help'    => 'admin.display.toasts.help',
        ],
        'display_timezone' => [
            'label'   => 'admin.display.timezone.label',
            'type'    => 'timezone',
            // Issue #12 — empty default means "follow the system zone"
            // which the init script wires to $TZ. The DisplayPreferencesService
            // getter resolves the fallback at read time.
            'default' => '',
            'help'    => 'admin.display.timezone.help',
        ],
        'display_date_format' => [
            'label'   => 'admin.display.date_format.label',
            'type'    => 'select',
            'default' => 'fr',
            'options' => [
                'fr'  => 'admin.display.date_format.options.fr',
                'us'  => 'admin.display.date_format.options.us',
                'iso' => 'admin.display.date_format.options.iso',
            ],
        ],
        'display_time_format' => [
            'label'   => 'admin.display.time_format.label',
            'type'    => 'select',
            'default' => '24h',
            'options' => [
                '24h' => 'admin.display.time_format.options.24h',
                '12h' => 'admin.display.time_format.options.12h',
            ],
        ],
        'display_theme_color' => [
            'label'   => 'admin.display.theme_color.label',
            'type'    => 'color',
            'default' => 'theme_default',
            'options' => [
                'theme_default' => 'auto',
                'indigo' => '#6366f1',
                'red'    => '#ef4444',
                'green'  => '#22c55e',
                'orange' => '#f59e0b',
                'pink'   => '#ec4899',
                'blue'   => '#3b82f6',
            ],
        ],
        'display_theme' => [
            'label'   => 'admin.display.theme.label',
            'type'    => 'select',
            'default' => 'classic',
            'options' => [
                'classic'              => 'admin.display.theme.preset.classic',
                'midnight'             => 'admin.display.theme.preset.midnight',
                'nord'                 => 'admin.display.theme.preset.nord',
                'catppuccin_latte'     => 'admin.display.theme.preset.catppuccin_latte',
                'catppuccin_frappe'    => 'admin.display.theme.preset.catppuccin_frappe',
                'catppuccin_macchiato' => 'admin.display.theme.preset.catppuccin_macchiato',
                'catppuccin_mocha'     => 'admin.display.theme.preset.catppuccin_mocha',
                'dracula'              => 'admin.display.theme.preset.dracula',
                'gruvbox_dark'         => 'admin.display.theme.preset.gruvbox_dark',
                'kanagawa_dark'        => 'admin.display.theme.preset.kanagawa_dark',
                'teal_city'            => 'admin.display.theme.preset.teal_city',
                'camouflage'           => 'admin.display.theme.preset.camouflage',
                'tucan'                => 'admin.display.theme.preset.tucan',
                'shades_of_purple'     => 'admin.display.theme.preset.shades_of_purple',
                'neon_pink'            => 'admin.display.theme.preset.neon_pink',
                'solarized_light'      => 'admin.display.theme.preset.solarized_light',
                'peachy'               => 'admin.display.theme.preset.peachy',
                'zebra'                => 'admin.display.theme.preset.zebra',
            ],
            'help' => 'admin.display.theme.help',
        ],
        'display_qbit_refresh' => [
            'label'   => 'admin.display.qbit_refresh.label',
            'type'    => 'select',
            'default' => '2',
            'options' => [
                '1'  => 'admin.display.qbit_refresh.options.1',
                '2'  => 'admin.display.qbit_refresh.options.2',
                '5'  => 'admin.display.qbit_refresh.options.5',
                '10' => 'admin.display.qbit_refresh.options.10',
                '0'  => 'admin.display.qbit_refresh.options.0',
            ],
            'help' => 'admin.display.qbit_refresh.help',
        ],
        'display_deluge_refresh' => [
            'label'   => 'admin.display.deluge_refresh.label',
            'type'    => 'select',
            'default' => '2',
            'options' => [
                '1'  => 'admin.display.qbit_refresh.options.1',
                '2'  => 'admin.display.qbit_refresh.options.2',
                '5'  => 'admin.display.qbit_refresh.options.5',
                '10' => 'admin.display.qbit_refresh.options.10',
                '0'  => 'admin.display.qbit_refresh.options.0',
            ],
            'help' => 'admin.display.deluge_refresh.help',
        ],
        'display_transmission_refresh' => [
            'label'   => 'admin.display.transmission_refresh.label',
            'type'    => 'select',
            'default' => '2',
            'options' => [
                '1'  => 'admin.display.transmission_refresh.options.1',
                '2'  => 'admin.display.transmission_refresh.options.2',
                '5'  => 'admin.display.transmission_refresh.options.5',
                '10' => 'admin.display.transmission_refresh.options.10',
                '0'  => 'admin.display.transmission_refresh.options.0',
            ],
            'help' => 'admin.display.transmission_refresh.help',
        ],
        // Live-activity source for the dashboard widget + sidebar pill
        // (read by ActivitySource). `auto` = Tautulli first, then Tracearr.
        'display_activity_source' => [
            'label'   => 'admin.display.activity_source.label',
            'type'    => 'select',
            'default' => 'auto',
            'options' => [
                'auto'     => 'admin.display.activity_source.options.auto',
                'tautulli' => 'admin.display.activity_source.options.tautulli',
                'tracearr' => 'admin.display.activity_source.options.tracearr',
            ],
            'help' => 'admin.display.activity_source.help',
        ],
        'display_ui_density' => [
            'label'   => 'admin.display.ui_density.label',
            'type'    => 'select',
            'default' => 'comfortable',
            'options' => [
                'comfortable' => 'admin.display.ui_density.options.comfortable',
                'compact'     => 'admin.display.ui_density.options.compact',
            ],
        ],
        'display_page_size' => [
            'label'   => 'admin.display.page_size.label',
            'type'    => 'select',
            'default' => '200',
            'options' => [
                '50'  => 'admin.display.page_size.options.50',
                '100' => 'admin.display.page_size.options.100',
                '200' => 'admin.display.page_size.options.200',
                '500' => 'admin.display.page_size.options.500',
            ],
            'help' => 'admin.display.page_size.help',
        ],
        // Languages: kept in DISPLAY_OPTIONS to provide defaults to
        // DisplayPreferencesService and loadDisplayValues, but marked
        // `hidden: true` so they don't show up in the Display section
        // (editing happens via the unified Languages section).
        'display_language' => [
            'label'   => 'admin.display.language.label',
            'type'    => 'select',
            'default' => 'en',
            'hidden'  => true,
            'options' => [
                'fr' => 'admin.display.language.options.fr',
                'en' => 'admin.display.language.options.en',
                'it' => 'admin.display.language.options.it',
            ],
            'help' => 'admin.display.language.help',
        ],
        'display_metadata_language' => [
            'label'   => 'admin.display.metadata_language.label',
            'type'    => 'select',
            'default' => 'en-US',
            'hidden'  => true,
            'options' => [
                'fr-FR' => 'admin.display.metadata_language.options.fr_FR',
                'en-US' => 'admin.display.metadata_language.options.en_US',
                'en-GB' => 'admin.display.metadata_language.options.en_GB',
                'es-ES' => 'admin.display.metadata_language.options.es_ES',
                'de-DE' => 'admin.display.metadata_language.options.de_DE',
                'it-IT' => 'admin.display.metadata_language.options.it_IT',
                'pt-PT' => 'admin.display.metadata_language.options.pt_PT',
                'pt-BR' => 'admin.display.metadata_language.options.pt_BR',
                'ja-JP' => 'admin.display.metadata_language.options.ja_JP',
            ],
            'help' => 'admin.display.metadata_language.help',
        ],
    ];

    public function __construct(
        private readonly SettingRepository $settings,
        private readonly ConfigService $config,
        private readonly ServiceInstanceProvider $instances,
        private readonly HealthService $health,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'cache.app')]
        private readonly AdapterInterface $appCache,
        private readonly \App\Service\AppVersion $appVersion,
        private readonly DashboardLayoutService $dashboardLayout,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir = '',
        #[Autowire('%kernel.environment%')]
        private readonly string $environment = 'prod',
        private readonly ?TranslatorInterface $translator = null,
        // Bazarr subtitle index — nullable + last so existing test
        // constructors keep working. Only used to drop cached datasets when
        // the Bazarr URL/key changes (see the settings save below).
        private readonly ?BazarrSubtitleIndex $bazarrIndex = null,
        private readonly ?MediaLibraryCache $libraryCache = null,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_settings', (string) $request->request->get('_csrf_token'))) {
                $errors[] = $this->translator?->trans('flash.csrf.invalid') ?? 'Invalid CSRF token, please try again.';
            }

            if ($errors === []) {
                $this->saveSubmitted($request);
                // POST/Redirect/GET so the flash shows and refreshes work cleanly.
                return $this->redirectToRoute('admin_settings_index');
            }
        }

        return $this->render('admin/settings.html.twig', [
            'groups'             => self::FIELDS,
            'service_labels'     => self::SERVICE_LABELS,
            'values'             => $this->loadValues(),
            'service_enabled'    => $this->loadServiceEnabled(),
            'toggleable_services' => HealthService::TOGGLEABLE_SERVICES,
            'sidebar_visibility' => $this->loadSidebarVisibility(),
            'internal_features'  => self::INTERNAL_FEATURES,
            'display_options'    => self::DISPLAY_OPTIONS,
            'display_values'     => $this->loadDisplayValues(),
            'timezones'          => \DateTimeZone::listIdentifiers(),
            // Surface the host system timezone (resolved from $TZ via the
            // init script — issue #12) so the admin select can pre-select
            // it when display_timezone hasn't been chosen yet.
            'system_timezone'    => date_default_timezone_get(),
            'system_info'        => $this->systemInfo(),
            'export_counts'      => $this->exportCounts(),
            'languages'          => $this->loadServiceLanguages(),
            'errors'             => $errors,
            'app_current'        => $this->appVersion->current(),
            'app_latest'         => $this->appVersion->latest(),
            'app_update_available' => $this->appVersion->isUpdateAvailable(),
            'app_releases'       => $this->appVersion->releases(),
            'dashboard_layout'   => $this->loadDashboardLayout(),
            // v1.1.0 — instance lists for the multi-instance card UI.
            'instances_by_type'  => [
                ServiceInstance::TYPE_RADARR => $this->instances->getAll(ServiceInstance::TYPE_RADARR),
                ServiceInstance::TYPE_SONARR => $this->instances->getAll(ServiceInstance::TYPE_SONARR),
            ],
        ]);
    }

    /**
     * Read-only snapshot of the runtime environment for the "À propos"
     * section. Everything is computed on render — no caching — since the
     * settings page is visited rarely enough that the cost is negligible.
     */
    private function systemInfo(): array
    {
        $projectDir = $this->projectDir ?: ($_SERVER['KERNEL_PROJECT_DIR'] ?? '');
        $dbPath     = $projectDir . '/var/data/prismarr.db';

        // Library counts are best-effort — if Radarr/Sonarr are down we
        // render "—" instead of crashing the whole page.
        // Multi-instance (v1.1.0): aggregate counts across every enabled
        // Radarr/Sonarr instance, deduped by tmdbId/tvdbId so the same item
        // mirrored across instances doesn't double-count. If every instance
        // throws, the count stays null and the template renders "—".
        $films  = null;
        $series = null;
        try {
            /** @var RadarrClient $radarr */
            $radarr = $this->container->get(RadarrClient::class);
            $seenMovies = [];
            $anyOk = false;
            foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
                try {
                    foreach ($this->libraryCache?->peekMovies($inst->getSlug()) ?? $radarr->withInstance($inst)->getMovies(RadarrClient::LIBRARY_TIMEOUT) as $m) {
                        $tmdbId = (int) ($m['tmdbId'] ?? 0);
                        if ($tmdbId > 0) {
                            $seenMovies[$tmdbId] = true;
                        } else {
                            // Fall back to the per-instance row id when tmdbId
                            // is missing — keeps "rare untagged" rows in the count.
                            $seenMovies[$inst->getSlug() . ':' . ($m['id'] ?? spl_object_id((object) $m))] = true;
                        }
                    }
                    $anyOk = true;
                } catch (\Throwable) {}
            }
            if ($anyOk) {
                $films = count($seenMovies);
            }
        } catch (\Throwable) {}
        try {
            /** @var SonarrClient $sonarr */
            $sonarr = $this->container->get(SonarrClient::class);
            $seenSeries = [];
            $anyOk = false;
            foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
                try {
                    foreach ($this->libraryCache?->peekSeries($inst->getSlug()) ?? $sonarr->withInstance($inst)->getSeries(SonarrClient::LIBRARY_TIMEOUT) as $s) {
                        $tvdbId = (int) ($s['tvdbId'] ?? 0);
                        $tmdbId = (int) ($s['tmdbId'] ?? 0);
                        if ($tvdbId > 0)        $seenSeries['tvdb_' . $tvdbId] = true;
                        elseif ($tmdbId > 0)    $seenSeries['tmdb_' . $tmdbId] = true;
                        else                    $seenSeries[$inst->getSlug() . ':' . ($s['id'] ?? spl_object_id((object) $s))] = true;
                    }
                    $anyOk = true;
                } catch (\Throwable) {}
            }
            if ($anyOk) {
                $series = count($seenSeries);
            }
        } catch (\Throwable) {}

        /** @var UserRepository $users */
        $users = $this->container->get(UserRepository::class);
        $userCount = null;
        try {
            $userCount = $users->count([]);
        } catch (\Throwable) {}

        return [
            // Single source of truth — same constant the /admin/settings
            // Updates page reads, so the About card and the Updates card
            // can never disagree (issue #11). Bumped at every release tag
            // alongside CHANGELOG.md.
            'prismarr_version' => $this->appVersion->current(),
            'symfony_version'  => Kernel::VERSION,
            'php_version'      => PHP_VERSION,
            'sapi'             => PHP_SAPI,
            'environment'      => $this->environment,
            'db_path'          => $dbPath,
            'db_size'          => is_file($dbPath) ? filesize($dbPath) : 0,
            'avatars_dir'      => $projectDir . '/var/data/avatars',
            'user_count'       => $userCount,
            'film_count'       => $films,
            'series_count'     => $series,
            'server_time'      => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'timezone'         => date_default_timezone_get(),
            // Surface the runtime PHP limits so users with large libraries
            // (issue #13) can confirm their compose override took effect.
            // ini_get returns the literal string written to php.ini, so
            // "1024M" stays "1024M" and "-1" stays "-1" (which the template
            // renders as "Unlimited").
            'memory_limit'         => (string) ini_get('memory_limit'),
            'max_execution_time'   => (string) ini_get('max_execution_time'),
        ];
    }

    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            RadarrClient::class     => RadarrClient::class,
            SonarrClient::class     => SonarrClient::class,
            ProwlarrClient::class   => ProwlarrClient::class,
            JellyseerrClient::class => JellyseerrClient::class,
            UserRepository::class   => UserRepository::class,
        ]);
    }

    #[Route('/test/{service}', name: 'test', methods: ['POST'])]
    public function test(string $service, Request $request): JsonResponse
    {
        if (!isset(self::SERVICE_LABELS[$service])) {
            return new JsonResponse(['ok' => false, 'error' => $this->translator?->trans('admin.test.unknown_service') ?? 'Unknown service'], 400);
        }

        // Whitelisted overrides — only the fields actually owned by this
        // service can be passed in. Lets the admin test URL/key changes
        // before saving, without exposing every config setting to a "test"
        // call.
        $allowed = match ($service) {
            'radarr', 'sonarr', 'prowlarr', 'jellyseerr' => [$service . '_url', $service . '_api_key'],
            'tmdb'                                       => ['tmdb_api_key'],
            'qbittorrent'                                => ['qbittorrent_url', 'qbittorrent_user', 'qbittorrent_password'],
            'deluge'                                     => ['deluge_url', 'deluge_password'],
            'transmission'                               => ['transmission_url', 'transmission_user', 'transmission_password'],
            'sabnzbd'                                    => ['sabnzbd_url', 'sabnzbd_api_key'],
            'nzbget'                                     => ['nzbget_url', 'nzbget_user', 'nzbget_password'],
            'tautulli'                                   => ['tautulli_url', 'tautulli_api_key'],
            'bazarr'                                     => ['bazarr_url', 'bazarr_api_key'],
            'tracearr'                                   => ['tracearr_url', 'tracearr_api_key'],
            'emby'                                       => ['emby_url', 'emby_api_key'],
            'gluetun'                                    => ['gluetun_url', 'gluetun_api_key', 'gluetun_user', 'gluetun_password'],
            default                                      => [],
        };
        $overrides = [];
        foreach ($allowed as $key) {
            if ($request->request->has($key)) {
                $overrides[$key] = trim((string) $request->request->get($key, ''));
            }
        }

        try {
            $this->health->invalidate($service);
            $diag = $this->health->diagnose($service, $overrides !== [] ? $overrides : null);
        } catch (\Throwable $e) {
            // Never let the actual exception message leak into the JSON —
            // it can carry stack frames, file paths or, worse, the api key
            // we just used to probe the service.
            $this->logger->warning('AdminSettings test failed for {service}: {message}', [
                'service' => $service,
                'message' => $e->getMessage(),
            ]);
            $diag = ['ok' => false, 'category' => 'unknown', 'http' => null];
        }

        $category = $diag['category'] ?? 'unknown';
        $http     = $diag['http']     ?? null;

        return new JsonResponse([
            'ok'       => (bool) ($diag['ok'] ?? false),
            'service'  => self::SERVICE_LABELS[$service],
            'category' => $category,
            'http'     => $http,
            'message'  => $this->translator?->trans(
                'admin.test.category.' . $category,
                ['{http}' => (string) ($http ?? '')],
            ) ?? '',
        ]);
    }

    /**
     * Manual reset of the cross-request "service down" cache for a given
     * service. Called by the "Retry" button on the service-banner so the
     * next page load probes the upstream again instead of waiting out the
     * 10 s TTL.
     */
    #[Route('/health/invalidate/{service}', name: 'health_invalidate', methods: ['POST'])]
    public function healthInvalidate(string $service): JsonResponse
    {
        $service = strtolower(trim($service));
        $allowed = array_merge(['radarr', 'sonarr'], HealthService::TOGGLEABLE_SERVICES);
        // AS-6 (review 2026-11-06): the banner posts its display label ("Seerr",
        // "Radarr 4K"); map labels back to a service id instead of answering
        // 400 and leaving the breaker set.
        if ($service === 'seerr') {
            $service = 'jellyseerr';
        }
        if (!in_array($service, $allowed, true)) {
            foreach ($allowed as $id) {
                if (str_starts_with($service, $id)) {
                    $service = $id;
                    break;
                }
            }
        }
        if (!in_array($service, $allowed, true)) {
            return new JsonResponse(['ok' => false], 400);
        }
        $this->health->invalidate($service);
        return new JsonResponse(['ok' => true]);
    }

    /**
     * Persist the dashboard layout from the on-dashboard edit mode. Accepts
     * `order` (comma-joined section keys) and `hidden` (comma-joined keys to
     * hide). Mirrors the settings-form save semantics; returns JSON for the
     * fetch() caller. Admin-only via the class-level IsGranted.
     */
    #[Route('/dashboard-layout', name: 'dashboard_layout', methods: ['POST'])]
    public function dashboardLayout(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_dashboard_layout', (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'csrf'], 400);
        }

        $orderKeys = [];
        foreach (explode(',', (string) $request->request->get('order', '')) as $raw) {
            $k = trim($raw);
            if ($k !== '' && DashboardSections::isValid($k) && !in_array($k, $orderKeys, true)) {
                $orderKeys[] = $k;
            }
        }

        $hidden = [];
        foreach (explode(',', (string) $request->request->get('hidden', '')) as $raw) {
            $k = trim($raw);
            if ($k !== '' && DashboardSections::isValid($k)) {
                $hidden[$k] = true;
            }
        }

        $payload = ['dashboard_section_order' => $orderKeys === [] ? null : implode(',', $orderKeys)];
        // DD-1 (review 2026-11-06): the edit mode only knows the sections it
        // rendered — ones hidden in an earlier session are not in the DOM and
        // arrive in neither list. Touch only the keys the client mentioned,
        // so a Save no longer un-hides everything hidden before.
        foreach (DashboardSections::keys() as $key) {
            if (isset($hidden[$key])) {
                $payload['dashboard_hide_' . $key] = '1';
            } elseif (in_array($key, $orderKeys, true)) {
                $payload['dashboard_hide_' . $key] = null;
            }
        }

        $this->settings->setMany($payload);
        $this->config->invalidate();
        $this->dashboardLayout->reset();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/languages/save', name: 'languages_save', methods: ['POST'])]
    public function languagesSave(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_languages', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('danger', $this->translator?->trans('flash.csrf.invalid') ?? 'Invalid CSRF token, please try again.');
            return $this->redirectToRoute('admin_settings_index');
        }

        $payload  = $request->request->all();
        $failed   = [];
        $changed  = false;

        // Prismarr settings (BDD)
        $prismarrUi   = (string) ($payload['prismarr_ui'] ?? '');
        $prismarrMeta = (string) ($payload['prismarr_metadata'] ?? '');

        if ($prismarrUi !== '' && in_array($prismarrUi, LocaleSubscriber::SUPPORTED, true)) {
            $this->settings->set('display_language', $prismarrUi);
            $changed = true;
        }
        if ($prismarrMeta !== '' && in_array($prismarrMeta, ['fr-FR', 'en-US', 'it-IT'], true)) {
            $this->settings->set('display_metadata_language', $prismarrMeta);
            $changed = true;
        }
        // Invalidate cache so DisplayPreferencesService picks up the new values
        if ($changed) {
            try { $this->appCache->clear(); } catch (\Throwable) {}
        }

        // Radarr UI + Movie Info lang per instance — form posts radarr_ui[<slug>]
        // and radarr_info[<slug>]. We push one /config/ui per instance touched,
        // and tag failures with the instance name so the user knows which one
        // is unreachable (e.g. "Radarr 4K" vs "Radarr").
        $radarrUiPayload   = is_array($payload['radarr_ui']   ?? null) ? $payload['radarr_ui']   : [];
        $radarrInfoPayload = is_array($payload['radarr_info'] ?? null) ? $payload['radarr_info'] : [];
        if ($radarrUiPayload !== [] || $radarrInfoPayload !== []) {
            /** @var RadarrClient $radarrTemplate */
            $radarrTemplate = $this->container->get(RadarrClient::class);
            foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
                $slug    = $inst->getSlug();
                $hasUi   = array_key_exists($slug, $radarrUiPayload);
                $hasInfo = array_key_exists($slug, $radarrInfoPayload);
                if (!$hasUi && !$hasInfo) {
                    continue;
                }
                try {
                    $client   = $radarrTemplate->withInstance($inst);
                    $ui       = $client->getUiConfig() ?? [];
                    $changed_ = false;
                    if ($hasUi) {
                        $newId = (int) $radarrUiPayload[$slug];
                        if ($newId > 0 && ($ui['uiLanguage'] ?? null) !== $newId) {
                            $ui['uiLanguage'] = $newId;
                            $changed_ = true;
                        }
                    }
                    if ($hasInfo) {
                        $newId = (int) $radarrInfoPayload[$slug];
                        if ($newId > 0 && ($ui['movieInfoLanguage'] ?? null) !== $newId) {
                            $ui['movieInfoLanguage'] = $newId;
                            $changed_ = true;
                        }
                    }
                    if ($changed_) {
                        $client->updateUiConfig($ui);
                    }
                } catch (\Throwable $e) {
                    $failed[] = $inst->getName();
                    $this->logger->warning('AdminSettings languagesSave radarr failed', [
                        'instance' => $slug,
                        'message'  => $e->getMessage(),
                    ]);
                }
            }
        }

        // Sonarr UI lang per instance — Sonarr v4 doesn't expose
        // movieInfoLanguage/seriesInfoLanguage (each series has its own
        // originalLanguage), so only one selector per instance.
        $sonarrUiPayload = is_array($payload['sonarr_ui'] ?? null) ? $payload['sonarr_ui'] : [];
        if ($sonarrUiPayload !== []) {
            /** @var SonarrClient $sonarrTemplate */
            $sonarrTemplate = $this->container->get(SonarrClient::class);
            foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
                $slug = $inst->getSlug();
                if (!array_key_exists($slug, $sonarrUiPayload)) {
                    continue;
                }
                try {
                    $client = $sonarrTemplate->withInstance($inst);
                    $ui     = $client->getUiConfig() ?? [];
                    $newId  = (int) $sonarrUiPayload[$slug];
                    if ($newId > 0 && ($ui['uiLanguage'] ?? null) !== $newId) {
                        $ui['uiLanguage'] = $newId;
                        $client->updateUiConfig($ui);
                    }
                } catch (\Throwable $e) {
                    $failed[] = $inst->getName();
                    $this->logger->warning('AdminSettings languagesSave sonarr failed', [
                        'instance' => $slug,
                        'message'  => $e->getMessage(),
                    ]);
                }
            }
        }

        // Prowlarr UI lang (string code)
        if ($this->config->get('prowlarr_url') && $this->config->get('prowlarr_api_key') && isset($payload['prowlarr_ui'])) {
            try {
                /** @var ProwlarrClient $prowlarr */
                $prowlarr = $this->container->get(ProwlarrClient::class);
                $ui       = $prowlarr->getUiConfig() ?? [];
                $newCode  = (string) $payload['prowlarr_ui'];
                if (isset(self::PROWLARR_UI_LANGUAGES[$newCode]) && ($ui['uiLanguage'] ?? null) !== $newCode) {
                    $ui['uiLanguage'] = $newCode;
                    $prowlarr->updateUiConfig($ui);
                }
            } catch (\Throwable $e) {
                $failed[] = 'Prowlarr';
                $this->logger->warning('AdminSettings languagesSave prowlarr failed', ['message' => $e->getMessage()]);
            }
        }

        // Jellyseerr UI lang: we push both to the global (`/settings/main`,
        // visible in Jellyseerr Settings → General → Display Language, default for new
        // users) AND to user 1 per-user (`/user/1/settings/main`). The latter matters
        // because API calls made with the admin key (by Prismarr) resolve the locale
        // via user-1, so TMDb metadata (titles, overviews in /request, /discover, etc.)
        // follows this setting.
        // Note: POST /settings/main with full payload fails with HTTP 400 (apiKey
        // read-only); POST /user/1/settings/main validates the email, so full payload OK.
        if ($this->config->get('jellyseerr_url') && $this->config->get('jellyseerr_api_key') && isset($payload['jellyseerr_ui'])) {
            try {
                /** @var JellyseerrClient $jellyseerr */
                $jellyseerr = $this->container->get(JellyseerrClient::class);
                $newCode    = (string) $payload['jellyseerr_ui'];
                if (isset(self::JELLYSEERR_UI_LANGUAGES[$newCode])) {
                    // Global app default
                    $globalCurrent = $jellyseerr->getMainSettings() ?? [];
                    if (($globalCurrent['locale'] ?? null) !== $newCode) {
                        $jellyseerr->updateMainSettings(['locale' => $newCode]);
                    }
                    // User 1 (admin) per-user — drives metadata language for API calls
                    $userCurrent = $jellyseerr->getUserSettingsMain(1) ?? [];
                    if (($userCurrent['locale'] ?? null) !== $newCode) {
                        $userCurrent['locale'] = $newCode;
                        $jellyseerr->updateUserSettings(1, $userCurrent);
                    }
                }
            } catch (\Throwable $e) {
                $failed[] = 'Seerr';
                $this->logger->warning('AdminSettings languagesSave jellyseerr failed', ['message' => $e->getMessage()]);
            }
        }

        if ($failed === []) {
            $this->addFlash('success', $this->translator?->trans('admin.languages.saved_success') ?? 'Languages updated.');
        } else {
            $this->addFlash('warning', $this->translator?->trans('admin.languages.partial_error', ['services' => implode(', ', $failed)]) ?? 'Partial save: ' . implode(', ', $failed) . ' failed.');
        }

        return $this->redirectToRoute('admin_settings_index');
    }

    /**
     * Fetches the current UI language + the list of available languages
     * for each connected *Arr service. Best-effort: each service is wrapped
     * in try/catch so a single dead service doesn't break the page.
     *
     * Multi-instance shape: `radarr` and `sonarr` are keyed by instance slug
     * so the form can render one row per instance. Prowlarr and Jellyseerr
     * stay mono-instance (no slug routing for them in v1.1).
     *
     * @return array{
     *   radarr: array<string, array{name: string, current: int|null, current_info: int|null, available: array<int, string>, error: bool}>,
     *   sonarr: array<string, array{name: string, current: int|null, available: array<int, string>, error: bool}>,
     *   prowlarr: array{configured: bool, current: string|null, available: array<string, string>, error: bool},
     *   jellyseerr: array{configured: bool, current: string|null, available: array<string, string>, error: bool},
     * }
     */
    private function loadServiceLanguages(): array
    {
        $out = [
            'radarr'     => [],
            'sonarr'     => [],
            'prowlarr'   => ['configured' => false, 'current' => null, 'available' => self::PROWLARR_UI_LANGUAGES, 'error' => false],
            'jellyseerr' => ['configured' => false, 'current' => null, 'available' => self::JELLYSEERR_UI_LANGUAGES, 'error' => false],
        ];

        // Radarr: id-based language list, /api/v3/language + /api/v3/config/ui.
        // One row per enabled instance — withInstance() returns a fresh client
        // bound to that instance, so the autowired one (driven by the request
        // slug binder, which doesn't fire on /admin/settings) stays untouched.
        /** @var RadarrClient $radarrTemplate */
        $radarrTemplate = $this->container->get(RadarrClient::class);
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
            $row = ['name' => $inst->getName(), 'current' => null, 'current_info' => null, 'available' => [], 'error' => false];
            try {
                $client = $radarrTemplate->withInstance($inst);
                $ui     = $client->getUiConfig() ?? [];
                $langs  = $client->getLanguages();
                $row['current']      = isset($ui['uiLanguage']) ? (int) $ui['uiLanguage'] : null;
                $row['current_info'] = isset($ui['movieInfoLanguage']) ? (int) $ui['movieInfoLanguage'] : null;
                foreach ($langs as $l) {
                    if (isset($l['id'], $l['name'])) {
                        $row['available'][(int) $l['id']] = (string) $l['name'];
                    }
                }
            } catch (\Throwable $e) {
                $row['error'] = true;
                $this->logger->warning('AdminSettings loadLanguages radarr failed', [
                    'instance' => $inst->getSlug(),
                    'message'  => $e->getMessage(),
                ]);
            }
            $out['radarr'][$inst->getSlug()] = $row;
        }

        // Sonarr: UI language only — Sonarr v4 no longer offers a global setting
        // for series metadata language (each series has its own originalLanguage).
        /** @var SonarrClient $sonarrTemplate */
        $sonarrTemplate = $this->container->get(SonarrClient::class);
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
            $row = ['name' => $inst->getName(), 'current' => null, 'available' => [], 'error' => false];
            try {
                $client = $sonarrTemplate->withInstance($inst);
                $ui     = $client->getUiConfig() ?? [];
                $langs  = $client->getLanguages();
                $row['current'] = isset($ui['uiLanguage']) ? (int) $ui['uiLanguage'] : null;
                foreach ($langs as $l) {
                    if (isset($l['id'], $l['name'])) {
                        $row['available'][(int) $l['id']] = (string) $l['name'];
                    }
                }
            } catch (\Throwable $e) {
                $row['error'] = true;
                $this->logger->warning('AdminSettings loadLanguages sonarr failed', [
                    'instance' => $inst->getSlug(),
                    'message'  => $e->getMessage(),
                ]);
            }
            $out['sonarr'][$inst->getSlug()] = $row;
        }

        // Prowlarr: ISO codes (no /language endpoint), curated list
        if ($this->config->get('prowlarr_url') && $this->config->get('prowlarr_api_key')) {
            $out['prowlarr']['configured'] = true;
            try {
                /** @var ProwlarrClient $prowlarr */
                $prowlarr = $this->container->get(ProwlarrClient::class);
                $ui = $prowlarr->getUiConfig() ?? [];
                $out['prowlarr']['current'] = $ui['uiLanguage'] ?? null;
            } catch (\Throwable $e) {
                $out['prowlarr']['error'] = true;
                $this->logger->warning('AdminSettings loadLanguages prowlarr failed', ['message' => $e->getMessage()]);
            }
        }

        // Jellyseerr: global app locale (`/api/v1/settings/main`).
        if ($this->config->get('jellyseerr_url') && $this->config->get('jellyseerr_api_key')) {
            $out['jellyseerr']['configured'] = true;
            try {
                /** @var JellyseerrClient $jellyseerr */
                $jellyseerr = $this->container->get(JellyseerrClient::class);
                $main = $jellyseerr->getMainSettings() ?? [];
                $out['jellyseerr']['current'] = $main['locale'] ?? null;
            } catch (\Throwable $e) {
                $out['jellyseerr']['error'] = true;
                $this->logger->warning('AdminSettings loadLanguages jellyseerr failed', ['message' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function loadValues(): array
    {
        $out = [];
        foreach (self::FIELDS as $group) {
            foreach ($group as $field) {
                $key = $field['key'];
                $out[$key] = $this->loadFieldValue($key);
            }
        }
        return $out;
    }

    /**
     * Source of truth for a single config field on the admin form.
     * Routes radarr/sonarr URL + api key to the default instance, leaves
     * the other services on their flat setting. Mirrors v1.0.6 behavior on
     * sensitive fields: the value IS returned (so re-renders don't lose it),
     * even though Firefox/Chrome strip type=password autofill at render —
     * see saveSubmitted's empty-value guard for that regression.
     */
    private function loadFieldValue(string $key): string
    {
        return match ($key) {
            'radarr_url'     => $this->instances->getDefault(ServiceInstance::TYPE_RADARR)?->getUrl() ?? '',
            'sonarr_url'     => $this->instances->getDefault(ServiceInstance::TYPE_SONARR)?->getUrl() ?? '',
            'radarr_api_key' => $this->instances->getDefault(ServiceInstance::TYPE_RADARR)?->getApiKey() ?? '',
            'sonarr_api_key' => $this->instances->getDefault(ServiceInstance::TYPE_SONARR)?->getApiKey() ?? '',
            default          => (string) ($this->config->get($key) ?? ''),
        };
    }

    /**
     * @return array<string, bool>  service id => enabled (true by default).
     * Issue #15 — only an explicit `<service>_enabled=0` row disables; a
     * missing row means the toggle was never touched.
     */
    private function loadServiceEnabled(): array
    {
        $out = [];
        foreach (HealthService::TOGGLEABLE_SERVICES as $id) {
            $out[$id] = $this->config->get($id . '_enabled') !== '0';
        }
        return $out;
    }

    /**
     * Ordered section rows for the settings list: [{key, label, visible}].
     * Order + visibility come from DashboardLayoutService (single source of
     * truth shared with the dashboard).
     *
     * @return list<array{key: string, label: string, visible: bool}>
     */
    private function loadDashboardLayout(): array
    {
        $out = [];
        foreach ($this->dashboardLayout->resolve() as $row) {
            $out[] = [
                'key'     => $row['key'],
                'label'   => DashboardSections::META[$row['key']]['label'],
                'visible' => $row['visible'],
            ];
        }
        return $out;
    }

    private function loadSidebarVisibility(): array
    {
        $out = [];
        $all = array_merge(array_keys(self::SERVICE_LABELS), array_keys(self::INTERNAL_FEATURES));
        foreach ($all as $id) {
            $out[$id] = $this->config->get('sidebar_hide_' . $id) !== '1';
        }
        return $out;
    }

    /**
     * @return array<string, string>  display_* key => current or default value
     */
    private function loadDisplayValues(): array
    {
        $out = [];
        foreach (self::DISPLAY_OPTIONS as $key => $spec) {
            $stored = $this->config->get($key);
            $out[$key] = $stored !== null && $stored !== '' ? $stored : $spec['default'];
        }
        return $out;
    }

    /** Field keys handled by ServiceInstanceProvider rather than the flat setting table. */
    private const INSTANCE_BACKED_KEYS = [
        'radarr_url'     => ['type' => ServiceInstance::TYPE_RADARR, 'kind' => 'url'],
        'radarr_api_key' => ['type' => ServiceInstance::TYPE_RADARR, 'kind' => 'api_key'],
        'sonarr_url'     => ['type' => ServiceInstance::TYPE_SONARR, 'kind' => 'url'],
        'sonarr_api_key' => ['type' => ServiceInstance::TYPE_SONARR, 'kind' => 'api_key'],
    ];

    /** Services whose settings live in service_instance rows, not flat keys. */
    private const INSTANCE_TYPES_BY_SERVICE = ['radarr' => true, 'sonarr' => true];

    private function saveSubmitted(Request $request): void
    {
        $payload = [];
        // Per-type buffer for instance-backed fields (radarr/sonarr). We collect
        // the URL + api key from the form, then issue a single saveDefault()
        // per type below — this avoids two DB writes that could leave the
        // instance in a half-updated state if one of them throws.
        $instanceBuffer = [];
        foreach (self::FIELDS as $serviceId => $group) {
            // "Remove" on a configured service (_remove_<service>=1): wipe every
            // field of it, secrets included. Radarr/Sonarr instances have their
            // own delete action and never take this path.
            $removed = !isset(self::INSTANCE_TYPES_BY_SERVICE[$serviceId])
                && (string) $request->request->get('_remove_' . $serviceId, '') === '1';
            foreach ($group as $field) {
                $key   = $field['key'];
                $value = trim((string) $request->request->get($key, ''));

                if ($removed) {
                    $payload[$key] = null;
                    continue;
                }

                // Explicit clear via the dedicated trash button next to the
                // input (only rendered for clearable fields — qBit user/
                // password). Bypasses the empty-value guard below so the user
                // can deliberately wipe credentials, which is needed for qBit
                // behind a reverse proxy that injects auth itself (issue #10).
                if (($field['clearable'] ?? false)
                    && (string) $request->request->get('_clear_' . $key, '') === '1') {
                    $payload[$key] = null;
                    continue;
                }

                // Sensitive fields (api keys, passwords) come back empty when
                // the browser refuses to keep type="password" pre-filled with
                // autocomplete="off" (Firefox + recent Chrome). Treat empty
                // submission as "unchanged" so saving the form from another
                // section (theme color, sidebar, etc.) does not silently wipe
                // every credential at once. To clear a key, the user must use
                // the dedicated trash button (handled above) — never via an
                // empty input alone.
                if (($field['type'] ?? null) === 'password' && $value === '') {
                    continue;
                }

                // Radarr / Sonarr URLs and api keys live in service_instance.
                // Since v1.1.0 their HTML inputs are NOT part of the main
                // form anymore (they live in AdminInstancesController-handled
                // modales), so the POST never carries `radarr_url` etc. when
                // the user clicks the main "Save" button. If the key is
                // absent we MUST skip — otherwise the empty-string fallback
                // below would deduce "intention to clear" and saveDefault()
                // would happily delete the user's instance. This is the
                // exact regression that wiped Radarr/Sonarr in B1.
                if (isset(self::INSTANCE_BACKED_KEYS[$key])) {
                    if (!$request->request->has($key)) {
                        continue;
                    }
                    $spec = self::INSTANCE_BACKED_KEYS[$key];
                    $instanceBuffer[$spec['type']][$spec['kind']] = $value !== '' ? $value : null;
                    continue;
                }

                // Review 2026-11-06 (S3): a service URL feeds the CSP img-src
                // list and every outbound call. Refuse what the shared
                // validator refuses on shape (non-http scheme, CSP-metacharacter
                // host) and keep the stored value; the link-local check runs
                // at probe time, where the DNS cost belongs.
                if ($value !== '' && str_ends_with($key, '_url') && ($reason = HealthService::urlShapeReason($value)) !== null) {
                    $this->addFlash('warning', $this->translator?->trans('admin.flash.invalid_url', ['key' => $key, 'reason' => $reason])
                        ?? sprintf('Settings saved, but %s was refused: invalid or blocked URL host (%s).', $key, $reason));
                    continue;
                }

                $payload[$key] = $value !== '' ? $value : null;
            }
        }

        // Apply instance-backed updates. Empty api_key on a password field
        // means "unchanged" (see guard above): we re-read the existing key
        // off the default instance so saveDefault() doesn't wipe it.
        foreach ($instanceBuffer as $type => $fields) {
            $url = $fields['url'] ?? null;
            // The url field is type=text and always submitted, so a null here
            // means the form omitted it entirely (shouldn't happen) — keep
            // the existing instance untouched in that case.
            if (!array_key_exists('url', $fields)) {
                continue;
            }
            $apiKey = $fields['api_key'] ?? $this->instances->getDefault($type)?->getApiKey();
            $this->instances->saveDefault($type, $url, $apiKey);
        }

        // Sidebar visibility — one checkbox per service/feature. An unchecked
        // box is NOT sent by the browser, so we consider it hidden; a checked
        // one clears the hide flag.
        $all = array_merge(array_keys(self::SERVICE_LABELS), array_keys(self::INTERNAL_FEATURES));
        foreach ($all as $id) {
            $visible = $request->request->has('sidebar_visible_' . $id);
            $payload['sidebar_hide_' . $id] = $visible ? null : '1';
        }

        // Dashboard layout — ordered keys come from a hidden input maintained
        // by the drag UI; visibility uses the same unchecked-box-means-hidden
        // semantics as the sidebar above. Unknown/duplicate keys are dropped;
        // missing keys are NOT appended here (DashboardLayoutService fills
        // them in at read time, so the stored value stays a clean subset).
        $rawOrder = trim((string) $request->request->get('dashboard_section_order', ''));
        if ($rawOrder !== '') {
            $orderKeys = [];
            foreach (explode(',', $rawOrder) as $raw) {
                $k = trim($raw);
                if ($k !== '' && DashboardSections::isValid($k) && !in_array($k, $orderKeys, true)) {
                    $orderKeys[] = $k;
                }
            }
            $payload['dashboard_section_order'] = $orderKeys === [] ? null : implode(',', $orderKeys);
        }
        foreach (DashboardSections::keys() as $key) {
            $visible = $request->request->has('dashboard_visible_' . $key);
            $payload['dashboard_hide_' . $key] = $visible ? null : '1';
        }

        // Per-service kill switch (issue #15) — same unchecked-box semantics.
        // Enabled → drop the row (falls back to the credential check on read);
        // disabled → store an explicit '0'.
        foreach (HealthService::TOGGLEABLE_SERVICES as $id) {
            $payload[$id . '_enabled'] = $request->request->has($id . '_enabled') ? null : '0';
        }

        // Display preferences — only accept values from the declared allow-list
        // (selects/colors) or '1'/'0' for switches. Anything else is dropped
        // silently and the default kicks back in on next read. Hidden options
        // (display_language, display_metadata_language) are edited via the
        // Languages section, so we skip them here to avoid overwriting them.
        foreach (self::DISPLAY_OPTIONS as $key => $spec) {
            if ($spec['hidden'] ?? false) continue;
            $raw = trim((string) $request->request->get($key, ''));
            $payload[$key] = $this->normalizeDisplayValue($spec, $raw);
        }

        // Captured BEFORE setMany() below overwrites them, so this compares
        // the value the form actually submitted against what was live until
        // now — resubmitting the SAME bazarr_url on an unrelated section's
        // save (every field in self::FIELDS rides along on the one shared
        // settings form) must NOT count as a change. Only bazarr_api_key's
        // PRESENCE in $payload is meaningful here (a password field lands in
        // $payload only on a genuine non-empty resubmission).
        $bazarrChanged = (array_key_exists('bazarr_url', $payload) && $payload['bazarr_url'] !== $this->config->get('bazarr_url'))
            || (array_key_exists('bazarr_api_key', $payload) && $payload['bazarr_api_key'] !== $this->config->get('bazarr_api_key'));

        $this->settings->setMany($payload);
        $this->config->invalidate();
        $this->health->invalidate();
        // Purge TMDb/Radarr/Sonarr response cache so data fetched with
        // the previous config doesn't linger up to an hour.
        $this->appCache->clear();
        if ($bazarrChanged) {
            // A changed bazarr_url/bazarr_api_key means every cached Bazarr
            // dataset was fetched against the OLD instance — invalidate()
            // drops it so a stale badge from that instance cannot live on
            // for up to BazarrSubtitleIndex::HARD_TTL. Additive to the
            // blanket appCache->clear() above (which already wipes this
            // pool on every settings save): explicit here so the behaviour
            // does not silently depend on that unrelated purge.
            $this->bazarrIndex?->invalidate();
        }
        $this->addFlash('success', $this->translator?->trans('admin.flash.saved') ?? 'Configuration saved.');
    }

    /**
     * Non-sensitive settings only — keys containing secrets (api_key,
     * password) are filtered out so the exported JSON is safe to share
     * or commit to a private dotfiles repo.
     */
    private const EXPORT_SENSITIVE_PATTERNS = ['api_key', 'password', 'secret'];

    /**
     * @return array{safe: int, skipped: int}
     */
    private function exportCounts(): array
    {
        $safe = 0; $skipped = 0;
        foreach ($this->settings->findAll() as $s) {
            if ($this->isSensitiveKey($s->getName())) { $skipped++; } else { $safe++; }
        }
        return ['safe' => $safe, 'skipped' => $skipped];
    }

    #[Route('/reset-display', name: 'reset_display', methods: ['POST'])]
    public function resetDisplay(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_settings_reset_display', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->translator?->trans('flash.csrf.invalid') ?? 'Invalid CSRF token.');
            return $this->redirectToRoute('admin_settings_index');
        }

        // Null value = delete the row, which makes the next read fall back
        // to the declared default in DISPLAY_OPTIONS.
        $payload = [];
        foreach (array_keys(self::DISPLAY_OPTIONS) as $key) {
            $payload[$key] = null;
        }
        $payload['dashboard_section_order'] = null;
        foreach (DashboardSections::keys() as $key) {
            $payload['dashboard_hide_' . $key] = null;
        }
        $this->settings->setMany($payload);
        $this->config->invalidate();
        $this->health->invalidate();
        $this->appCache->clear();

        $this->addFlash('success', $this->translator?->trans('admin.flash.display_reset_full') ?? 'Display preferences reset to defaults.');
        return $this->redirectToRoute('admin_settings_index');
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    public function export(): Response
    {
        $all = $this->settings->findAll();
        // v2 (Prismarr v1.1.0): added the `instances` section. Radarr/Sonarr
        // URLs and api keys moved out of the flat `setting` table into a
        // dedicated `service_instance` table — exporting only `settings`
        // would silently drop the user's multi-instance config on backup.
        // v1 imports stay supported for backwards compatibility.
        $payload = [
            'prismarr_export_version' => 2,
            'exported_at'             => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'settings'                => [],
            'instances'               => [],
        ];

        foreach ($all as $setting) {
            $name = $setting->getName();
            if ($this->isSensitiveKey($name)) {
                continue;
            }
            $payload['settings'][$name] = $setting->getValue();
        }

        ksort($payload['settings']);

        // Instances are exported WITHOUT api_key — same hygiene rule as the
        // sensitive settings above. The admin retypes the keys after import,
        // exactly like they retype TMDB / Prowlarr / etc. credentials.
        foreach ([ServiceInstance::TYPE_RADARR, ServiceInstance::TYPE_SONARR] as $type) {
            foreach ($this->instances->getAll($type) as $instance) {
                $payload['instances'][] = [
                    'type'       => $instance->getType(),
                    'slug'       => $instance->getSlug(),
                    'name'       => $instance->getName(),
                    'url'        => $instance->getUrl(),
                    'enabled'    => $instance->isEnabled(),
                    'position'   => $instance->getPosition(),
                    'is_default' => $instance->isDefault(),
                ];
            }
        }

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return new JsonResponse(['error' => $this->translator?->trans('admin.export.encode_failed') ?? 'Encoding failed.'], 500);
        }

        return new Response(
            $json,
            Response::HTTP_OK,
            [
                'Content-Type'        => 'application/json',
                'Content-Disposition' => 'attachment; filename="prismarr-config-' . date('Y-m-d') . '.json"',
            ],
        );
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_settings_import', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->translator?->trans('flash.csrf.invalid') ?? 'Invalid CSRF token.');
            return $this->redirectToRoute('admin_settings_index');
        }

        $file = $request->files->get('config');
        if (!$file || !$file->isValid()) {
            $this->addFlash('error', $this->translator?->trans('admin.import.no_file') ?? 'No file received.');
            return $this->redirectToRoute('admin_settings_index');
        }

        if ($file->getSize() > 64_000) {
            $this->addFlash('error', $this->translator?->trans('admin.import.too_big') ?? 'File too large (64 KB max).');
            return $this->redirectToRoute('admin_settings_index');
        }

        $raw = @file_get_contents($file->getPathname());
        if ($raw === false) {
            $this->addFlash('error', $this->translator?->trans('admin.import.read_failed') ?? 'Cannot read file.');
            return $this->redirectToRoute('admin_settings_index');
        }

        try {
            $payload = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->addFlash('error', ($this->translator?->trans('admin.import.invalid_json') ?? 'Invalid JSON') . ' : ' . $e->getMessage());
            return $this->redirectToRoute('admin_settings_index');
        }

        $version = is_array($payload) ? (int) ($payload['prismarr_export_version'] ?? 0) : 0;
        if (!is_array($payload) || !in_array($version, [1, 2], true) || !is_array($payload['settings'] ?? null)) {
            $this->addFlash('error', $this->translator?->trans('admin.import.unknown_format') ?? 'Unknown format (export v1 or v2 expected).');
            return $this->redirectToRoute('admin_settings_index');
        }

        $applied = 0;
        $skipped = 0;
        $toApply = [];
        $droppedSecrets = 0;
        $refusedUrls    = 0;
        foreach ($payload['settings'] as $name => $value) {
            if (!is_string($name) || $name === '') {
                $skipped++;
                continue;
            }
            // Never let an import overwrite secrets — even if someone
            // managed to craft a payload with them, we refuse silently
            // so a compromised export file can't leak into DB.
            if ($this->isSensitiveKey($name)) {
                $skipped++;
                continue;
            }
            if ($value !== null && !is_scalar($value)) {
                $skipped++;
                continue;
            }
            // Review 2026-11-06 (S2): only keys the app itself knows. An
            // unknown key is never read, so importing it is at best noise
            // and at worst a foothold for a later feature.
            if (!$this->isImportableKey($name)) {
                $skipped++;
                continue;
            }
            $str = $value === null ? null : (string) $value;
            if ($str !== null && str_ends_with($name, '_url')) {
                if ($str === '') {
                    $str = null;
                } elseif (HealthService::urlBlockedReason($str) !== null) {
                    // S3: the full validator (link-local too) — an imported
                    // file is untrusted input, one lookup per URL is fine.
                    $skipped++;
                    $refusedUrls++;
                    continue;
                } else {
                    // S2: a URL that moves to another host must not take the
                    // stored secret with it (the next health sweep would
                    // send it there). The admin re-enters the key.
                    $current = $this->config->get($name);
                    if (is_string($current) && $current !== '' && !self::sameHost($current, $str)) {
                        foreach ($this->secretKeysOfServiceUrl($name) as $secretKey) {
                            $toApply[$secretKey] = null;
                            $droppedSecrets++;
                        }
                    }
                }
            }
            if ($str !== null && isset(self::DISPLAY_OPTIONS[$name])) {
                // AS-10: same allow-list as the form (a raw
                // display_metadata_language with cache-key reserved
                // characters made every TmdbClient::cachedGet() throw).
                $str = $this->normalizeDisplayValue(self::DISPLAY_OPTIONS[$name], $str);
            }
            $toApply[$name] = $str;
            $applied++;
        }

        if ($applied > 0) {
            // Same rule as the settings form: another Bazarr, other badges.
            $bazarrChanged = array_key_exists('bazarr_url', $toApply) && $toApply['bazarr_url'] !== $this->config->get('bazarr_url');
            $this->settings->setMany($toApply);
            $this->config->invalidate();
            $this->health->invalidate();
            $this->appCache->clear();
            if ($bazarrChanged) {
                $this->bazarrIndex?->invalidate();
            }
        }

        // v2 — restore the instances section. Existing instances with the
        // same (type, slug) are updated in place (so the api_key the user
        // already typed survives the round-trip); missing ones are created
        // with an empty api_key (the admin retypes it post-import, same as
        // for the sensitive flat settings above). Instances present in the
        // DB but absent from the payload are left intact: import is additive,
        // not destructive.
        $instancesApplied = 0;
        $instancesSkipped = 0;
        if ($version >= 2 && isset($payload['instances']) && is_array($payload['instances'])) {
            $defaults = []; // type → slug to flag as default at the end
            foreach ($payload['instances'] as $row) {
                if (!is_array($row)) { $instancesSkipped++; continue; }
                $type = (string) ($row['type'] ?? '');
                $slug = (string) ($row['slug'] ?? '');
                $name = (string) ($row['name'] ?? '');
                $url  = (string) ($row['url']  ?? '');
                if (!in_array($type, ServiceInstance::TYPES, true) || $slug === '' || $name === '' || $url === '') {
                    $instancesSkipped++;
                    continue;
                }
                $existing = $this->instances->getBySlug($type, $slug);
                // Preserve the sidebar ordering exported alongside each row
                // — without this the v2 import would append every instance
                // at max(position)+1 and silently reshuffle the user's
                // hand-curated order.
                $position = isset($row['position']) && is_numeric($row['position'])
                    ? (int) $row['position']
                    : null;
                try {
                    if ($existing !== null) {
                        // S2: captured BEFORE update() rewrites the URL.
                        $hostChanged = !self::sameHost($existing->getUrl(), $url);
                        $this->instances->update(
                            $existing,
                            $name,
                            $url,
                            null, // empty api key submission preserves the existing one
                            $slug,
                            (bool) ($row['enabled'] ?? true),
                            $position,
                        );
                        if ($hostChanged) {
                            // The stored key must not follow the instance to a
                            // new host; the admin re-enters it (same rule as
                            // the flat *_url keys above).
                            $this->instances->clearApiKey($existing);
                            $droppedSecrets++;
                        }
                    } else {
                        $this->instances->create(
                            $type,
                            $name,
                            $url,
                            null, // no api key in the export — admin retypes
                            $slug,
                            (bool) ($row['enabled'] ?? true),
                            $position,
                        );
                    }
                    $instancesApplied++;
                    if (!empty($row['is_default'])) {
                        $defaults[$type] = $slug;
                    }
                } catch (\Throwable) {
                    $instancesSkipped++;
                }
            }
            // Apply default flags after every row so a slug renamed mid-loop
            // is already in place when setDefault() looks it up.
            foreach ($defaults as $type => $slug) {
                $i = $this->instances->getBySlug($type, $slug);
                if ($i !== null) {
                    $this->instances->setDefault($i);
                }
            }
            if ($instancesApplied > 0) {
                // Again, now that the instances changed: the clear above ran
                // before them, and not at all for a file without settings.
                $this->health->invalidate();
                $this->appCache->clear();
            }
        }

        $this->addFlash(
            'success',
            $this->translator?->trans('admin.import.result', [
                'applied'           => $applied,
                'skipped'           => $skipped,
                'instances_applied' => $instancesApplied,
                'instances_skipped' => $instancesSkipped,
            ]) ?? sprintf(
                '%d setting%s imported, %d skipped. %d instance%s restored, %d skipped.',
                $applied, $applied > 1 ? 's' : '', $skipped,
                $instancesApplied, $instancesApplied > 1 ? 's' : '', $instancesSkipped,
            ),
        );
        if ($refusedUrls > 0) {
            $this->addFlash('warning', $this->translator?->trans('admin.import.invalid_url_skipped', ['count' => $refusedUrls])
                ?? sprintf('%d service URL(s) refused (invalid or blocked host).', $refusedUrls));
        }
        if ($droppedSecrets > 0) {
            $this->addFlash('warning', $this->translator?->trans('admin.import.secrets_dropped', ['count' => $droppedSecrets])
                ?? sprintf('%d stored secret(s) cleared because the service URL changed host — re-enter them in Services.', $droppedSecrets));
        }

        return $this->redirectToRoute('admin_settings_index');
    }

    /**
     * Keys an import may write (review 2026-11-06, S2): every settings-form
     * field, the per-service kill switches, the display preferences, the
     * sidebar / dashboard visibility families, the dashboard order and the
     * Anything else is skipped and counted.
     */
    private function isImportableKey(string $name): bool
    {
        static $exact = null;
        if ($exact === null) {
            $exact = [];
            foreach (self::FIELDS as $group) {
                foreach ($group as $field) {
                    $exact[$field['key']] = true;
                }
            }
            foreach (HealthService::TOGGLEABLE_SERVICES as $id) {
                $exact[$id . '_enabled'] = true;
            }
            foreach (array_keys(self::DISPLAY_OPTIONS) as $key) {
                $exact[$key] = true;
            }
            $exact['dashboard_section_order']          = true;
        }
        if (isset($exact[$name])) {
            return true;
        }
        return (bool) preg_match('/^(?:sidebar_hide|dashboard_hide)_[a-z0-9_]{1,64}$/', $name);
    }

    /** Case-insensitive host comparison of two service URLs (port and path ignored). */
    private static function sameHost(string $a, string $b): bool
    {
        $ha = parse_url(trim($a), PHP_URL_HOST);
        $hb = parse_url(trim($b), PHP_URL_HOST);
        return is_string($ha) && is_string($hb) && strtolower($ha) === strtolower($hb);
    }

    /**
     * The secret keys that belong to the same settings group as a `*_url`
     * key (e.g. prowlarr_url → prowlarr_api_key, qbittorrent_url →
     * qbittorrent_password).
     *
     * @return list<string>
     */
    private function secretKeysOfServiceUrl(string $urlKey): array
    {
        foreach (self::FIELDS as $group) {
            $keys = array_map(static fn(array $f) => $f['key'], $group);
            if (!in_array($urlKey, $keys, true)) {
                continue;
            }
            return array_values(array_filter($keys, fn(string $k) => $this->isSensitiveKey($k)));
        }
        return [];
    }

    private function isSensitiveKey(string $name): bool
    {
        $lower = strtolower($name);
        foreach (self::EXPORT_SENSITIVE_PATTERNS as $p) {
            if (str_contains($lower, $p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{label: string, type: string, default: string, options?: array<string|int, string>, help?: string, hidden?: bool} $spec
     */
    private function normalizeDisplayValue(array $spec, string $raw): ?string
    {
        if ($spec['type'] === 'switch') {
            return $raw === '1' ? '1' : '0';
        }

        if ($spec['type'] === 'timezone') {
            return in_array($raw, \DateTimeZone::listIdentifiers(), true) ? $raw : null;
        }

        if (isset($spec['options']) && isset($spec['options'][$raw])) {
            return $raw;
        }

        // Unknown / blanked value → null so loadDisplayValues() falls back to default.
        return null;
    }
}
