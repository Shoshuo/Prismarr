<?php

namespace App\Tests\Controller;

use App\Entity\ServiceInstance;
use App\Service\Cache\StaleWhileRevalidateCache;
use App\Service\Media\BazarrSubtitleIndex;
use App\Service\Media\MediaLibraryCache;
use App\Service\ServiceInstanceProvider;
use App\Tests\AbstractWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The library list of an instance is cached under its
 * slug. Pointing the instance at another server kept the old list for up to
 * ten minutes, and its Delete buttons sent the old ids to the new server,
 * where they belong to other titles.
 */
class InstanceChangeClearsLibraryTest extends AbstractWebTestCase
{
    private function library(): MediaLibraryCache
    {
        return static::getContainer()->get(MediaLibraryCache::class);
    }

    private function swr(): StaleWhileRevalidateCache
    {
        return static::getContainer()->get(StaleWhileRevalidateCache::class);
    }

    private function instances(): ServiceInstanceProvider
    {
        return static::getContainer()->get(ServiceInstanceProvider::class);
    }

    private function seedLibraries(): void
    {
        $this->library()->movies('radarr-1', static fn(): array => [['id' => 42, 'title' => 'Old server']]);
        $this->library()->series('sonarr-1', static fn(): array => [['id' => 7, 'title' => 'Other app']]);
        $this->assertNotNull($this->library()->peekMovies('radarr-1'));
    }

    private function radarr(): ServiceInstance
    {
        $i = $this->instances()->getBySlug('radarr', 'radarr-1');
        $this->assertNotNull($i);

        return $i;
    }

    /** @param array<string, string> $fields */
    private function submitEdit(array $fields): void
    {
        $id   = $this->radarr()->getId();
        $form = $this->client->request('GET', '/admin/settings')
            ->filter('form[action$="/admin/instances/' . $id . '/edit"]')->form();
        foreach ($fields as $name => $value) {
            $form[$name] = $value;
        }
        $this->seedLibraries(); // after the page render, right before the change
        $this->client->submit($form);
        $this->assertResponseRedirects();
    }

    public function testANewUrlDropsTheOldServersLibrary(): void
    {
        $this->submitEdit(['url' => 'http://other-radarr.invalid:7878']);

        $this->assertSame('http://other-radarr.invalid:7878', $this->radarr()->getUrl());
        $this->assertNull($this->library()->peekMovies('radarr-1'));
        $this->assertNotNull($this->library()->peekSeries('sonarr-1'), 'other instances keep their list');
    }

    public function testRenamingAnInstanceKeepsItsLibrary(): void
    {
        $this->submitEdit(['name' => 'Radarr HD']);

        $this->assertNotNull($this->library()->peekMovies('radarr-1'));
    }

    public function testANewSlugDropsTheListOfBothSlugs(): void
    {
        $this->seedLibraries();
        $this->library()->movies('radarr-4k', static fn(): array => [['id' => 1, 'title' => 'Earlier radarr-4k']]);
        $radarr = $this->radarr();

        $this->instances()->update($radarr, $radarr->getName(), $radarr->getUrl(), null, 'radarr-4k');

        $this->assertNull($this->library()->peekMovies('radarr-1'));
        $this->assertNull($this->library()->peekMovies('radarr-4k'));
    }

    public function testDeletingAnInstanceDropsItsLibrary(): void
    {
        $this->seedLibraries();
        $this->instances()->delete($this->radarr());

        $this->assertNull($this->library()->peekMovies('radarr-1'));
    }

    public function testAnImportThatMovesServicesDropsTheirData(): void
    {
        $token = $this->client->request('GET', '/admin/settings')
            ->filter('form[action$="/admin/settings/import"] input[name="_csrf_token"]')->attr('value');
        $this->seedLibraries();
        $this->swr()->getOrCompute(BazarrSubtitleIndex::KEY_MOVIES, 600, 600, static fn(): array => [42 => ['state' => 'missing', 'count' => 1]]);
        $this->assertNotNull($this->swr()->read(BazarrSubtitleIndex::KEY_MOVIES, 600));

        $file = tempnam(sys_get_temp_dir(), 'prismarr-import-');
        file_put_contents($file, json_encode([
            'prismarr_export_version' => 2,
            'settings'  => ['bazarr_url' => 'http://other-bazarr.invalid:6767'],
            'instances' => [['type' => 'radarr', 'slug' => 'radarr-1', 'name' => 'Radarr', 'url' => 'http://other-radarr.invalid:7878', 'enabled' => true, 'position' => 0, 'is_default' => true]],
        ]));
        $this->client->request('POST', '/admin/settings/import', ['_csrf_token' => $token], ['config' => new UploadedFile($file, 'export.json', 'application/json', test: true)]);

        $this->assertResponseRedirects();
        $this->assertSame('http://other-radarr.invalid:7878', $this->radarr()->getUrl());
        $this->assertNull($this->library()->peekMovies('radarr-1'));
        $this->assertNull($this->swr()->read(BazarrSubtitleIndex::KEY_MOVIES, 600), 'badges of the old Bazarr must go too');
    }
}
