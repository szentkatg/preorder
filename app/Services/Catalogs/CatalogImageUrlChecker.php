<?php

namespace App\Services\Catalogs;

use Illuminate\Support\Facades\Http;

class CatalogImageUrlChecker
{
    public function check(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return 'Érvénytelen URL';
        }
        $localHost = parse_url(config('app.url'), PHP_URL_HOST);
        if (empty($parts['host']) || strcasecmp($parts['host'], (string) $localHost) === 0) {
            $relative = ltrim(rawurldecode($parts['path'] ?? ''), '/');
            if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0") || str_contains($relative, '\\')) {
                return 'Tiltott helyi útvonal';
            }
            $root = realpath(public_path());
            $path = realpath(public_path($relative));
            // storage symlinks are intentionally limited to the public storage disk.
            $publicStorage = realpath(storage_path('app/public'));
            if (! $path || (! str_starts_with($path, $root.DIRECTORY_SEPARATOR)
                && (! $publicStorage || ! str_starts_with($path, $publicStorage.DIRECTORY_SEPARATOR)))) {
                return 'Hiányzó vagy nem publikus fájl';
            }

            return @getimagesize($path) ? 'Elérhető' : 'Nem olvasható képfájl';
        }
        // No arbitrary outbound URLs: SSRF, redirects, private IPs and DNS rebinding are blocked.
        $host = strtolower($parts['host']);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port'])
            || ! in_array($host, config('catalog-processing.remote_image_hosts'), true)) {
            return 'Külső URL – ellenőrzéshez engedélyezett HTTPS-domain szükséges';
        }
        $addresses = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = array_filter(array_map(fn ($row) => $row['ip'] ?? $row['ipv6'] ?? null, $addresses));
        if (! $ips || collect($ips)->contains(fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            return 'Tiltott vagy nem feloldható IP';
        }
        try {
            $ip = reset($ips);
            $response = Http::connectTimeout(3)->timeout(8)->withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => [$host.':443:'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]],
            ])->head($url);

            return $response->successful() && str_starts_with($response->header('Content-Type'), 'image/')
                ? 'Elérhető' : 'Nem igazolt kép (HTTP '.$response->status().')';
        } catch (\Throwable) {
            return 'Kapcsolódási hiba';
        }
    }
}
