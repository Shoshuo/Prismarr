<?php

namespace App\Service;

use App\Entity\ServiceInstance;
use App\Repository\ServiceInstanceRepository;
use App\Service\Media\MediaLibraryCache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Centralised, request-cached access to ServiceInstance rows.
 *
 * Replaces the legacy ConfigService::get('radarr_url') / get('sonarr_url')
 * pattern from v1.0. Read paths go through this provider so we hit Doctrine
 * at most once per request per type, regardless of how many call sites
 * (sidebar, dashboard widgets, controllers, twig extensions) ask for the
 * same information.
 *
 * Request-scoped cache is reset by Symfony's container between requests in
 * FrankenPHP worker mode (ResetInterface). Mutations (create, update, delete)
 * MUST call invalidate() so the next read picks up the change.
 */
class ServiceInstanceProvider implements ResetInterface
{
    /** @var array<string, list<ServiceInstance>>|null */
    private ?array $byType = null;

    public function __construct(
        private readonly ServiceInstanceRepository $repository,
        private readonly ?MediaLibraryCache $libraryCache = null,
    ) {}

    public function reset(): void
    {
        $this->byType = null;
    }

    /**
     * Drop the in-request cache. Call this after persisting a new instance,
     * editing one, deleting one, or reordering.
     */
    public function invalidate(): void
    {
        $this->byType = null;
    }

    /**
     * Drop the cached library list of these slugs: they now belong to another
     * server, or to none. The list is keyed by slug and survives the response
     * cache clear of a settings save, so without this the page keeps showing
     * the old server's titles while its buttons send their ids to the new one.
     * Done here because every write to an instance goes through this class.
     */
    private function forgetLibrary(string $type, string ...$slugs): void
    {
        foreach (array_unique($slugs) as $slug) {
            $this->libraryCache?->invalidate($type, $slug);
        }
    }

    /**
     * Default instance for $type — always one that's *enabled*.
     *
     * A disabled instance still carrying the is_default flag would otherwise
     * be picked up by the RadarrClient/SonarrClient fallback binding and
     * every getDefault() caller, defeating the point of disabling it
     * (issue #15). Falls back to the first enabled instance (by position)
     * when the marked default is disabled or missing, or null when every
     * instance of this type is disabled — in which case the service is
     * effectively unconfigured and ServiceRouteGuardSubscriber redirects to
     * the wizard before any controller runs.
     */
    public function getDefault(string $type): ?ServiceInstance
    {
        $enabled = $this->getEnabled($type);
        if ($enabled === []) {
            return null;
        }
        foreach ($enabled as $instance) {
            if ($instance->isDefault()) {
                return $instance;
            }
        }
        return $enabled[0];
    }

    public function getBySlug(string $type, string $slug): ?ServiceInstance
    {
        foreach ($this->getAll($type) as $instance) {
            if ($instance->getSlug() === $slug) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Resolve a slug to an instance or throw 404. Use this in controllers
     * where the slug comes from the URL — Symfony will render the standard
     * not-found page automatically.
     */
    public function requireBySlug(string $type, string $slug): ServiceInstance
    {
        $instance = $this->getBySlug($type, $slug);
        if ($instance === null) {
            throw new NotFoundHttpException(sprintf('No %s instance with slug "%s".', $type, $slug));
        }
        return $instance;
    }

    /**
     * @return list<ServiceInstance>
     */
    public function getAll(string $type): array
    {
        $this->load();
        return $this->byType[$type] ?? [];
    }

    /**
     * @return list<ServiceInstance>
     */
    public function getEnabled(string $type): array
    {
        return array_values(array_filter(
            $this->getAll($type),
            static fn (ServiceInstance $i) => $i->isEnabled(),
        ));
    }

    public function count(string $type): int
    {
        return count($this->getAll($type));
    }

    public function hasAny(string $type): bool
    {
        return $this->count($type) > 0;
    }

    /**
     * True if the type has at least one enabled instance — i.e. the service
     * should show in the sidebar / dashboard. Mirrors the v1.0 hasAny check
     * on `radarr_api_key` / `sonarr_api_key`.
     */
    public function hasAnyEnabled(string $type): bool
    {
        return $this->getEnabled($type) !== [];
    }

    /**
     * True when EXACTLY one instance of $type is enabled. Shared multi-
     * instance safety predicate: a bare *arr id (radarrId / sonarrSeriesId /
     * episode id) is only unambiguous when its owning service pairs with a
     * single enabled instance — with two, "movie 42" or "series 7" means a
     * different item per instance, so any lookup keyed on that bare id must
     * fail closed instead of guessing. Used by BazarrSubtitleIndex's badge
     * gate and the Bazarr subtitle-detail endpoints (movie + series) alike.
     */
    public function hasExactlyOneEnabled(string $type): bool
    {
        return count($this->getEnabled($type)) === 1;
    }

    /**
     * Persist the URL + API key for the default instance of $type. Used by
     * the setup wizard and /admin/settings to mirror the v1.0 single-config
     * UX: the user types one URL + one API key per service, the provider
     * decides whether to update the existing default instance or create the
     * very first one.
     *
     * If $url is empty, removes the default instance entirely (the user
     * cleared the field to "unconfigure" the service); other instances of
     * the same type stay untouched and one of them gets promoted to default.
     */
    public function saveDefault(string $type, ?string $url, ?string $apiKey): ?ServiceInstance
    {
        $url    = $url !== null ? trim($url) : '';
        $apiKey = $apiKey !== null ? trim($apiKey) : null;

        $existing = $this->repository->findDefaultForType($type);

        if ($url === '') {
            if ($existing !== null) {
                $this->repository->remove($existing);
                $this->promoteFirstToDefault($type);
                $this->forgetLibrary($type, $existing->getSlug());
            }
            $this->invalidate();
            return null;
        }

        if ($existing !== null) {
            $existing->setUrl($url);
            $existing->setApiKey($apiKey !== '' ? $apiKey : null);
            $this->repository->save($existing);
            $this->forgetLibrary($type, $existing->getSlug());
            $this->invalidate();
            return $existing;
        }

        $instance = new ServiceInstance(
            type:   $type,
            slug:   $type . '-1',
            name:   ucfirst($type) . ' 1',
            url:    $url,
            apiKey: $apiKey !== '' ? $apiKey : null,
        );
        $instance->setIsDefault(true);
        $instance->setEnabled(true);
        $instance->setPosition(0);
        $this->repository->save($instance);
        $this->invalidate();
        return $instance;
    }

    /**
     * After deleting the default instance of $type, promote the next one
     * (lowest position) to default so the type still has a sensible default.
     * No-op if no other instance exists.
     */
    private function promoteFirstToDefault(string $type): void
    {
        $remaining = $this->repository->findByType($type);
        if ($remaining === []) {
            return;
        }
        $remaining[0]->setIsDefault(true);
        $this->repository->save($remaining[0]);
    }

    public function findById(int $id): ?ServiceInstance
    {
        return $this->repository->find($id);
    }

    /**
     * Create a brand-new instance for $type. Slug is auto-generated from
     * $name if $slug is null/empty, then deduplicated against existing
     * instances of the same type. The first instance of a given type is
     * automatically flagged is_default.
     *
     * @throws \InvalidArgumentException on empty name/url or duplicate slug.
     */
    public function create(
        string $type,
        string $name,
        string $url,
        ?string $apiKey,
        ?string $slug = null,
        bool $enabled = true,
        ?int $position = null,
        ?int $defaultQualityProfileId = null,
    ): ServiceInstance {
        $name = trim($name);
        $url  = trim($url);
        if ($name === '') {
            throw new \InvalidArgumentException('Instance name cannot be empty.');
        }
        if ($url === '') {
            throw new \InvalidArgumentException('Instance URL cannot be empty.');
        }
        // Defense in depth — even though every cURL call is already pinned to
        // CURLPROTO_HTTP|HTTPS, reject obviously invalid URLs at write time
        // so the row never lands in the DB. The shape half of the helper that
        // guards the settings Test-connection probes (no DNS on a save);
        // reasons surfaced verbatim ('scheme', 'host', …) so the admin form
        // can map them.
        if (($reason = HealthService::urlShapeReason($url)) !== null) {
            throw new \InvalidArgumentException(sprintf('Invalid instance URL (%s).', $reason));
        }
        if (!in_array($type, ServiceInstance::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown instance type "%s".', $type));
        }

        $finalSlug = $this->normalizeSlug($type, $slug, $name);
        if ($this->repository->findOneBySlug($type, $finalSlug) !== null) {
            throw new \InvalidArgumentException(sprintf(
                'A %s instance with slug "%s" already exists.',
                $type,
                $finalSlug,
            ));
        }

        $existing = $this->repository->findByType($type);
        $isFirst  = $existing === [];
        $autoPosition = $isFirst ? 0 : (max(array_map(fn ($i) => $i->getPosition(), $existing)) + 1);
        // Caller-supplied position wins when explicit — used by the v2
        // import path to preserve the original sidebar ordering when an
        // admin restores a backup. Falls back to "append at end" otherwise.
        $finalPosition = $position ?? $autoPosition;

        $apiKey = $apiKey !== null ? trim($apiKey) : null;
        $instance = new ServiceInstance(
            type:   $type,
            slug:   $finalSlug,
            name:   $name,
            url:    $url,
            apiKey: $apiKey !== '' ? $apiKey : null,
        );
        $instance->setEnabled($enabled);
        $instance->setIsDefault($isFirst); // first instance is automatically default
        $instance->setPosition($finalPosition);
        $instance->setDefaultQualityProfileId($defaultQualityProfileId);
        $this->repository->save($instance);
        $this->forgetLibrary($type, $finalSlug);
        $this->invalidate();
        return $instance;
    }

    /**
     * Update an existing instance. Slug change is honored but the caller
     * MUST have warned the user that bookmarks may break — the controller
     * is responsible for the UI confirmation.
     *
     * @throws \InvalidArgumentException on empty name/url or duplicate slug.
     */
    public function update(
        ServiceInstance $instance,
        string $name,
        string $url,
        ?string $apiKey,
        ?string $slug = null,
        ?bool $enabled = null,
        ?int $position = null,
        int|false|null $defaultQualityProfileId = false,
    ): ServiceInstance {
        $name = trim($name);
        $url  = trim($url);
        if ($name === '') {
            throw new \InvalidArgumentException('Instance name cannot be empty.');
        }
        if ($url === '') {
            throw new \InvalidArgumentException('Instance URL cannot be empty.');
        }
        if (($reason = HealthService::urlShapeReason($url)) !== null) {
            throw new \InvalidArgumentException(sprintf('Invalid instance URL (%s).', $reason));
        }

        $before = [$instance->getUrl(), $instance->getSlug(), $instance->getApiKey()];
        $instance->setName($name);
        $instance->setUrl($url);

        if ($slug !== null && $slug !== '' && $slug !== $instance->getSlug()) {
            $newSlug = ServiceInstance::slugify($slug);
            $clash = $this->repository->findOneBySlug($instance->getType(), $newSlug);
            if ($clash !== null && $clash->getId() !== $instance->getId()) {
                throw new \InvalidArgumentException(sprintf(
                    'A %s instance with slug "%s" already exists.',
                    $instance->getType(),
                    $newSlug,
                ));
            }
            $instance->setSlug($newSlug);
        }

        // Empty submission of the API key field means "unchanged" (Firefox
        // strips type=password autofill — same regression as v1.0 settings).
        if ($apiKey !== null) {
            $apiKey = trim($apiKey);
            if ($apiKey !== '') {
                $instance->setApiKey($apiKey);
            }
        }

        if ($enabled !== null) {
            $instance->setEnabled($enabled);
        }

        if ($position !== null) {
            $instance->setPosition($position);
        }

        // `false` = field absent, leave unchanged; null = explicit "None"
        // (fall back to the first profile); int = the chosen default profile.
        if ($defaultQualityProfileId !== false) {
            $instance->setDefaultQualityProfileId($defaultQualityProfileId);
        }

        $this->repository->save($instance);
        if ($before !== [$instance->getUrl(), $instance->getSlug(), $instance->getApiKey()]) {
            $this->forgetLibrary($instance->getType(), $before[1], $instance->getSlug());
        }
        $this->invalidate();
        return $instance;
    }

    /**
     * Forget the stored API key (review 2026-11-06, S2): used when an import
     * moves the instance to another host, so the key never travels there.
     */
    public function clearApiKey(ServiceInstance $instance): void
    {
        $instance->setApiKey(null);
        $this->repository->save($instance);
        $this->invalidate();
    }

    /**
     * Delete an instance. If it was the default, promote the next one of
     * the same type. Returns true if a row was actually deleted.
     */
    public function delete(ServiceInstance $instance): void
    {
        $wasDefault = $instance->isDefault();
        $type = $instance->getType();
        $this->repository->remove($instance);
        if ($wasDefault) {
            $this->promoteFirstToDefault($type);
        }
        $this->forgetLibrary($type, $instance->getSlug());
        $this->invalidate();
    }

    /**
     * Make $instance the default for its type, demoting the previous default.
     * Idempotent: a no-op if $instance is already the default.
     */
    public function setDefault(ServiceInstance $instance): void
    {
        if ($instance->isDefault()) {
            return;
        }
        foreach ($this->repository->findByType($instance->getType()) as $sibling) {
            if ($sibling->isDefault() && $sibling->getId() !== $instance->getId()) {
                $sibling->setIsDefault(false);
                $this->repository->save($sibling, flush: false);
            }
        }
        $instance->setIsDefault(true);
        $this->repository->save($instance);
        $this->invalidate();
    }

    /**
     * Auto-generate a unique slug from $explicitSlug (if provided) or $name.
     * If the resulting slug clashes, append `-2`, `-3`, … until unique.
     */
    private function normalizeSlug(string $type, ?string $explicitSlug, string $fallbackFromName): string
    {
        $base = $explicitSlug !== null && trim($explicitSlug) !== ''
            ? ServiceInstance::slugify($explicitSlug)
            : ServiceInstance::slugify($fallbackFromName);

        if ($this->repository->findOneBySlug($type, $base) === null) {
            return $base;
        }
        $n = 2;
        while ($this->repository->findOneBySlug($type, $base . '-' . $n) !== null) {
            $n++;
        }
        return $base . '-' . $n;
    }

    private function load(): void
    {
        if ($this->byType !== null) {
            return;
        }
        $this->byType = [];
        foreach (ServiceInstance::TYPES as $type) {
            $this->byType[$type] = $this->repository->findByType($type);
        }
    }
}
