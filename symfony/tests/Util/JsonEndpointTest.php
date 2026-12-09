<?php

namespace App\Tests\Util;

use App\Util\JsonEndpoint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class JsonEndpointTest extends TestCase
{
    private function request(?string $controller, string $path = '/page'): Request
    {
        $request = Request::create($path);
        if ($controller !== null) {
            $request->attributes->set('_controller', $controller);
        }
        return $request;
    }

    public function testControllerDeclaringJsonResponseIsJson(): void
    {
        $this->assertTrue(JsonEndpoint::expected($this->request('App\Controller\QBittorrentController::apiPollSummary')));
    }

    public function testControllerRenderingAPageIsNotJson(): void
    {
        $this->assertFalse(JsonEndpoint::expected($this->request('App\Controller\RadarrController::updates')));
    }

    public function testApiPathSegmentIsJsonWhateverTheController(): void
    {
        $this->assertTrue(JsonEndpoint::expected($this->request(null, '/tautulli/api/stats')));
    }

    public function testUnknownControllerFallsBackToPath(): void
    {
        $this->assertFalse(JsonEndpoint::expected($this->request('App\Controller\Nope::missing')));
    }
}
