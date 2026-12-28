<?php

namespace App\Service\Media;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Check the selected client's binding and its companion HTTP proxy's exit. */
class NordWireGuardStatus
{
    public function __construct(
        #[Autowire('%env(default::PRISMARR_NORD_WIREGUARD)%')]
        private readonly ?string $mapping,
    ) {}

    /** Null means this instance hasn't opted in. */
    public function summaryFor(QBittorrentClient $qbt, ?string $interface): ?array
    {
        $instances = json_decode($this->mapping ?? '', true);
        if (!$instances || !is_array($instances)) return null;
        $entry = $instances[$qbt->getBaseUrl()] ?? null;
        if (!is_array($entry)) return null;

        $summary = [
            'organization' => 'NordVPN · WireGuard', 'ok' => false, 'status' => null,
            'public_ip' => null, 'country' => null, 'forwarded_port' => null,
        ];
        $expected = $entry['interface'] ?? null;
        $proxy = $entry['proxy'] ?? null;
        if (!is_string($expected) || trim($expected) === '' || $interface === null) return $summary;
        if ($interface !== $expected) {
            $summary['status'] = 'disconnected';
            return $summary;
        }
        // An empty CURLOPT_PROXY would check Prismarr's own public IP.
        if (!is_string($proxy) || !preg_match('~^http://[a-z0-9._-]+:[0-9]{1,5}$~iD', $proxy)) return $summary;
        $data = $this->probe($proxy);
        if (($data['protected'] ?? null) === false) {
            $summary['status'] = 'disconnected';
        } elseif (($data['protected'] ?? null) === true && filter_var($data['ip'] ?? null, FILTER_VALIDATE_IP)) {
            $summary['ok'] = true;
            $summary['status'] = 'running';
            $summary['public_ip'] = $data['ip'];
            $country = $data['country_code'] ?? null;
            if (is_string($country) && preg_match('/^[A-Z]{2}$/D', $country)) $summary['country'] = $country;
        }
        return $summary;
    }

    protected function probe(string $proxy): ?array
    {
        $ch = curl_init('https://api.nordvpn.com/v1/helpers/ips/insights');
        curl_setopt_array($ch, [
            CURLOPT_PROXY => $proxy,
            CURLOPT_NOPROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_MAXFILESIZE => 16384,
        ]);
        $body = curl_exec($ch);
        if (!is_string($body) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) return null;
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }
}
