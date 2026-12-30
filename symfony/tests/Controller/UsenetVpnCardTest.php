<?php

namespace App\Tests\Controller;

use App\Controller\UsenetController;
use App\Entity\Setting;
use App\Service\HealthService;
use App\Service\Media\GluetunClient;
use App\Service\Media\Usenet\SabnzbdClient;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The Gluetun VPN strip on the Usenet (SABnzbd / NZBGet) page: status dot,
 * VPN IP, location, provider, and why the dot is red when Gluetun gives no
 * answer. No port check: Usenet downloads don't need a forwarded port.
 * Shown only with Gluetun configured, and also above the "client
 * unreachable" banner, since a dead VPN is a common reason for that.
 */
#[AllowMockObjectsWithoutExpectations]
class UsenetVpnCardTest extends AbstractWebTestCase
{
    private const SUMMARY = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running',
        'public_ip' => '203.0.113.7', 'country' => 'Netherlands', 'city' => 'Amsterdam',
        'region' => 'North Holland', 'organization' => 'Example <b>VPN</b>', 'timezone' => 'Europe/Amsterdam',
        'forwarded_port' => 51413, 'port_error' => null,
    ];

    private const REFUSED = [
        'ok' => false, 'error' => 'auth', 'http' => 401, 'status' => null, 'public_ip' => null,
        'country' => null, 'city' => null, 'region' => null, 'organization' => null, 'timezone' => null,
        'forwarded_port' => null, 'port_error' => 'auth',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $cache = static::getContainer()->get(CacheInterface::class);
        foreach (['sabnzbd', 'nzbget'] as $kind) {
            $cache->delete(UsenetController::recentHistoryCacheKey($kind));
        }
    }

    /** @param array<string, mixed>|null $summary null = Gluetun not configured */
    private function arrange(?array $summary, bool $sabHealthy = true): void
    {
        $em = $this->em();
        $em->persist(new Setting('sabnzbd_url', 'http://sab.test:8080'));
        $em->persist(new Setting('sabnzbd_api_key', 'k'));
        if ($summary !== null) {
            $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
        }
        $em->flush();

        $sab = $this->createMock(SabnzbdClient::class);
        $sab->method('getHistoryPage')->willReturn(['items' => [], 'total' => 0]);
        static::getContainer()->set(SabnzbdClient::class, $sab);

        $health = $this->createMock(HealthService::class);
        $health->method('isConfigured')->willReturn(true);
        $health->method('diagnose')->willReturn($sabHealthy
            ? ['ok' => true, 'category' => 'ok', 'http' => 200]
            : ['ok' => false, 'category' => 'unreachable', 'http' => null]);
        static::getContainer()->set(HealthService::class, $health);

        $gluetun = $this->createMock(GluetunClient::class);
        if ($summary === null) {
            $gluetun->expects($this->never())->method('getSummary');
        } else {
            $gluetun->method('getSummary')->willReturn($summary);
        }
        static::getContainer()->set(GluetunClient::class, $gluetun);
    }

    private function assertNoLeakedKeys(string $html, string $locale): void
    {
        if (preg_match('/\b(usenet\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        yield 'english' => ['en'];
        yield 'french'  => ['fr'];
    }

    #[DataProvider('locales')]
    public function testStripShowsTheVpn(string $locale): void
    {
        $this->arrange(self::SUMMARY);

        $this->client->request('GET', '/usenet/sabnzbd?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertNoLeakedKeys($html, $locale);
        $this->assertSelectorExists('#usenet-vpn-card');
        $this->assertSelectorExists('#usenet-vpn-dot.connected');
        $this->assertSelectorTextSame('#usenet-vpn-ip', '203.0.113.7');
        $this->assertSelectorTextContains('#usenet-vpn-loc', 'Amsterdam');
        $this->assertNotNull($this->client->getCrawler()->filter('#usenet-vpn-error')->attr('hidden'));
        $this->assertStringNotContainsString('Example <b>VPN</b>', $html, 'provider name is escaped');
        $this->assertStringContainsString('Example &lt;b&gt;VPN&lt;/b&gt;', $html);
    }

    #[DataProvider('locales')]
    public function testRefusedLoginIsSpelledOut(string $locale): void
    {
        $this->arrange(self::REFUSED);

        $this->client->request('GET', '/usenet/sabnzbd?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertNoLeakedKeys($html, $locale);
        $crawler = $this->client->getCrawler();
        $this->assertSelectorExists('#usenet-vpn-dot.disconnected');
        $this->assertNull($crawler->filter('#usenet-vpn-error')->attr('hidden'));
        $this->assertNotNull($crawler->filter('#usenet-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#usenet-vpn-error', $locale === 'fr' ? 'Connexion refusée' : 'Login refused');
        $hint = (string) $crawler->filter('#usenet-vpn-error')->attr('title');
        $this->assertStringContainsString('401', $hint);
        $this->assertStringContainsString('/v1/publicip/ip', $hint);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function notConnected(): iterable
    {
        // Gluetun clears its address when the tunnel goes down, but still answers the IP route with 200.
        yield 'stopped'    => [['status' => 'stopped', 'public_ip' => '', 'country' => null, 'city' => null], 'disconnected', 'stopped', 'VPN not running'];
        yield 'no address' => [['public_ip' => '', 'country' => null, 'city' => null], 'unknown', 'no_ip', 'No public IP yet'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('notConnected')]
    public function testAVpnThatIsNotConnectedIsNeverGreen(array $change, string $dot, string $problem, string $text): void
    {
        $this->arrange($change + self::SUMMARY);
        $this->client->disableReboot(); // keeps the mocks for the second request

        $this->client->request('GET', '/usenet/sabnzbd');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#usenet-vpn-dot.connected');
        $this->assertSelectorExists('#usenet-vpn-dot.' . $dot);
        $this->assertSelectorTextSame('#usenet-vpn-error', $text);
        $this->assertNull($this->client->getCrawler()->filter('#usenet-vpn-error')->attr('hidden'));
        $this->assertNotNull($this->client->getCrawler()->filter('#usenet-vpn-loc')->attr('hidden'));

        $this->client->request('GET', '/usenet/sabnzbd/api/vpn');
        $this->assertSame($problem, json_decode((string) $this->client->getResponse()->getContent(), true)['problem']);
    }

    public function testNoStripWithoutGluetun(): void
    {
        $this->arrange(null);

        $this->client->request('GET', '/usenet/sabnzbd');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#usenet-vpn-card');
    }

    public function testStripStillShowsWhenSabnzbdIsDown(): void
    {
        $this->arrange(self::REFUSED, sabHealthy: false);

        $this->client->request('GET', '/usenet/sabnzbd');
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('data-reason="unreachable"', $html, 'the client banner is still there');
        $this->assertSelectorExists('#usenet-vpn-card');
        $this->assertSelectorTextSame('#usenet-vpn-error', 'Login refused');
    }

    public function testApiVpnAnswersTheSummary(): void
    {
        $this->arrange(self::SUMMARY);

        $this->client->request('GET', '/usenet/sabnzbd/api/vpn');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($data['configured']);
        $this->assertSame('203.0.113.7', $data['public_ip']);
    }

    public function testApiVpnWithoutGluetun(): void
    {
        $this->arrange(null);

        $this->client->request('GET', '/usenet/sabnzbd/api/vpn');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['configured' => false], json_decode((string) $this->client->getResponse()->getContent(), true));
    }
}
