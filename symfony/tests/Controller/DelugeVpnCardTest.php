<?php

namespace App\Tests\Controller;

use App\Controller\DelugeController;
use App\Service\ConfigService;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use App\Service\Media\TorrentResolverService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Gluetun VPN card on the Deluge page: same data as the qBittorrent card,
 * with Deluge's own listen port for the port-forwarding check. Shown only when
 * Gluetun is configured, so a Deluge-only setup keeps its three-card row.
 */
#[AllowMockObjectsWithoutExpectations]
class DelugeVpnCardTest extends TestCase
{
    private const SUMMARY = [
        'ok'             => true,
        'status'         => 'running',
        'public_ip'      => '203.0.113.7',
        'country'        => 'Netherlands',
        'city'           => 'Amsterdam',
        'region'         => 'North Holland',
        'organization'   => 'Example VPN',
        'timezone'       => 'Europe/Amsterdam',
        'forwarded_port' => 51413,
    ];

    /**
     * @param array<string, mixed>|null $summary null = getSummary() must not be called
     */
    private function controller(?string $gluetunUrl, ?array $summary, ?int $delugePort, bool $portThrows = false): DelugeController
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('get')->willReturnMap([['gluetun_url', $gluetunUrl]]);

        $gluetun = $this->createMock(GluetunClient::class);
        if ($summary === null) {
            $gluetun->expects($this->never())->method('getSummary');
        } else {
            $gluetun->method('getSummary')->willReturn($summary);
        }

        $deluge = $this->createMock(DelugeClient::class);
        if ($portThrows) {
            $deluge->method('getListenPort')->willThrowException(new \RuntimeException('rpc down'));
        } else {
            $deluge->method('getListenPort')->willReturn($delugePort);
        }

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $c = new DelugeController(
            $deluge,
            $this->createMock(TorrentResolverService::class),
            $config,
            new NullLogger(),
            $translator,
            $gluetun,
        );
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $c->setContainer($container);
        return $c;
    }

    /** @return array<string, mixed>|null */
    private function vpnCard(DelugeController $c): ?array
    {
        return (new \ReflectionMethod($c, 'vpnCard'))->invoke($c);
    }

    /** @return array<string, mixed> */
    private function apiVpn(DelugeController $c): array
    {
        $response = $c->apiVpn();
        $this->assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getContent(), true);
    }

    public function testNoCardWhenGluetunIsNotConfigured(): void
    {
        foreach ([null, ''] as $blank) {
            $c = $this->controller($blank, null, 51413);
            $this->assertNull($this->vpnCard($c));
            $this->assertSame(['configured' => false], $this->apiVpn($c));
        }
    }

    public function testPortsInSync(): void
    {
        $card = $this->vpnCard($this->controller('http://gluetun:8000', self::SUMMARY, 51413));

        $this->assertSame('203.0.113.7', $card['public_ip']);
        $this->assertSame('Example VPN', $card['organization']);
        $this->assertSame(51413, $card['forwarded_port']);
        $this->assertSame(51413, $card['deluge_port']);
        $this->assertTrue($card['port_sync']);
        $this->assertTrue($card['configured']);
    }

    public function testPortsOutOfSync(): void
    {
        $data = $this->apiVpn($this->controller('http://gluetun:8000', self::SUMMARY, 6881));

        $this->assertSame(6881, $data['deluge_port']);
        $this->assertFalse($data['port_sync']);
    }

    public function testUnknownSyncWithoutForwardedPort(): void
    {
        $summary = ['forwarded_port' => null] + self::SUMMARY;
        $data = $this->apiVpn($this->controller('http://gluetun:8000', $summary, 6881));

        $this->assertNull($data['port_sync']);
    }

    public function testDelugeFailureLeavesThePortUnknownButKeepsTheVpnData(): void
    {
        $data = $this->apiVpn($this->controller('http://gluetun:8000', self::SUMMARY, null, portThrows: true));

        $this->assertNull($data['deluge_port']);
        $this->assertNull($data['port_sync']);
        $this->assertSame('203.0.113.7', $data['public_ip']);
    }

    public function testGluetunOutageStillRendersTheCard(): void
    {
        // GluetunClient answers ok=false with null fields when unreachable or
        // when the login is refused: the card shows a red dot, not nothing.
        $down = ['ok' => false, 'status' => null, 'public_ip' => null, 'country' => null, 'city' => null,
            'region' => null, 'organization' => null, 'timezone' => null, 'forwarded_port' => null];
        $card = $this->vpnCard($this->controller('http://gluetun:8000', $down, 51413));

        $this->assertNotNull($card);
        $this->assertFalse($card['ok']);
        $this->assertNull($card['port_sync']);
    }
}
