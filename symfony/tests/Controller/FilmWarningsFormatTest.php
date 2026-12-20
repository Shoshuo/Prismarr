<?php

namespace App\Tests\Controller;

use App\Controller\MediaController;
use App\Service\ConfigService;
use App\Service\Media\BazarrSubtitleIndex;
use App\Service\Media\MediaLibraryCache;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\QBittorrentClient;
use App\Service\Media\RadarrClient;
use App\Service\Media\SonarrClient;
use App\Service\ServiceInstanceProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The films page shows Radarr's health warnings twice over: rendered with
 * the page, then refreshed by the async /films/warnings endpoint. Both must
 * go through media.api.warning_format, like the Sonarr twin; the endpoint
 * used to concatenate a hard-coded French "source : message".
 */
#[AllowMockObjectsWithoutExpectations]
class FilmWarningsFormatTest extends TestCase
{
    public function testAsyncHealthWarningsUseTheTranslatedFormat(): void
    {
        $radarr = $this->createMock(RadarrClient::class);
        $radarr->method('getRadarrIndexers')->willReturn([['enableAutomaticSearch' => true]]);
        $radarr->method('getSystemHealth')->willReturn([['source' => 'IndexerStatusCheck', 'message' => 'All indexers are unavailable']]);
        $radarr->method('getQueue')->willReturn([]);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $params = []) => $id . '|' . json_encode($params),
        );

        $controller = new MediaController(
            $radarr,
            $this->createMock(SonarrClient::class),
            $this->createMock(ProwlarrClient::class),
            $this->createMock(QBittorrentClient::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(ConfigService::class),
            $this->createMock(ServiceInstanceProvider::class),
            new NullLogger(),
            $translator,
            $this->createMock(MediaLibraryCache::class),
            $this->createMock(BazarrSubtitleIndex::class),
        );
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $controller->setContainer($container);

        $warnings = json_decode((string) $controller->filmWarnings()->getContent(), true);

        $this->assertSame(
            ['media.api.warning_format|' . json_encode(['source' => 'IndexerStatusCheck', 'message' => 'All indexers are unavailable'])],
            $warnings,
        );
    }
}
