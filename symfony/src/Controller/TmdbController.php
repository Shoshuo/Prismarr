<?php

namespace App\Controller;

use App\Service\Media\MediaLibraryCache;
use App\Entity\Media\WatchlistItem;
use App\Entity\ServiceInstance;
use App\Repository\Media\WatchlistItemRepository;
use App\Service\ConfigService;
use App\Service\Media\RadarrClient;
use App\Service\Media\SearchRanker;
use App\Service\Media\SearchVocabulary;
use App\Service\Media\SonarrClient;
use App\Service\Media\TmdbClient;
use App\Service\ServiceInstanceProvider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
class TmdbController extends AbstractController
{
    public function __construct(
        private readonly TmdbClient                $tmdb,
        private readonly RadarrClient              $radarr,
        private readonly SonarrClient              $sonarr,
        private readonly WatchlistItemRepository   $watchlistRepo,
        private readonly EntityManagerInterface     $em,
        private readonly ConfigService             $config,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly ServiceInstanceProvider   $instances,
        // Typo-correction vocabulary; nullable + last so positional test
        // constructions keep working (null = suggestions from TMDb probes only).
        private readonly ?SearchVocabulary $vocabulary = null,
        // DD-2 (review 2026-11-06): the Discover library index reads the
        // shared SWR library cache instead of downloading every library per
        // request (3 passes per page load). Nullable + last for the
        // positional test constructors.
        private readonly ?MediaLibraryCache $libraryCache = null,
    ) {}

    #[Route('/decouverte', name: 'tmdb_index')]
    public function index(): Response
    {
        $error = false;
        $trending = $trendingMovies = $trendingTv = [];
        $popMovies = $popTv = $upcoming = $onAir = $topMovies = $topTv = [];
        $library = [];

        try {
            $library = $this->buildLibraryIndex();

            $trendingRaw = $this->tmdb->getTrendingAll('week');
            if ($trendingRaw === null || ($trendingRaw['results'] ?? null) === null) {
                $error = true;
            } else {
                $trending       = $this->enrich($trendingRaw['results'] ?? [], $library);
                $trendingMovies = $this->enrich($this->tmdb->getTrendingMovies('week')['results'] ?? [], $library, 'movie');
                $trendingTv     = $this->enrich($this->tmdb->getTrendingTv('week')['results'] ?? [],     $library, 'tv');
                $popMovies      = $this->enrich($this->tmdb->getPopularMovies()['results'] ?? [],        $library, 'movie');
                $popTv          = $this->enrich($this->tmdb->getPopularTv()['results'] ?? [],            $library, 'tv');
                $upcoming       = $this->enrich($this->tmdb->getUpcomingMovies()['results'] ?? [],       $library, 'movie');
                $onAir          = $this->enrich($this->tmdb->getOnTheAirTv()['results'] ?? [],           $library, 'tv');
                $topMovies      = $this->enrich($this->tmdb->getTopRatedMovies()['results'] ?? [],       $library, 'movie');
                $topTv          = $this->enrich($this->tmdb->getTopRatedTv()['results'] ?? [],           $library, 'tv');
            }
        } catch (\Throwable $e) {
            $this->logger->warning('TMDb index failed', ['exception' => $e::class, 'message' => $e->getMessage()]);
            $error = true;
        }

        return $this->render('decouverte/index.html.twig', [
            'heroMovie' => $trendingMovies[0] ?? null,
            'heroTv'    => $trendingTv[0] ?? null,
            'trending'  => $trending,
            'popMovies' => $popMovies,
            'popTv'     => $popTv,
            'upcoming'  => $upcoming,
            'onAir'     => $onAir,
            'topMovies' => $topMovies,
            'topTv'     => $topTv,
            'error'     => $error,
            'service_url' => $this->config->get('tmdb_api_key') !== null ? 'api.themoviedb.org' : null,
        ]);
    }

    #[Route('/decouverte/section/{type}', name: 'tmdb_section', requirements: ['type' => 'trending|trending-movies|trending-tv|popular-movies|popular-tv|upcoming|on-air|top-movies|top-tv|now-playing|airing-today'])]
    public function section(string $type, Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $library = $this->buildLibraryIndex();

        [$data, $mediaType] = match ($type) {
            'trending'        => [$this->tmdb->getTrendingAll('week'),         null],
            'trending-movies' => [$this->tmdb->getTrendingMovies('week'),      'movie'],
            'trending-tv'     => [$this->tmdb->getTrendingTv('week'),          'tv'],
            'popular-movies'  => [$this->tmdb->getPopularMovies($page),        'movie'],
            'popular-tv'      => [$this->tmdb->getPopularTv($page),            'tv'],
            'upcoming'        => [$this->tmdb->getUpcomingMovies($page),       'movie'],
            'on-air'          => [$this->tmdb->getOnTheAirTv($page),           'tv'],
            'top-movies'      => [$this->tmdb->getTopRatedMovies($page),       'movie'],
            'top-tv'          => [$this->tmdb->getTopRatedTv($page),           'tv'],
            'now-playing'     => [$this->tmdb->getNowPlayingMovies($page),     'movie'],
            'airing-today'    => [$this->tmdb->getAiringTodayTv($page),        'tv'],
        };

        return $this->json([
            'results'       => $this->enrich($data['results'] ?? [], $library, $mediaType),
            'page'          => $data['page']          ?? $page,
            'total_pages'   => $data['total_pages']   ?? 1,
            'total_results' => $data['total_results'] ?? 0,
        ]);
    }

    #[Route('/decouverte/mes-recommandations', name: 'tmdb_my_recs')]
    public function myRecommendations(): JsonResponse
    {
        $library = $this->buildLibraryIndex();
        $seeds   = [];

        // Movie seeds: the 8 most recently added movies across every enabled
        // Radarr instance (post-v1.1.0 multi-instance: a single getMovies()
        // on the autowired client only sees the default instance, so users
        // running 2+ Radarrs would get heavily biased recommendations).
        // Dedup by tmdbId — same film mirrored across instances should still
        // count as one seed.
        $seenMovieTmdb = [];
        $movieRows = [];
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
            try {
                $client = $this->radarr->withInstance($inst);
                foreach ($client->getMovies() as $m) {
                    $tmdbId = (int) ($m['tmdbId'] ?? 0);
                    if (!$tmdbId || isset($seenMovieTmdb[$tmdbId])) continue;
                    $seenMovieTmdb[$tmdbId] = true;
                    $movieRows[] = ['tmdbId' => $tmdbId, 'added' => (string) ($m['added'] ?? '')];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb myRecommendations: radarr seed fetch failed', [
                    'instance' => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
            }
        }
        usort($movieRows, fn($a, $b) => strcmp($b['added'], $a['added']));
        foreach (array_slice($movieRows, 0, 8) as $row) {
            $seeds[] = ['type' => 'movie', 'id' => $row['tmdbId']];
        }

        // Series seeds: same approach across every Sonarr instance.
        $seenTvTmdb = [];
        $seriesRows = [];
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
            try {
                $client = $this->sonarr->withInstance($inst);
                foreach ($client->getRawAllSeries() as $s) {
                    $tmdbId = (int) ($s['tmdbId'] ?? 0);
                    if (!$tmdbId || isset($seenTvTmdb[$tmdbId])) continue;
                    $seenTvTmdb[$tmdbId] = true;
                    $seriesRows[] = ['tmdbId' => $tmdbId, 'added' => (string) ($s['added'] ?? '')];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb myRecommendations: sonarr seed fetch failed', [
                    'instance' => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
            }
        }
        usort($seriesRows, fn($a, $b) => strcmp($b['added'], $a['added']));
        foreach (array_slice($seriesRows, 0, 8) as $row) {
            $seeds[] = ['type' => 'tv', 'id' => $row['tmdbId']];
        }

        if (empty($seeds)) {
            return $this->json(['results' => [], 'seeds' => 0]);
        }

        // Aggregation: fetch /recommendations for each seed, count occurrences weighted by rating
        $aggregated = [];
        foreach ($seeds as $seed) {
            $recs = $seed['type'] === 'movie'
                ? ($this->tmdb->getMovieRecommendations($seed['id'])['results'] ?? [])
                : ($this->tmdb->getTvRecommendations($seed['id'])['results'] ?? []);

            foreach (array_slice($recs, 0, 15) as $r) {
                $tmdbId = (int) ($r['id'] ?? 0);
                if (!$tmdbId) continue;
                $key = $seed['type'] . '_' . $tmdbId;

                // Skip if already in library
                if ($seed['type'] === 'movie' && isset($library['movie'][$tmdbId])) continue;
                if ($seed['type'] === 'tv' && isset($library['tv']['tmdb_' . $tmdbId])) continue;

                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = ['item' => $r, 'type' => $seed['type'], 'score' => 0, 'hits' => 0];
                }
                $aggregated[$key]['score'] += (float) ($r['vote_average'] ?? 0) + (float) ($r['popularity'] ?? 0) / 50;
                $aggregated[$key]['hits']  += 1;
            }
        }

        // Sort by (hits DESC, score DESC)
        $sortFn = function ($a, $b) {
            if ($a['hits'] !== $b['hits']) return $b['hits'] <=> $a['hits'];
            return $b['score'] <=> $a['score'];
        };
        usort($aggregated, $sortFn);

        // Split movies / series
        $moviesAgg = array_filter($aggregated, fn($x) => $x['type'] === 'movie');
        $tvAgg     = array_filter($aggregated, fn($x) => $x['type'] === 'tv');

        // Top 40 per category + top 40 mixed
        $mapItem = function (array $x) use ($library): array {
            $it = $x['item'];
            $type = $x['type'];
            $title = $type === 'movie' ? ($it['title'] ?? '') : ($it['name'] ?? '');
            $date  = $type === 'movie' ? ($it['release_date'] ?? null) : ($it['first_air_date'] ?? null);
            $year  = $date ? (int) substr($date, 0, 4) : null;
            $tmdbId = (int) ($it['id'] ?? 0);
            $libInfo = $type === 'movie'
                ? ($library['movie'][$tmdbId] ?? null)
                : ($library['tv']['tmdb_' . $tmdbId] ?? null);
            return [
                'id'         => $tmdbId,
                'type'       => $type,
                'title'      => $title,
                'year'       => $year,
                'overview'   => $it['overview'] ?? null,
                'poster'     => TmdbClient::posterUrl($it['poster_path'] ?? null, 'w342'),
                'backdrop'   => TmdbClient::backdropUrl($it['backdrop_path'] ?? null, 'w780'),
                'vote'       => isset($it['vote_average']) ? round((float) $it['vote_average'], 1) : null,
                'vote_count' => (int) ($it['vote_count'] ?? 0),
                'in_library' => $libInfo !== null,
                // v1.1.0 — also surface the detailed status (downloaded /
                // missing / announced / inCinemas / unmonitored) so the hero
                // and trending cards show the right colour + label instead
                // of a flat "in library" green badge for movies that are
                // tracked but not yet downloadable (announced / inCinemas).
                'lib_status' => $libInfo['status'] ?? null,
                'lib_id'     => $libInfo['id']     ?? null,
                'lib_slug'   => $libInfo['slug']   ?? null, // DD-5: the instance that owns it
            ];
        };

        $moviesList = array_map($mapItem, array_slice(array_values($moviesAgg), 0, 40));
        $tvList     = array_map($mapItem, array_slice(array_values($tvAgg),     0, 40));

        // If a category has < 20 items, top up with filtered /popular (not in library, not already included)
        if (count($moviesList) < 20) {
            $existingIds = array_flip(array_column($moviesList, 'id'));
            $popular     = $this->tmdb->getPopularMovies()['results'] ?? [];
            foreach ($popular as $p) {
                if (count($moviesList) >= 40) break;
                $pid = (int) ($p['id'] ?? 0);
                if (!$pid || isset($existingIds[$pid])) continue;
                if (isset($library['movie'][$pid])) continue;
                $moviesList[] = $mapItem(['item' => $p, 'type' => 'movie', 'score' => 0, 'hits' => 0]);
                $existingIds[$pid] = true;
            }
        }

        if (count($tvList) < 20) {
            $existingIds = array_flip(array_column($tvList, 'id'));
            $popular     = $this->tmdb->getPopularTv()['results'] ?? [];
            foreach ($popular as $p) {
                if (count($tvList) >= 40) break;
                $pid = (int) ($p['id'] ?? 0);
                if (!$pid || isset($existingIds[$pid])) continue;
                if (isset($library['tv']['tmdb_' . $pid])) continue;
                $tvList[] = $mapItem(['item' => $p, 'type' => 'tv', 'score' => 0, 'hits' => 0]);
                $existingIds[$pid] = true;
            }
        }

        return $this->json([
            'results' => array_map($mapItem, array_slice($aggregated, 0, 40)),
            'movies'  => $moviesList,
            'tv'      => $tvList,
            'seeds'   => count($seeds),
        ]);
    }

    #[Route('/decouverte/filter', name: 'tmdb_filter')]
    public function filter(Request $request): JsonResponse
    {
        $type  = $request->query->get('type', 'movie');
        if (!in_array($type, ['movie', 'tv'], true)) $type = 'movie';

        $params = [];
        if ($g = $request->query->get('genres')) $params['with_genres'] = $g;
        if ($y = $request->query->get('year_min')) {
            $params[$type === 'movie' ? 'primary_release_date.gte' : 'first_air_date.gte'] = $y . '-01-01';
        }
        if ($y = $request->query->get('year_max')) {
            $params[$type === 'movie' ? 'primary_release_date.lte' : 'first_air_date.lte'] = $y . '-12-31';
        }
        if ($v = $request->query->get('vote_min')) $params['vote_average.gte'] = (float) $v;
        if ($v = $request->query->get('vote_count_min')) $params['vote_count.gte'] = (int) $v;
        if ($s = $request->query->get('sort')) $params['sort_by'] = $s;
        $params['page'] = max(1, (int) $request->query->get('page', 1));

        $data = $type === 'movie'
            ? $this->tmdb->discoverMovies($params)
            : $this->tmdb->discoverTv($params);

        $library = $this->buildLibraryIndex();
        return $this->json([
            'results'       => $this->enrich($data['results'] ?? [], $library, $type),
            'page'          => $data['page']          ?? 1,
            'total_pages'   => $data['total_pages']   ?? 1,
            'total_results' => $data['total_results'] ?? 0,
        ]);
    }

    #[Route('/decouverte/genres/{type}', name: 'tmdb_genres', requirements: ['type' => 'movie|tv'])]
    public function genres(string $type): JsonResponse
    {
        $data = $type === 'movie' ? $this->tmdb->getGenresMovies() : $this->tmdb->getGenresTv();
        return $this->json(['genres' => $data['genres'] ?? []]);
    }

    #[Route('/decouverte/resolve/{type}/{id}', name: 'tmdb_resolve', requirements: ['type' => 'movie|tv', 'id' => '\d+'])]
    public function resolve(string $type, int $id): JsonResponse
    {
        $detail = $type === 'movie' ? $this->tmdb->getMovie($id) : $this->tmdb->getTv($id);
        if (!$detail || empty($detail['id'])) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.not_found_tmdb')], 404);
        }

        if ($type === 'movie') {
            $year     = !empty($detail['release_date']) ? (int) substr($detail['release_date'], 0, 4) : 0;
            $tmdbId   = (int) $detail['id'];
            // Phase D #7 — instances that already own the movie + candidates
            // for the Phase E quick-add picker. Computed independently from
            // buildLibraryIndex() because that one only tracks the first
            // owning instance, while the picker needs the full set.
            $owners     = $this->collectMovieOwners($tmdbId);
            $candidates = $this->candidatesForType(ServiceInstance::TYPE_RADARR);
            return $this->json([
                'type'       => 'film',
                'id'         => $tmdbId,
                'tmdbId'     => $tmdbId,
                'title'      => $detail['title'] ?? '',
                'year'       => $year,
                'poster'     => TmdbClient::posterUrl($detail['poster_path'] ?? null, 'w342'),
                'inLibrary'  => $owners !== [],
                'instances'  => $owners,
                'candidates' => $candidates,
            ]);
        }

        // TV — we need a tvdbId for Sonarr
        $tvdbId = $detail['external_ids']['tvdb_id'] ?? null;
        $year   = !empty($detail['first_air_date']) ? (int) substr($detail['first_air_date'], 0, 4) : 0;

        if (!$tvdbId) {
            return $this->json([
                'error' => $this->translator->trans('decouverte.error.not_found_thetvdb'),
            ], 422);
        }

        // Anime detection (TMDb genre 16 = Animation + Japanese origin)
        $genres   = array_column($detail['genres'] ?? [], 'id');
        $origin   = $detail['origin_country'] ?? [];
        $isAnime  = in_array(16, $genres, true) && in_array('JP', $origin, true);

        $owners     = $this->collectSeriesOwners((int) $tvdbId, (int) $detail['id']);
        $candidates = $this->candidatesForType(ServiceInstance::TYPE_SONARR);

        return $this->json([
            'type'       => 'serie',
            'id'         => (int) $tvdbId,
            'tvdbId'     => (int) $tvdbId,
            'tmdbId'     => (int) $detail['id'],
            'title'      => $detail['name'] ?? '',
            'year'       => $year,
            'poster'     => TmdbClient::posterUrl($detail['poster_path'] ?? null, 'w342'),
            'inLibrary'  => $owners !== [],
            'instances'  => $owners,
            'candidates' => $candidates,
            'seriesType' => $isAnime ? 'anime' : 'standard',
        ]);
    }

    #[Route('/decouverte/detail/{type}/{id}', name: 'tmdb_detail', requirements: ['type' => 'movie|tv', 'id' => '\d+'])]
    public function detail(string $type, int $id): JsonResponse
    {
        $d = $type === 'movie' ? $this->tmdb->getMovie($id) : $this->tmdb->getTv($id);
        if (!$d || empty($d['id'])) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.not_found')], 404);
        }

        $library  = $this->buildLibraryIndex();
        $isMovie  = $type === 'movie';
        $title    = $isMovie ? ($d['title'] ?? '') : ($d['name'] ?? '');
        $date     = $isMovie ? ($d['release_date'] ?? null) : ($d['first_air_date'] ?? null);
        $year     = $date ? (int) substr($date, 0, 4) : null;
        $genres   = array_column($d['genres'] ?? [], 'name');
        $runtime  = $isMovie ? ($d['runtime'] ?? null) : ($d['episode_run_time'][0] ?? null);

        $libInfo = null;
        if ($isMovie) {
            $libInfo = $library['movie'][(int) $d['id']] ?? null;
        } else {
            $libInfo = $library['tv']['tmdb_' . (int) $d['id']] ?? null;
            if (!$libInfo && !empty($d['external_ids']['tvdb_id'])) {
                $libInfo = $library['tv']['tvdb_' . (int) $d['external_ids']['tvdb_id']] ?? null;
            }
        }
        $inLibrary = $libInfo !== null;

        // Cast top 8
        $cast = [];
        foreach (array_slice($d['credits']['cast'] ?? [], 0, 8) as $c) {
            $cast[] = [
                'name'      => $c['name'] ?? '',
                'character' => $c['character'] ?? '',
                'profile'   => TmdbClient::posterUrl($c['profile_path'] ?? null, 'w185'),
            ];
        }

        // Crew: director, creator (TV), key writers
        $crew = $this->pickCrew($d, $isMovie);

        // Trailer: priority Official EN > EN > Official FR > FR > Official any > any
        $trailer = $this->pickTrailer($d['videos']['results'] ?? []);
        // Additional trailers gallery (max 4)
        $gallery = $this->pickVideoGallery($d['videos']['results'] ?? [], $trailer['key'] ?? null);

        $similar = $isMovie
            ? ($this->tmdb->getMovieSimilar($id)['results'] ?? [])
            : ($this->tmdb->getTvSimilar($id)['results'] ?? []);
        $similar = $this->enrich(array_slice($similar, 0, 16), $library, $isMovie ? 'movie' : 'tv');

        // Watch providers (JustWatch via TMDb) — prefer FR, then US
        $providers = $this->pickProviders($d['watch/providers']['results'] ?? []);

        // Production companies + origin countries + languages
        $companies = [];
        foreach (array_slice($d['production_companies'] ?? [], 0, 6) as $c) {
            $companies[] = [
                'name' => $c['name'] ?? '',
                'logo' => !empty($c['logo_path']) ? TmdbClient::posterUrl($c['logo_path'], 'w154') : null,
            ];
        }
        $countries = array_column($d['production_countries'] ?? [], 'name');
        $spokenLanguages = array_column($d['spoken_languages'] ?? [], 'english_name');

        // Keywords / tags
        $keywords = [];
        $kwSource = $isMovie ? ($d['keywords']['keywords'] ?? []) : ($d['keywords']['results'] ?? []);
        foreach (array_slice($kwSource, 0, 10) as $k) {
            if (!empty($k['name'])) $keywords[] = $k['name'];
        }

        // Certification / rating per country (FR priority)
        $certification = $isMovie
            ? $this->pickMovieCertification($d['release_dates']['results'] ?? [])
            : $this->pickTvCertification($d['content_ratings']['results'] ?? []);

        // Movie-specific fields
        $budget  = $isMovie ? ($d['budget'] ?? 0)  : null;
        $revenue = $isMovie ? ($d['revenue'] ?? 0) : null;
        $collection = null;
        if ($isMovie && !empty($d['belongs_to_collection'])) {
            $col = $d['belongs_to_collection'];
            $collection = [
                'id'       => (int) ($col['id'] ?? 0),
                'name'     => $col['name'] ?? '',
                'poster'   => TmdbClient::posterUrl($col['poster_path'] ?? null, 'w342'),
                'backdrop' => TmdbClient::backdropUrl($col['backdrop_path'] ?? null, 'w780'),
            ];
        }

        // Series-specific fields
        $creators        = $isMovie ? [] : array_column($d['created_by'] ?? [], 'name');
        $nextEpisode     = !$isMovie && !empty($d['next_episode_to_air']) ? [
            'season'   => (int) ($d['next_episode_to_air']['season_number'] ?? 0),
            'episode'  => (int) ($d['next_episode_to_air']['episode_number'] ?? 0),
            'name'     => $d['next_episode_to_air']['name'] ?? '',
            'air_date' => $d['next_episode_to_air']['air_date'] ?? null,
        ] : null;
        $lastEpisode     = !$isMovie && !empty($d['last_episode_to_air']) ? [
            'season'   => (int) ($d['last_episode_to_air']['season_number'] ?? 0),
            'episode'  => (int) ($d['last_episode_to_air']['episode_number'] ?? 0),
            'name'     => $d['last_episode_to_air']['name'] ?? '',
            'air_date' => $d['last_episode_to_air']['air_date'] ?? null,
        ] : null;
        $networks        = $isMovie ? [] : array_map(fn($n) => [
            'name' => $n['name'] ?? '',
            'logo' => !empty($n['logo_path']) ? TmdbClient::posterUrl($n['logo_path'], 'w154') : null,
        ], $d['networks'] ?? []);

        // Seasons (series) — season 0 (specials) not featured on top but kept at the bottom
        $seasonsList = [];
        if (!$isMovie) {
            foreach ($d['seasons'] ?? [] as $s) {
                $seasonsList[] = [
                    'number'        => (int) ($s['season_number'] ?? 0),
                    'name'          => $s['name'] ?? '',
                    'episode_count' => (int) ($s['episode_count'] ?? 0),
                    'air_date'      => $s['air_date'] ?? null,
                    'overview'      => $s['overview'] ?? null,
                    'poster'        => TmdbClient::posterUrl($s['poster_path'] ?? null, 'w185'),
                    'vote'          => isset($s['vote_average']) ? round((float) $s['vote_average'], 1) : null,
                ];
            }
        }

        // Alternative titles — keep the ones relevant to the user's region
        // (locale-led) rather than a fixed FR-first whitelist.
        $altTitles = [];
        $altRegions = TmdbClient::regionPriority($this->translator->getLocale());
        $altSource = $isMovie ? ($d['alternative_titles']['titles'] ?? []) : ($d['alternative_titles']['results'] ?? []);
        foreach ($altSource as $at) {
            $cc = $at['iso_3166_1'] ?? '';
            if (!in_array($cc, $altRegions, true)) continue;
            $altTitles[] = ['country' => $cc, 'title' => $at['title'] ?? ''];
            if (count($altTitles) >= 6) break;
        }

        // Reviews (top 3, extrait court)
        $reviews = [];
        foreach (array_slice($d['reviews']['results'] ?? [], 0, 3) as $r) {
            $reviews[] = [
                'author'  => $r['author'] ?? 'Anonyme',
                'rating'  => $r['author_details']['rating'] ?? null,
                'content' => $r['content'] ?? '',
                'date'    => $r['created_at'] ?? null,
                'url'     => $r['url'] ?? null,
            ];
        }

        // Image gallery (TMDb backdrops, up to 8)
        $backdrops = [];
        foreach (array_slice($d['images']['backdrops'] ?? [], 0, 8) as $img) {
            $backdrops[] = [
                'thumb' => TmdbClient::backdropUrl($img['file_path'] ?? null, 'w300'),
                'full'  => TmdbClient::backdropUrl($img['file_path'] ?? null, 'w1280'),
            ];
        }

        return $this->json([
            'id'              => (int) $d['id'],
            'type'            => $type,
            'title'           => $title,
            'original'        => $isMovie ? ($d['original_title'] ?? '') : ($d['original_name'] ?? ''),
            'tagline'         => $d['tagline'] ?? null,
            'year'            => $year,
            'release'         => $date,
            'status'          => $d['status'] ?? null,
            'runtime'         => $runtime,
            'genres'          => $genres,
            'overview'        => $d['overview'] ?? null,
            'vote'            => isset($d['vote_average']) ? round((float) $d['vote_average'], 1) : null,
            'vote_count'      => (int) ($d['vote_count'] ?? 0),
            'popularity'      => isset($d['popularity']) ? round((float) $d['popularity'], 1) : null,
            'poster'          => TmdbClient::posterUrl($d['poster_path'] ?? null, 'w500'),
            'poster_path'     => $d['poster_path'] ?? null,
            'backdrop'        => TmdbClient::backdropUrl($d['backdrop_path'] ?? null, 'w1280'),
            'homepage'        => $d['homepage'] ?? null,
            'imdb_id'         => $d['imdb_id'] ?? ($d['external_ids']['imdb_id'] ?? null),
            'tvdb_id'         => $d['external_ids']['tvdb_id'] ?? null,
            'networks'        => $networks,
            'seasons'         => isset($d['number_of_seasons']) ? (int) $d['number_of_seasons'] : null,
            'episodes'        => isset($d['number_of_episodes']) ? (int) $d['number_of_episodes'] : null,
            'episode_runtime' => !$isMovie ? ($d['episode_run_time'][0] ?? null) : null,
            'in_production'   => !$isMovie ? (bool) ($d['in_production'] ?? false) : null,
            'last_air_date'   => !$isMovie ? ($d['last_air_date'] ?? null) : null,
            'next_episode'    => $nextEpisode,
            'last_episode'    => $lastEpisode,
            'creators'        => $creators,
            'original_language' => $d['original_language'] ?? null,
            'spoken_languages'  => $spokenLanguages,
            'countries'       => $countries,
            'companies'       => $companies,
            'collection'      => $collection,
            'budget'          => $budget,
            'revenue'         => $revenue,
            'keywords'        => $keywords,
            'certification'   => $certification,
            'providers'       => $providers,
            'cast'            => $cast,
            'crew'            => $crew,
            'trailer'         => $trailer,
            'video_gallery'   => $gallery,
            'seasons_list'    => $seasonsList,
            'alt_titles'      => $altTitles,
            'reviews'         => $reviews,
            'backdrops'       => $backdrops,
            'similar'         => $similar,
            'in_library'      => $inLibrary,
            'lib_status'      => $libInfo['status'] ?? null,
            'lib_id'          => $libInfo['id'] ?? null,
            'lib_slug'        => $libInfo['slug'] ?? null, // DD-5
        ]);
    }

    private function pickTrailer(array $videos): ?array
    {
        $yt = array_filter($videos, fn($v) => ($v['site'] ?? '') === 'YouTube');

        $score = function (array $v): int {
            $s = 0;
            if (($v['type'] ?? '') === 'Trailer') $s += 100;
            elseif (($v['type'] ?? '') === 'Teaser') $s += 50;
            if (($v['official'] ?? false) === true) $s += 40;
            $lang = strtolower($v['iso_639_1'] ?? '');
            if ($lang === 'en') $s += 20;           // EN is more reliable in terms of availability
            elseif ($lang === 'fr') $s += 15;
            // Prefer the most recent
            if (!empty($v['published_at'])) {
                $ts = strtotime($v['published_at']);
                if ($ts) $s += (int) (($ts - strtotime('2000-01-01')) / 86400 / 365);
            }
            return $s;
        };

        usort($yt, fn($a, $b) => $score($b) <=> $score($a));
        $first = reset($yt);
        if (!$first) return null;
        return ['key' => $first['key'], 'name' => $first['name'] ?? 'Trailer'];
    }

    private function pickVideoGallery(array $videos, ?string $excludeKey = null): array
    {
        $out = [];
        foreach ($videos as $v) {
            if (($v['site'] ?? '') !== 'YouTube') continue;
            if ($excludeKey !== null && ($v['key'] ?? '') === $excludeKey) continue;
            if (!in_array($v['type'] ?? '', ['Trailer', 'Teaser', 'Featurette', 'Behind the Scenes'], true)) continue;
            $out[] = [
                'key'  => $v['key'],
                'name' => $v['name'] ?? '',
                'type' => $v['type'] ?? '',
            ];
            if (count($out) >= 4) break;
        }
        return $out;
    }

    private function pickCrew(array $d, bool $isMovie): array
    {
        $crew = $d['credits']['crew'] ?? [];
        $byJob = [];
        foreach ($crew as $c) {
            $byJob[$c['job'] ?? ''][] = $c['name'] ?? '';
        }
        if ($isMovie) {
            return [
                'directors'    => array_values(array_unique($byJob['Director'] ?? [])),
                'writers'      => array_values(array_unique(array_merge($byJob['Screenplay'] ?? [], $byJob['Writer'] ?? [], $byJob['Story'] ?? []))),
                'composers'    => array_values(array_unique($byJob['Original Music Composer'] ?? [])),
                'cinematographers' => array_values(array_unique($byJob['Director of Photography'] ?? [])),
            ];
        }
        return [
            'directors'        => [],
            'writers'          => array_values(array_unique(array_merge($byJob['Writer'] ?? [], $byJob['Story'] ?? []))),
            'composers'        => array_values(array_unique($byJob['Original Music Composer'] ?? [])),
            'cinematographers' => [],
        ];
    }

    private function pickProviders(array $byCountry): array
    {
        foreach (TmdbClient::regionPriority($this->translator->getLocale(), array_keys($byCountry)) as $cc) {
            if (empty($byCountry[$cc])) continue;
            $p = $byCountry[$cc];
            $pack = [
                'country' => $cc,
                'link'    => $p['link'] ?? null,
                'flatrate' => array_map(fn($x) => [
                    'name' => $x['provider_name'] ?? '',
                    'logo' => !empty($x['logo_path']) ? TmdbClient::posterUrl($x['logo_path'], 'w92') : null,
                ], $p['flatrate'] ?? []),
                'rent'    => array_map(fn($x) => [
                    'name' => $x['provider_name'] ?? '',
                    'logo' => !empty($x['logo_path']) ? TmdbClient::posterUrl($x['logo_path'], 'w92') : null,
                ], $p['rent'] ?? []),
                'buy'     => array_map(fn($x) => [
                    'name' => $x['provider_name'] ?? '',
                    'logo' => !empty($x['logo_path']) ? TmdbClient::posterUrl($x['logo_path'], 'w92') : null,
                ], $p['buy'] ?? []),
            ];
            if ($pack['flatrate'] || $pack['rent'] || $pack['buy']) return $pack;
        }
        return [];
    }

    private function pickMovieCertification(array $results): ?string
    {
        foreach (TmdbClient::regionPriority($this->translator->getLocale()) as $cc) {
            foreach ($results as $r) {
                if (($r['iso_3166_1'] ?? '') !== $cc) continue;
                foreach ($r['release_dates'] ?? [] as $rd) {
                    if (!empty($rd['certification'])) return "[$cc] " . $rd['certification'];
                }
            }
        }
        return null;
    }

    private function pickTvCertification(array $results): ?string
    {
        foreach (TmdbClient::regionPriority($this->translator->getLocale()) as $cc) {
            foreach ($results as $r) {
                if (($r['iso_3166_1'] ?? '') !== $cc) continue;
                if (!empty($r['rating'])) return "[$cc] " . $r['rating'];
            }
        }
        return null;
    }

    #[Route('/decouverte/search', name: 'tmdb_search')]
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query->get('q', ''));
        if ($q === '' || strlen($q) < 2) {
            return $this->json(['results' => []]);
        }

        $page    = max(1, (int) $request->query->get('page', 1));
        $library = $this->buildLibraryIndex();
        $data    = $this->tmdb->searchMulti($q, $page);

        $results = array_values(array_filter(
            $data['results'] ?? [],
            fn($r) => in_array($r['media_type'] ?? '', ['movie', 'tv'], true)
        ));

        return $this->json([
            'results'     => $this->enrich($results, $library),
            'page'        => $data['page']        ?? 1,
            'total_pages' => $data['total_pages'] ?? 1,
        ]);
    }

    /** Wall-clock budget for smartSearch's worst path (~13 sequential TMDb calls). */
    private const SMART_SEARCH_TIME_LIMIT = 120;

    /**
     * Search page backend. With a query: TMDb multi-search (two pages), people
     * pulled out, movies/series filtered and ranked by SearchRanker, the top
     * hit returned as "best" with its genres. Without a query but with
     * filters: a TMDb discover browse. Every item carries its library status.
     */
    #[Route('/decouverte/recherche', name: 'tmdb_smart_search', methods: ['GET'])]
    public function smartSearch(Request $request): JsonResponse
    {
        // Up to ~13 sequential TMDb calls (15 s timeout each) on the worst path;
        // don't let a wall-clock PHP_MAX_EXECUTION_TIME kill it mid-flight.
        set_time_limit(self::SMART_SEARCH_TIME_LIMIT);
        $type = (string) $request->query->get('type', 'all');
        if (!in_array($type, ['all', 'movie', 'tv'], true)) {
            $type = 'all';
        }
        $sort = (string) $request->query->get('sort', 'relevance');
        if (!in_array($sort, SearchRanker::SORTS, true)) {
            $sort = 'relevance';
        }
        $yearOf = static function (mixed $v): ?int {
            $y = (int) $v;
            return $y >= 1870 && $y <= 2100 ? $y : null;
        };
        $filters = [
            'type'     => $type,
            'genre'    => ($g = (int) $request->query->get('genre', 0)) > 0 ? $g : null,
            'year_min' => $yearOf($request->query->get('year_min')),
            'year_max' => $yearOf($request->query->get('year_max')),
            'vote_min' => max(0.0, min(10.0, (float) $request->query->get('vote_min', 0))),
        ];
        $hideOwned = $request->query->getBoolean('hide_owned');
        // Capped: a title never needs more, and one query can fan out into
        // several (cached) TMDb calls once typo correction kicks in.
        $query = mb_substr(trim((string) $request->query->get('q', '')), 0, 100);

        try {
            $library = $this->buildLibraryIndex();

            if (mb_strlen($query) >= 2) {
                [$terms, $yearHint] = SearchRanker::splitYear($query);
                $payload = $this->searchPayload($terms, $yearHint, $filters, $sort, $hideOwned, $library);

                // "Did you mean": only when the query found little. With no
                // result at all, search the correction straight away (and say
                // so); otherwise just offer it.
                $suggestion = null;
                if ($payload['total'] < 3 && !$request->query->getBoolean('exact')) {
                    // Completion ("pokemo" → "Pokémon") only when nothing was found:
                    // with results on screen, a half-typed word is just being typed.
                    $suggestion = SearchRanker::suggest($terms, $this->suggestionCandidates($terms, $payload['candidates']), $payload['total'] === 0);
                }
                $correctedFrom = null;
                $literalIsObscure = $payload['total'] === 0
                    || ($payload['best_person'] === null && (float) ($payload['best']['popularity'] ?? 0) < 5);
                if ($suggestion !== null && $literalIsObscure) {
                    $corrected = $this->searchPayload($suggestion, $yearHint, $filters, $sort, $hideOwned, $library);
                    if ($corrected['total'] > 0) {
                        $payload = $corrected;
                        $correctedFrom = $query;
                        $suggestion = null;
                    }
                }

                return $this->json([
                    'mode'           => 'search',
                    'best'           => $payload['best'],
                    'best_person'    => $payload['best_person'],
                    'results'        => $payload['results'],
                    'people'         => $payload['people'],
                    'total'          => $payload['total'],
                    'suggestion'     => $suggestion,
                    'corrected_from' => $correctedFrom,
                    'corrected_to'   => $correctedFrom !== null ? $payload['terms'] : null,
                ]);
            }

            // No query: browse with the filters (both types when "all").
            $page = max(1, min(500, $request->query->getInt('page', 1)));
            $items = [];
            $totalPages = 1;
            foreach ($type === 'all' ? ['movie', 'tv'] : [$type] as $t) {
                $params = ['page' => $page, 'sort_by' => $this->discoverSort($sort, $t)];
                if ($filters['genre']) {
                    $params['with_genres'] = $filters['genre'];
                }
                $dateField = $t === 'movie' ? 'primary_release_date' : 'first_air_date';
                if ($filters['year_min']) {
                    $params[$dateField . '.gte'] = $filters['year_min'] . '-01-01';
                }
                if ($filters['year_max']) {
                    $params[$dateField . '.lte'] = $filters['year_max'] . '-12-31';
                } elseif ($sort === 'newest') {
                    $params[$dateField . '.lte'] = date('Y-m-d'); // released, not announced
                }
                if ($filters['vote_min'] > 0 || $sort === 'vote') {
                    $params['vote_average.gte'] = $filters['vote_min'];
                    $params['vote_count.gte'] = 100; // a 10/10 from 3 votes is noise
                }
                $data = $t === 'movie' ? $this->tmdb->discoverMovies($params) : $this->tmdb->discoverTv($params);
                foreach ($data['results'] ?? [] as $r) {
                    $r['media_type'] = $t;
                    $items[] = $r;
                }
                $totalPages = max($totalPages, min(500, (int) ($data['total_pages'] ?? 1)));
            }
            $items = SearchRanker::sort($items, $sort === 'relevance' ? 'popularity' : $sort);
            $results = $this->enrich($items, $library);
            if ($hideOwned) {
                $results = array_values(array_filter($results, fn($it) => !$it['in_library']));
            }

            return $this->json([
                'mode'        => 'discover',
                'best'        => null,
                'results'     => $results,
                'people'      => [],
                'page'        => $page,
                'total_pages' => $totalPages,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('TMDb smart search failed', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return $this->json(['mode' => 'error', 'best' => null, 'results' => [], 'people' => []], 502);
        }
    }

    /**
     * One text search: TMDb multi-search (two pages, plus the accent-free
     * spelling, since TMDb finds "pokemo" but not "pokémo"), people pulled
     * out (only those somewhat known, or an exact name), movies/series
     * filtered, ranked and library-enriched, the top hit as "best" with its
     * genres. Also returns every title/name seen with its popularity, as
     * candidates for the "did you mean" suggestion.
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $library
     * @return array{terms: string, best: ?array, results: list<array>, people: list<array>, total: int, candidates: list<array{label: string, popularity: float}>}
     */
    private function searchPayload(string $terms, ?int $yearHint, array $filters, string $sort, bool $hideOwned, array $library): array
    {
        $normalized = SearchRanker::normalize($terms);
        $pages = [];
        $first = $this->tmdb->searchMulti($terms, 1);
        $pages[] = $first;
        if (($first['total_pages'] ?? 1) > 1) {
            $pages[] = $this->tmdb->searchMulti($terms, 2);
        }
        $plain = SearchRanker::stripAccents($terms);
        if ($plain !== $terms) {
            $pages[] = $this->tmdb->searchMulti($plain, 1);
        }

        $raw = [];
        $people = [];
        $seen = [];
        $candidates = [];
        foreach ($pages as $data) {
            foreach ($data['results'] ?? [] as $r) {
                $candidates = array_merge($candidates, self::labelsOf($r));
                if (($r['media_type'] ?? '') === 'person') {
                    $name = (string) ($r['name'] ?? '');
                    $known = (float) ($r['popularity'] ?? 0) >= 1.5 || SearchRanker::normalize($name) === $normalized;
                    if ($name !== '' && $known && count($people) < 6 && !isset($seen['person_' . ($r['id'] ?? 0)])) {
                        $seen['person_' . ($r['id'] ?? 0)] = true;
                        $people[] = [
                            'id'         => (int) ($r['id'] ?? 0),
                            'popularity' => (float) ($r['popularity'] ?? 0),
                            'name'    => $name,
                            'profile' => TmdbClient::posterUrl($r['profile_path'] ?? null, 'w185'),
                            'known'   => (string) ($r['known_for_department'] ?? ''),
                            'titles'  => array_values(array_filter(array_map(
                                fn($k) => $k['title'] ?? $k['name'] ?? null,
                                array_slice($r['known_for'] ?? [], 0, 3),
                            ))),
                        ];
                    }
                    continue;
                }
                $t = SearchRanker::type($r);
                $key = $t . '_' . ($r['id'] ?? 0);
                if ($t === null || isset($seen[$key]) || !SearchRanker::matches($r, $filters)) {
                    continue;
                }
                $seen[$key] = true;
                $raw[] = $r;
            }
        }

        // Most known first; namesakes ("Christopher Nolan" ×4) collapse to the best known.
        usort($people, fn($a, $b) => $b['popularity'] <=> $a['popularity']);
        $byName = [];
        foreach ($people as $person) {
            $byName[SearchRanker::normalize($person['name'])] ??= $person;
        }
        $people = array_values($byName);

        $ranked = SearchRanker::sort($raw, $sort, $normalized, $yearHint);
        $results = $this->enrich($ranked, $library);
        if ($hideOwned) {
            $results = array_values(array_filter($results, fn($it) => !$it['in_library']));
        }

        $best = null;
        if ($results !== []) {
            $best = array_shift($results);
            $rawBest = $this->findRaw($ranked, $best['type'], $best['id']);
            $best['genres'] = $this->genreNames($best['type'], $rawBest['genre_ids'] ?? []);
            $best['original_title'] = $rawBest['original_title'] ?? $rawBest['original_name'] ?? null;
        }

        // Query = a known person's exact name, and no title is called that:
        // the person takes the top card and the titles go back to the grid.
        $bestPerson = null;
        if ($people !== [] && SearchRanker::normalize($people[0]['name']) === $normalized && $people[0]['popularity'] >= 3
            && !($best && SearchRanker::normalize((string) $best['title']) === $normalized)) {
            $bestPerson = $people[0];
            array_shift($people);
            if ($best !== null) {
                array_unshift($results, $best);
                $best = null;
            }
        }

        return [
            'terms'       => $terms,
            'best_person' => $bestPerson,
            'best'       => $best,
            'results'    => $results,
            'people'     => $people,
            'total'      => count($results) + ($best ? 1 : 0) + ($bestPerson ? 1 : 0),
            'candidates' => $candidates,
        ];
    }

    /**
     * Titles/names to test a mistyped query against, with their popularity:
     * what the search returned; searches on shorter starts of the query (a
     * typo late in the word still matches its first letters: "incepsion" →
     * "incep"); each word of a multi-word query on its own ("cristopher nolan"
     * → "nolan"); and the SearchVocabulary of well-known titles and people,
     * which reaches a famous title even when the typo is early ("pokumon").
     * Every TMDb call is cached by TmdbClient; the vocabulary never fetches.
     *
     * @param list<array{label: string, popularity: float}> $seen
     * @return list<array{label: string, popularity: float}>
     */
    private function suggestionCandidates(string $terms, array $seen): array
    {
        $candidates = $seen;
        $plain = SearchRanker::normalize($terms);
        $probes = [];
        for ($len = strlen($plain) - 1; $len >= 5 && count($probes) < 4; $len--) {
            $probes[] = rtrim(substr($plain, 0, $len));
        }
        $words = array_filter(explode(' ', $plain), fn($w) => strlen($w) >= 4);
        if (count($words) > 1) {
            $probes = array_merge($probes, array_slice($words, 0, 2));
        }
        foreach (array_unique(array_filter($probes, fn($p) => strlen($p) >= 4)) as $probe) {
            foreach ($this->tmdb->searchMulti($probe, 1)['results'] ?? [] as $r) {
                $candidates = array_merge($candidates, self::labelsOf($r));
            }
        }

        return array_merge($candidates, $this->vocabulary?->read() ?? []);
    }

    /**
     * Display and original titles (or a person's name) of a TMDb item, each
     * with the item's popularity.
     *
     * @param array<string, mixed> $r
     * @return list<array{label: string, popularity: float}>
     */
    private static function labelsOf(array $r): array
    {
        $popularity = (float) ($r['popularity'] ?? 0);
        $out = [];
        foreach (array_unique(array_filter([
            $r['title'] ?? $r['name'] ?? null,
            $r['original_title'] ?? $r['original_name'] ?? null,
        ], 'is_string')) as $label) {
            $out[] = ['label' => $label, 'popularity' => $popularity];
        }

        return $out;
    }

    private function discoverSort(string $sort, string $type): string
    {
        return match ($sort) {
            'vote'   => 'vote_average.desc',
            'newest' => $type === 'movie' ? 'primary_release_date.desc' : 'first_air_date.desc',
            default  => 'popularity.desc',
        };
    }

    /**
     * @param list<array<string, mixed>> $raw
     * @return array<string, mixed>
     */
    private function findRaw(array $raw, string $type, int $id): array
    {
        foreach ($raw as $r) {
            if (SearchRanker::type($r) === $type && (int) ($r['id'] ?? 0) === $id) {
                return $r;
            }
        }
        return [];
    }

    /**
     * @param list<int|string> $ids
     * @return list<string>
     */
    private function genreNames(string $type, array $ids): array
    {
        $list = ($type === 'movie' ? $this->tmdb->getGenresMovies() : $this->tmdb->getGenresTv())['genres'] ?? [];
        $map = array_column($list, 'name', 'id');
        return array_values(array_filter(array_map(fn($id) => $map[(int) $id] ?? null, $ids)));
    }

    // ─── Enriched discovery ─────────────────────────────────

    #[Route('/decouverte/explorer', name: 'tmdb_explorer')]
    public function explorer(): Response
    {
        return $this->render('decouverte/explorer.html.twig');
    }

    #[Route('/decouverte/collection/search', name: 'tmdb_collection_search')]
    public function collectionSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query->get('q', ''));
        if (strlen($q) < 2) return $this->json(['results' => []]);

        $data = $this->tmdb->searchCollection($q);
        $results = [];
        foreach (array_slice($data['results'] ?? [], 0, 10) as $c) {
            $results[] = [
                'id'     => (int) ($c['id'] ?? 0),
                'name'   => $c['name'] ?? '',
                'poster' => TmdbClient::posterUrl($c['poster_path'] ?? null, 'w92'),
            ];
        }
        return $this->json(['results' => $results]);
    }

    #[Route('/decouverte/collection/{id}', name: 'tmdb_collection', requirements: ['id' => '\d+'])]
    public function collection(int $id): JsonResponse
    {
        $data = $this->tmdb->getCollection($id);
        if (!$data || empty($data['parts'])) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.collection_not_found')], 404);
        }

        $library = $this->buildLibraryIndex();
        return $this->json([
            'name'    => $data['name'] ?? '',
            'poster'  => TmdbClient::posterUrl($data['poster_path'] ?? null, 'w342'),
            'results' => $this->enrich($data['parts'] ?? [], $library, 'movie'),
        ]);
    }

    #[Route('/decouverte/person/search', name: 'tmdb_person_search')]
    public function personSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query->get('q', ''));
        if (strlen($q) < 2) return $this->json(['results' => []]);

        $data = $this->tmdb->searchPerson($q);
        $results = [];
        foreach (array_slice($data['results'] ?? [], 0, 8) as $p) {
            $results[] = [
                'id'      => (int) ($p['id'] ?? 0),
                'name'    => $p['name'] ?? '',
                'profile' => TmdbClient::posterUrl($p['profile_path'] ?? null, 'w185'),
                'known'   => $p['known_for_department'] ?? '',
            ];
        }
        return $this->json(['results' => $results]);
    }

    #[Route('/decouverte/person/{id}', name: 'tmdb_person', requirements: ['id' => '\d+'])]
    public function person(int $id): JsonResponse
    {
        $person  = $this->tmdb->getPerson($id);
        $credits = $this->tmdb->getPersonCombinedCredits($id);
        if (!$person || !$credits) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.person_not_found')], 404);
        }

        $library = $this->buildLibraryIndex();

        // Merge cast + crew, deduplicate by id+type
        $all = array_merge($credits['cast'] ?? [], $credits['crew'] ?? []);
        $seen = [];
        $items = [];
        foreach ($all as $c) {
            $mType = $c['media_type'] ?? '';
            if (!in_array($mType, ['movie', 'tv'], true)) continue;
            $key = $mType . '_' . ($c['id'] ?? 0);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $items[] = $c;
        }

        // Sort by popularity desc
        usort($items, fn($a, $b) => ($b['popularity'] ?? 0) <=> ($a['popularity'] ?? 0));

        return $this->json([
            'name'    => $person['name'] ?? '',
            'profile' => TmdbClient::posterUrl($person['profile_path'] ?? null, 'w342'),
            'bio'     => $person['biography'] ?? null,
            'results' => $this->enrich(array_slice($items, 0, 40), $library),
        ]);
    }

    // ─── Watchlist ──────────────────────────────────────────

    #[Route('/decouverte/watchlist', name: 'tmdb_watchlist')]
    public function watchlist(): Response
    {
        $items = $this->watchlistRepo->findAllOrdered();
        $library = $this->buildLibraryIndex();

        $list = [];
        foreach ($items as $w) {
            $inLib = $w->getMediaType() === 'movie'
                ? isset($library['movie'][$w->getTmdbId()])
                : isset($library['tv']['tmdb_' . $w->getTmdbId()]);
            $list[] = [
                'id'        => $w->getId(),
                'tmdbId'    => $w->getTmdbId(),
                'type'      => $w->getMediaType(),
                'title'     => $w->getTitle(),
                'poster'    => TmdbClient::posterUrl($w->getPosterPath(), 'w342'),
                'vote'      => $w->getVote(),
                'year'      => $w->getYear(),
                'addedAt'   => $w->getAddedAt()->format('Y-m-d H:i'),
                'notes'     => $w->getNotes(),
                'in_library' => $inLib,
            ];
        }

        return $this->render('decouverte/watchlist.html.twig', [
            'items' => $list,
        ]);
    }

    // No CSRF token: internal app, routes protected by class-level #[IsGranted('ROLE_USER')].
    #[Route('/decouverte/watchlist/toggle', name: 'tmdb_watchlist_toggle', methods: ['POST'])]
    public function watchlistToggle(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $tmdbId   = (int) ($data['tmdb_id'] ?? 0);
        $type     = ($data['type'] ?? '');
        if (!$tmdbId || !in_array($type, ['movie', 'tv'], true)) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.invalid_params')], 400);
        }

        // DD-7 (review 2026-11-06): the client may state its intent
        // (`action`: add | remove) so a stale client-side index can never
        // invert it; without it the legacy flip is kept.
        $action = is_string($data['action'] ?? null) ? $data['action'] : null;

        $existing = $this->watchlistRepo->findByTmdb($tmdbId, $type);
        if ($existing) {
            if ($action === 'add') {
                return $this->json(['action' => 'added', 'tmdb_id' => $tmdbId, 'type' => $type, 'id' => $existing->getId()]);
            }
            $this->em->remove($existing);
            $this->em->flush();
            return $this->json(['action' => 'removed', 'tmdb_id' => $tmdbId, 'type' => $type]);
        }
        if ($action === 'remove') {
            return $this->json(['action' => 'removed', 'tmdb_id' => $tmdbId, 'type' => $type]);
        }

        $title = is_string($data['title'] ?? null) && trim($data['title']) !== '' ? $data['title'] : 'Sans titre';
        $item = new WatchlistItem();
        $item->setTmdbId($tmdbId)
             ->setMediaType($type)
             ->setTitle($title)
             ->setPosterPath(is_string($data['poster_path'] ?? null) ? $data['poster_path'] : null)
             ->setVote(is_numeric($data['vote'] ?? null) ? (float) $data['vote'] : null)
             ->setYear(is_numeric($data['year'] ?? null) ? (int) $data['year'] : null);

        try {
            $this->em->persist($item);
            $this->em->flush();
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // A double-click raced us: the item is there, report it as such.
            return $this->json(['action' => 'added', 'tmdb_id' => $tmdbId, 'type' => $type]);
        }

        return $this->json(['action' => 'added', 'tmdb_id' => $tmdbId, 'type' => $type, 'id' => $item->getId()]);
    }

    // No CSRF token: internal app, routes protected by class-level #[IsGranted('ROLE_USER')].
    #[Route('/decouverte/watchlist/notes/{id}', name: 'tmdb_watchlist_notes', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function watchlistNotes(int $id, Request $request): JsonResponse
    {
        $item = $this->watchlistRepo->find($id);
        if (!$item) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.not_found')], 404);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $item->setNotes(is_string($data['notes'] ?? null) ? $data['notes'] : null);
        $this->em->flush();

        return $this->json(['ok' => true]);
    }

    // No CSRF token: internal app, routes protected by class-level #[IsGranted('ROLE_USER')].
    #[Route('/decouverte/watchlist/remove/{id}', name: 'tmdb_watchlist_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function watchlistRemove(int $id): JsonResponse
    {
        $item = $this->watchlistRepo->find($id);
        if (!$item) {
            return $this->json(['error' => $this->translator->trans('decouverte.error.not_found')], 404);
        }

        $this->em->remove($item);
        $this->em->flush();

        return $this->json(['ok' => true]);
    }

    #[Route('/decouverte/watchlist/status', name: 'tmdb_watchlist_status')]
    public function watchlistStatus(): JsonResponse
    {
        return $this->json(['index' => $this->watchlistRepo->getWatchlistIndex()]);
    }

    /**
     * Build an index {movie:[tmdbIds], tv:[tvdbIds/tmdbIds]} to flag
     * "already in library" on TMDb cards.
     *
     * Phase D — fan out across every enabled Radarr/Sonarr instance so a
     * movie present only on Radarr 4K still gets the in-library badge.
     * The first instance to surface a given tmdbId/tvdbId wins; the slug
     * is stamped onto the entry so the caller can deep-link to the right
     * instance via /medias/<slug>/films?open=<id>. A future Phase E may
     * surface the full list of owning instances for a picker UI; the
     * current single-winner model preserves the existing call-site API.
     */
    private function buildLibraryIndex(): array
    {
        $movieIds = [];
        $tvIds    = [];

        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
            try {
                $bound  = $this->radarr->withInstance($inst);
                $movies = $this->libraryCache !== null
                    ? $this->libraryCache->movies($inst->getSlug(), fn() => $bound->getMovies(RadarrClient::LIBRARY_TIMEOUT))
                    : $bound->getMovies(RadarrClient::LIBRARY_TIMEOUT);
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb buildLibraryIndex radarr failed', [
                    'instance'  => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
                continue;
            }
            foreach ($movies as $m) {
                if (empty($m['tmdbId'])) continue;
                $tmdbId = (int) $m['tmdbId'];
                if (isset($movieIds[$tmdbId])) continue; // first instance wins
                // Status: downloaded / missing / announced / inCinemas / unmonitored
                $hasFile   = !empty($m['hasFile']);
                $monitored = !empty($m['monitored']);
                $status    = $m['status'] ?? 'released';
                if (!$monitored) {
                    $libStatus = 'unmonitored';
                } elseif ($hasFile) {
                    $libStatus = 'downloaded';
                } elseif ($status === 'announced') {
                    $libStatus = 'announced';
                } elseif ($status === 'inCinemas') {
                    $libStatus = 'inCinemas';
                } else {
                    $libStatus = 'missing';
                }
                $movieIds[$tmdbId] = [
                    'id'     => (int) $m['id'],
                    'status' => $libStatus,
                    'slug'   => $inst->getSlug(),
                ];
            }
        }

        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
            try {
                $allSeries = $this->sonarr->withInstance($inst)->getRawAllSeries(SonarrClient::LIBRARY_TIMEOUT);
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb buildLibraryIndex sonarr failed', [
                    'instance'  => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
                continue;
            }
            foreach ($allSeries as $s) {
                $tvdbId = !empty($s['tvdbId']) ? (int) $s['tvdbId'] : null;
                $tmdbId = !empty($s['tmdbId']) ? (int) $s['tmdbId'] : null;
                $monitored    = !empty($s['monitored']);
                $stats        = $s['statistics'] ?? [];
                $fileCount    = (int) ($stats['episodeFileCount'] ?? 0);
                $totalEps     = (int) ($stats['episodeCount'] ?? 0);
                $seriesStatus = $s['status'] ?? '';

                if (!$monitored) {
                    $libStatus = 'unmonitored';
                } elseif ($totalEps > 0 && $fileCount >= $totalEps) {
                    $libStatus = 'downloaded';
                } elseif ($fileCount > 0) {
                    $libStatus = 'partial';
                } elseif ($seriesStatus === 'upcoming') {
                    $libStatus = 'announced';
                } else {
                    $libStatus = 'missing';
                }

                $info = [
                    'id'     => (int) $s['id'],
                    'status' => $libStatus,
                    'slug'   => $inst->getSlug(),
                ];

                if ($tvdbId && !isset($tvIds['tvdb_' . $tvdbId])) {
                    $tvIds['tvdb_' . $tvdbId] = $info;
                }
                if ($tmdbId && !isset($tvIds['tmdb_' . $tmdbId])) {
                    $tvIds['tmdb_' . $tmdbId] = $info;
                }

                if ($tvdbId && !$tmdbId) {
                    $resolved = $this->tmdb->findTmdbIdByTvdbId($tvdbId);
                    if ($resolved && !isset($tvIds['tmdb_' . $resolved])) {
                        $tvIds['tmdb_' . $resolved] = $info;
                    }
                }
            }
        }

        return ['movie' => $movieIds, 'tv' => $tvIds];
    }

    /**
     * Enrich each TMDb item with: normalized type, title, year, poster URL,
     * in_library flag.
     */
    private function enrich(array $items, array $library, ?string $forceType = null): array
    {
        $out = [];
        foreach ($items as $it) {
            $type = $forceType ?? ($it['media_type'] ?? null);
            if (!in_array($type, ['movie', 'tv'], true)) {
                continue;
            }

            $title = $type === 'movie' ? ($it['title'] ?? '') : ($it['name'] ?? '');
            $date  = $type === 'movie' ? ($it['release_date'] ?? null) : ($it['first_air_date'] ?? null);
            $year  = $date ? (int) substr($date, 0, 4) : null;

            $libInfo = null;
            if ($type === 'movie') {
                $libInfo = $library['movie'][(int) ($it['id'] ?? 0)] ?? null;
            } else {
                $libInfo = $library['tv']['tmdb_' . (int) ($it['id'] ?? 0)] ?? null;
            }

            $out[] = [
                'id'          => (int) ($it['id'] ?? 0),
                'type'        => $type,
                'title'       => $title,
                'year'        => $year,
                'release'     => $date,
                'overview'    => $it['overview']      ?? null,
                'poster'      => TmdbClient::posterUrl($it['poster_path'] ?? null, 'w342'),
                'poster_hi'   => TmdbClient::posterUrl($it['poster_path'] ?? null, 'w500'),
                'backdrop'    => TmdbClient::backdropUrl($it['backdrop_path'] ?? null, 'w780'),
                'vote'        => isset($it['vote_average']) ? round((float) $it['vote_average'], 1) : null,
                'vote_count'  => (int) ($it['vote_count'] ?? 0),
                'popularity'  => $it['popularity'] ?? null,
                'in_library'  => $libInfo !== null,
                'lib_status'  => $libInfo['status'] ?? null,
                'lib_id'      => $libInfo['id'] ?? null,
                'lib_slug'    => $libInfo['slug'] ?? null, // DD-5: links must target the owning instance
            ];
        }
        return $out;
    }

    /**
     * Phase D #7 — full list of Radarr instances that already own the movie
     * with the given tmdbId, not just the first one (that's
     * buildLibraryIndex's job). Feeds the quick-add picker so the user can
     * see "Already in Radarr 1080p AND Radarr 4K" rather than just the
     * winning slug.
     *
     * @return list<array{slug: string, name: string, id: int, status: string}>
     */
    private function collectMovieOwners(int $tmdbId): array
    {
        $owners = [];
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_RADARR) as $inst) {
            try {
                foreach ($this->radarr->withInstance($inst)->getMovies() as $m) {
                    if ((int) ($m['tmdbId'] ?? 0) !== $tmdbId) continue;
                    $owners[] = [
                        'slug'   => $inst->getSlug(),
                        'name'   => $inst->getName(),
                        'id'     => (int) ($m['id'] ?? 0),
                        'status' => !empty($m['hasFile']) ? 'downloaded' : (!empty($m['monitored']) ? 'missing' : 'unmonitored'),
                    ];
                    break; // one entry per instance — same tmdbId can't be on the same Radarr twice
                }
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb resolve owners radarr failed', [
                    'instance'  => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
            }
        }
        return $owners;
    }

    /**
     * Same as collectMovieOwners but for Sonarr — matched on either tvdbId
     * (canonical) or tmdbId (fallback Sonarr also stores).
     *
     * @return list<array{slug: string, name: string, id: int, status: string}>
     */
    private function collectSeriesOwners(int $tvdbId, int $tmdbId): array
    {
        $owners = [];
        foreach ($this->instances->getEnabled(ServiceInstance::TYPE_SONARR) as $inst) {
            try {
                foreach ($this->sonarr->withInstance($inst)->getRawAllSeries() as $s) {
                    $matchTvdb = $tvdbId > 0 && (int) ($s['tvdbId'] ?? 0) === $tvdbId;
                    $matchTmdb = $tmdbId > 0 && (int) ($s['tmdbId'] ?? 0) === $tmdbId;
                    if (!$matchTvdb && !$matchTmdb) continue;
                    $stats     = $s['statistics'] ?? [];
                    $fileCount = (int) ($stats['episodeFileCount'] ?? 0);
                    $totalEps  = (int) ($stats['episodeCount'] ?? 0);
                    if (!($s['monitored'] ?? false)) {
                        $status = 'unmonitored';
                    } elseif ($totalEps > 0 && $fileCount >= $totalEps) {
                        $status = 'downloaded';
                    } elseif ($fileCount > 0) {
                        $status = 'partial';
                    } else {
                        $status = 'missing';
                    }
                    $owners[] = [
                        'slug'   => $inst->getSlug(),
                        'name'   => $inst->getName(),
                        'id'     => (int) ($s['id'] ?? 0),
                        'status' => $status,
                    ];
                    break;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('TMDb resolve owners sonarr failed', [
                    'instance'  => $inst->getSlug(),
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ]);
            }
        }
        return $owners;
    }

    /**
     * @return list<array{slug: string, name: string, is_default: bool}>
     */
    private function candidatesForType(string $type): array
    {
        $out = [];
        foreach ($this->instances->getEnabled($type) as $inst) {
            $out[] = [
                'slug'       => $inst->getSlug(),
                'name'       => $inst->getName(),
                'is_default' => $inst->isDefault(),
                // Issue #5 — lets the quick-add modal preselect this instance's
                // preferred quality profile instead of the first one returned.
                'defaultQualityProfileId' => $inst->getDefaultQualityProfileId(),
            ];
        }
        return $out;
    }
}
