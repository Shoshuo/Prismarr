<?php

namespace App\Tests\Controller;

use App\Controller\SetupController;
use App\Entity\Setting;
use App\Entity\User;
use App\Service\Media\GluetunClient;
use App\Service\Media\NordWireGuardStatus;
use App\Service\Media\QBittorrentClient;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Renders the qBittorrent page for real so the VPN card's Twig is parsed:
 * a red dot now says why Gluetun gave no IP (login refused / unreachable /
 * HTTP error), with what to check in the tooltip. Without a seeded
 * qbittorrent_url the route guard 302s before the controller runs.
 */
#[AllowMockObjectsWithoutExpectations]
class QBittorrentVpnRenderTest extends WebTestCase
{
    private KernelBrowser $client;

    private const UP = [
        'ok' => true, 'error' => null, 'http' => null, 'status' => 'running', 'public_ip' => '203.0.113.7',
        'country' => 'Netherlands', 'city' => 'Amsterdam', 'region' => 'North Holland', 'organization' => 'Example VPN',
        'timezone' => 'Europe/Amsterdam', 'forwarded_port' => 51413, 'port_error' => null,
    ];

    private const NO_IP = [
        'status' => null, 'public_ip' => null, 'country' => null, 'city' => null, 'region' => null,
        'organization' => null, 'timezone' => null, 'forwarded_port' => null,
    ];

    /** @param array<string, mixed> $summary */
    private function boot(array $summary): void
    {
        $this->client = static::createClient();
        static::getContainer()->get('cache.app')->clear();

        $em = static::getContainer()->get('doctrine')->getManager();
        $tool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $qbt = $this->createMock(QBittorrentClient::class);
        $qbt->method('ping')->willReturn(true);
        $qbt->method('getVersion')->willReturn('v5.0.0');
        $qbt->method('getTorrents')->willReturn([]);
        $qbt->method('getStats')->willReturn([]);
        $qbt->method('getCategories')->willReturn([]);
        $qbt->method('getTags')->willReturn([]);
        $qbt->method('getPreferences')->willReturn(['listen_port' => 6881, 'current_network_interface' => 'wg0']);
        $qbt->method('getBaseUrl')->willReturn('http://qbt.test:8080');
        static::getContainer()->set(QBittorrentClient::class, $qbt);

        $gluetun = $this->createMock(GluetunClient::class);
        $gluetun->method('getSummary')->willReturn($summary);
        static::getContainer()->set(GluetunClient::class, $gluetun);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User();
        $admin->setEmail('admin@test.local');
        $admin->setDisplayName('Admin Test');
        $admin->setRoles(['ROLE_ADMIN']);
        $admin->setPassword($hasher->hashPassword($admin, 'admin-password'));
        $em->persist($admin);
        $em->persist(new Setting(SetupController::SETUP_DONE_KEY, '1'));
        $em->persist(new Setting('qbittorrent_url', 'http://qbt.test:8080'));
        $em->persist(new Setting('qbittorrent_user', 'admin'));
        $em->persist(new Setting('gluetun_url', 'http://gluetun.test:8000'));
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
    public function testRefusedLoginIsSpelledOut(string $locale): void
    {
        $this->boot(['ok' => false, 'error' => 'auth', 'http' => 401, 'port_error' => 'auth'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent?_locale=' . $locale);
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        if (preg_match('/\b(qbittorrent\.vpn|vpn_card)\.[a-z_]+/', $html, $m)) {
            $this->fail(sprintf('Locale "%s": unresolved translation key "%s".', $locale, $m[0]));
        }
        $crawler = $this->client->getCrawler();
        $this->assertNull($crawler->filter('#qbt-vpn-error')->attr('hidden'));
        $this->assertNotNull($crawler->filter('#qbt-vpn-loc')->attr('hidden'));
        $this->assertSelectorTextSame('#qbt-vpn-error', $locale === 'fr' ? 'Connexion refusée' : 'Login refused');
        $hint = (string) $crawler->filter('#qbt-vpn-error')->attr('title');
        $this->assertStringContainsString('401', $hint);
        $this->assertStringContainsString('/v1/publicip/ip', $hint);
        $this->assertSame($hint, $crawler->filter('#qbt-vpn-dot')->attr('title'));
    }

    public function testUnreachableGluetunIsSpelledOut(): void
    {
        $this->boot(['ok' => false, 'error' => 'unreachable', 'http' => null, 'port_error' => 'unreachable'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#qbt-vpn-error', 'Gluetun unreachable');
        $this->assertStringContainsString('URL', (string) $this->client->getCrawler()->filter('#qbt-vpn-error')->attr('title'));
    }

    public function testOtherHttpErrorShowsTheCode(): void
    {
        $this->boot(['ok' => false, 'error' => 'http', 'http' => 502, 'port_error' => 'http'] + self::NO_IP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('#qbt-vpn-error', 'Gluetun error (HTTP 502)');
    }

    public function testWireGuardCardAndPoll(): void
    {
        $this->boot(['configured' => false] + self::NO_IP);
        $nord = $this->getMockBuilder(NordWireGuardStatus::class)
            ->setConstructorArgs(['{"http://qbt.test:8080":{"interface":"wg0","proxy":"http://qbt.test:8118"}}'])
            ->onlyMethods(['probe'])->getMock();
        $nord->expects($this->exactly(2))->method('probe')->with('http://qbt.test:8118')
            ->willReturn(['protected' => true, 'ip' => '203.0.113.7', 'country_code' => 'US']);
        static::getContainer()->set(NordWireGuardStatus::class, $nord);

        $this->client->request('GET', '/qbittorrent');
        $this->assertSelectorTextSame('#qbt-vpn-provider', 'NordVPN · WireGuard');
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Connected');
        $this->assertSelectorExists('#qbt-vpn-address:not([open])');
        $this->assertSelectorExists('#qbt-vpn-ports[hidden]');
        $this->client->request('GET', '/qbittorrent/api/vpn');
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('connected', $data['state']);
        $this->assertSame('US', $data['country']);
        $this->assertSame(6881, $data['qbt_port']);
    }

    public function testGluetunFailureDoesNotFallBackToNord(): void
    {
        $this->boot(['configured' => true, 'error' => 'auth', 'http' => 401] + self::NO_IP);
        $nord = $this->createMock(NordWireGuardStatus::class);
        $nord->expects($this->never())->method('summaryFor');
        static::getContainer()->set(NordWireGuardStatus::class, $nord);
        $this->client->request('GET', '/qbittorrent');
        $this->assertSelectorTextSame('#qbt-vpn-error', 'Login refused');
    }

    public function testHealthyCardHidesTheReason(): void
    {
        $this->boot(self::UP);

        $this->client->request('GET', '/qbittorrent');

        $this->assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        $this->assertNotNull($crawler->filter('#qbt-vpn-error')->attr('hidden'));
        $this->assertNull($crawler->filter('#qbt-vpn-loc')->attr('hidden'));
        $this->assertNull($crawler->filter('#qbt-vpn-dot')->attr('title'));
        $this->assertSelectorTextSame('#qbt-vpn-state', 'Connected');
        $this->assertSelectorExists('#qbt-vpn-address:not([open]):not([hidden])');
        $this->assertSelectorTextSame('#qbt-vpn-address summary .ip-mask[aria-hidden="true"]', '000.000.00.000');
        $this->assertSelectorExists('#qbt-vpn-ports:not([hidden])');
        $this->assertSelectorTextSame('#qbt-vpn-ip', '203.0.113.7');
    }

    public function testStoppedTunnelWithAnIpAndNoForwarding(): void
    {
        $this->boot(['status' => 'stopped', 'forwarded_port' => null] + self::UP);
        $this->client->request('GET', '/qbittorrent');

        $this->assertSelectorTextSame('#qbt-vpn-state', 'Disconnected');
        $this->assertSelectorExists('#qbt-vpn-ports[hidden]');
    }

    public function testPollWithOnlyAnIpKeepsPortDiagnostics(): void
    {
        $this->boot(['status' => null, 'forwarded_port' => null, 'port_error' => 'auth'] + self::UP);
        $this->client->request('GET', '/qbittorrent/api/vpn');

        $this->assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('unknown', $data['state']);
        $this->assertTrue($data['show_ports']);
        $this->assertSame('auth', $data['port_error']);
    }
}
