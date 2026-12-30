<?php

namespace App\Tests\Controller;

use App\Controller\SetupController;
use App\Entity\Setting;
use App\Entity\User;
use App\Service\Media\DelugeClient;
use App\Service\Media\GluetunClient;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Renders the Deluge page for real with and without Gluetun configured, so
 * the VPN card's Twig is parsed in CI. Without a seeded deluge_url the route
 * guard 302s before the controller runs. Own setup (like
 * JellyseerrIssuesRenderTest) so both client stubs are in place before the
 * container builds the real ones.
 */
#[AllowMockObjectsWithoutExpectations]
class DelugeVpnRenderTest extends WebTestCase
{
    private KernelBrowser $client;

    private const SUMMARY = [
        'ok' => true, 'status' => 'running', 'public_ip' => '203.0.113.7', 'country' => 'Netherlands',
        'city' => 'Amsterdam', 'region' => 'North Holland', 'organization' => 'Example <b>VPN</b>',
        'timezone' => 'Europe/Amsterdam', 'forwarded_port' => 51413,
    ];

    /** @param array<string, mixed>|null $summary */
    private function boot(bool $withGluetun, ?int $delugePort = 6881, ?array $summary = null): void
    {
        $this->client = static::createClient();
        static::getContainer()->get('cache.app')->clear();

        $em = static::getContainer()->get('doctrine')->getManager();
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $deluge = $this->createMock(DelugeClient::class);
        $deluge->method('ping')->willReturn(true);
        $deluge->method('getVersion')->willReturn('2.1.1');
        $deluge->method('getTorrents')->willReturn([]);
        $deluge->method('getStats')->willReturn([]);
        $deluge->method('getLabels')->willReturn([]);
        $deluge->method('getListenPort')->willReturn($delugePort);
        static::getContainer()->set(DelugeClient::class, $deluge);

        $gluetun = $this->createMock(GluetunClient::class);
        if ($withGluetun) {
            $gluetun->method('getSummary')->willReturn($summary ?? self::SUMMARY);
        } else {
            $gluetun->expects($this->never())->method('getSummary');
        }
        static::getContainer()->set(GluetunClient::class, $gluetun);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User();
        $admin->setEmail('admin@test.local');
        $admin->setDisplayName('Admin Test');
        $admin->setRoles(['ROLE_ADMIN']);
        $admin->setPassword($hasher->hashPassword($admin, 'admin-password'));
        $em->persist($admin);
        $em->persist(new Setting(SetupController::SETUP_DONE_KEY, '1'));
        $em->persist(new Setting('deluge_url', 'http://deluge.test:8112'));
        $em->persist(new Setting('deluge_password', 'pw'));
        if ($withGluetun) {
            $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
        }
        $em->flush();

        $this->client->loginUser($admin);
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            static::getContainer()->get('cache.app')->clear();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        yield 'english' => ['en'];
        yield 'french'  => ['fr'];
    }

    #[DataProvider('locales')]
    public function testCardRendersWithGluetunConfigured(string $locale): void
    {
        $this->boot(true);

        $this->client->request('GET', '/deluge?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(deluge\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $this->assertSelectorExists('#deluge-vpn-card');
        $this->assertSelectorTextSame('#deluge-vpn-ip', '203.0.113.7');
        $this->assertSelectorTextSame('#deluge-vpn-port', '51413');
        $this->assertSelectorTextSame('#deluge-listen-port', '6881');
        $this->assertSelectorExists('#deluge-vpn-dot.connected');
        $this->assertSelectorExists('#deluge-port-sync.desync');
        $title = (string) $this->client->getCrawler()->filter('#deluge-port-sync')->attr('title');
        $this->assertStringContainsString('51413', $title);
        $this->assertStringContainsString('6881', $title);
        $this->assertSame(4, $this->client->getCrawler()->filter('.qbt-stat-card.qbt-total-card, .qbt-vpn-card, .qbt-session-card')->count());
        $this->assertStringNotContainsString('Example <b>VPN</b>', $html, 'provider name is escaped');
    }

    /**
     * A red dot alone could not tell "VPN down" from "Gluetun refused the
     * login". The card now says which, with what to check in the tooltip.
     */
    #[DataProvider('locales')]
    public function testRefusedLoginIsSpelledOut(string $locale): void
    {
        $this->boot(true, 6881, [
            'ok' => false, 'error' => 'auth', 'http' => 401, 'status' => null, 'public_ip' => null,
            'country' => null, 'city' => null, 'region' => null, 'organization' => null, 'timezone' => null,
            'forwarded_port' => null, 'port_error' => 'auth',
        ]);

        $this->client->request('GET', '/deluge?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(deluge\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $crawler = $this->client->getCrawler();
        $this->assertSelectorExists('#deluge-vpn-dot.disconnected');
        $this->assertNull($crawler->filter('#deluge-vpn-error')->attr('hidden'));
        $this->assertNotNull($crawler->filter('#deluge-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#deluge-vpn-error', $locale === 'fr' ? 'Connexion refusée' : 'Login refused');
        $hint = (string) $crawler->filter('#deluge-vpn-error')->attr('title');
        $this->assertStringContainsString('401', $hint);
        $this->assertStringContainsString('/v1/publicip/ip', $hint);
        $this->assertSame($hint, $crawler->filter('#deluge-vpn-dot')->attr('title'));
        $this->assertStringContainsString('/v1/portforward', (string) $crawler->filter('#deluge-port-sync')->attr('title'));
    }

    public function testUnreachableGluetunIsSpelledOut(): void
    {
        $this->boot(true, 6881, [
            'ok' => false, 'error' => 'unreachable', 'http' => null, 'status' => null, 'public_ip' => null,
            'country' => null, 'city' => null, 'region' => null, 'organization' => null, 'timezone' => null,
            'forwarded_port' => null, 'port_error' => 'unreachable',
        ]);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#deluge-vpn-error', 'Gluetun unreachable');
        $this->assertStringContainsString('URL', (string) $this->client->getCrawler()->filter('#deluge-vpn-error')->attr('title'));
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
        $this->boot(true, summary: $change + self::SUMMARY);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#deluge-vpn-dot.connected');
        $this->assertSelectorExists('#deluge-vpn-dot.' . $dot);
        $this->assertSelectorTextSame('#deluge-vpn-error', $text);
        $this->assertNull($this->client->getCrawler()->filter('#deluge-vpn-error')->attr('hidden'));
        $this->assertNotNull($this->client->getCrawler()->filter('#deluge-vpn-loc')->attr('hidden'));
    }

    public function testHealthyCardHidesTheReason(): void
    {
        $this->boot(true);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->client->getCrawler()->filter('#deluge-vpn-error')->attr('hidden'));
        $this->assertNull($this->client->getCrawler()->filter('#deluge-vpn-loc')->attr('hidden'));
    }

    public function testMatchingPortsShowTheSyncBadge(): void
    {
        $this->boot(true, 51413);

        $this->client->request('GET', '/deluge');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#deluge-port-sync.match');
    }

    public function testNoCardWithoutGluetun(): void
    {
        $this->boot(false);

        $this->client->request('GET', '/deluge');
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#deluge-vpn-card');
        $this->assertStringNotContainsString('col-lg-3', $html, 'the three remaining cards keep their thirds');
    }

    public function testTurboCleanupClearsTheVpnPoller(): void
    {
        $base = (string) file_get_contents(__DIR__ . '/../../templates/base.html.twig');
        $page = (string) file_get_contents(__DIR__ . '/../../templates/deluge/index.html.twig');

        $this->assertStringContainsString("'_prismarrDelugeVpnTimer'", $base, 'turbo:before-render must clear the Deluge VPN poller');
        $this->assertStringContainsString('window._prismarrDelugeVpnTimer = setInterval(refreshVpn', $page);
    }
}
