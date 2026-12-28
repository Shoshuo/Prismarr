<?php

namespace App\Tests\Service\Media;

use App\Service\Media\NordWireGuardStatus;
use App\Service\Media\QBittorrentClient;
use PHPUnit\Framework\TestCase;

class NordWireGuardStatusTest extends TestCase
{
    public function testOnlyTheMappedInstanceAndInterfaceCanProbe(): void
    {
        $client = $this->createStub(QBittorrentClient::class);
        $client->method('getBaseUrl')->willReturn('http://other', 'http://qbt', 'http://qbt', 'http://invalid');
        $status = $this->getMockBuilder(NordWireGuardStatus::class)
            ->setConstructorArgs(['{"http://qbt":{"interface":"wg0","proxy":"http://qbt:8118"},"http://invalid":{"interface":"wg0","proxy":""}}'])
            ->onlyMethods(['probe'])->getMock();
        $status->expects($this->never())->method('probe');
        self::assertNull((new NordWireGuardStatus(null))->summaryFor($client, 'wg0'));
        self::assertNull($status->summaryFor($client, 'wg0'));
        self::assertSame('disconnected', $status->summaryFor($client, 'eth0')['status']);
        self::assertNull($status->summaryFor($client, null)['status']);
        self::assertNull($status->summaryFor($client, 'wg0')['status']);
    }

    public function testUnprotectedOrInconclusiveResponsesNeverExposeTheExitIp(): void
    {
        $client = $this->createStub(QBittorrentClient::class);
        $client->method('getBaseUrl')->willReturn('http://qbt');
        $status = $this->getMockBuilder(NordWireGuardStatus::class)
            ->setConstructorArgs(['{"http://qbt":{"interface":"wg0","proxy":"http://qbt:8118"}}'])
            ->onlyMethods(['probe'])->getMock();
        $status->expects($this->exactly(4))->method('probe')->willReturn(
            ['protected' => false, 'ip' => '203.0.113.1'], null,
            ['protected' => 'true', 'ip' => '203.0.113.1'], ['protected' => true, 'ip' => 'invalid']
        );
        foreach (['disconnected', null, null, null] as $expected) {
            $summary = $status->summaryFor($client, 'wg0');
            self::assertSame($expected, $summary['status']);
            self::assertNull($summary['public_ip']);
            self::assertFalse($summary['ok']);
        }
    }
}
