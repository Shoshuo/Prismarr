<?php

namespace App\Tests\Service\Media;

use App\Repository\SettingRepository;
use App\Service\ConfigService;
use App\Service\Media\GluetunClient;
use App\Service\Media\TautulliClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A misconfigured or unreachable Gluetun / Tautulli used to leave nothing at
 * the default log level: Gluetun logged its failed GETs at debug, and
 * TautulliClient::recordError() stored the error for the UI without logging
 * it. Both now log a warning, like the other clients.
 */
class ClientFailureLoggingTest extends TestCase
{
    /** @param array<string, string> $settings */
    private function config(array $settings): ConfigService
    {
        $repo = $this->createStub(SettingRepository::class);
        $repo->method('getAll')->willReturn($settings);

        return new ConfigService($repo);
    }

    public function testAFailedGluetunCallIsLoggedAsAWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('GluetunClient GET failed', $this->callback(static fn (array $ctx) => $ctx['code'] === 401));

        $client = new class ($this->config(['gluetun_url' => 'http://gluetun:8000']), $logger) extends GluetunClient {
            protected function request(string $path): array
            {
                return ['body' => 'Unauthorized', 'code' => 401];
            }
        };

        $this->assertNull($client->getPublicIp());
    }

    public function testAFailedTautulliCallIsLoggedAsAWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())
            ->method('warning')
            ->with('Tautulli request failed', $this->callback(static fn (array $ctx) => $ctx['cmd'] === 'get_activity'));

        // Port 1 on loopback refuses the connection immediately; loopback is
        // allowed by the URL guard (only link-local / metadata is blocked).
        $client = new TautulliClient(
            $this->config(['tautulli_url' => 'http://127.0.0.1:1', 'tautulli_api_key' => 'k']),
            $logger,
            null,
        );

        $client->getActivity();
    }
}
