<?php

namespace App\Services;

class UrlNormalizer
{
    /**
     * Common multi-part public suffixes for registrable domain extraction.
     */
    private const MULTI_PART_TLDS = [
        'co.uk', 'org.uk', 'ac.uk', 'gov.uk',
        'com.au', 'net.au', 'org.au',
        'co.in', 'net.in', 'org.in', 'firm.in', 'gen.in', 'ind.in',
        'co.jp', 'ne.jp', 'or.jp',
        'com.br', 'net.br', 'org.br',
        'co.za', 'org.za',
        'co.nz', 'org.nz',
        'com.sg', 'com.my', 'com.ph', 'com.hk', 'com.tw',
    ];

    /**
     * Normalize a URL into a canonical form for deduplicating monitor targets.
     *
     * @return array{normalized_url: string, url_hash: string, host: string, registrable_domain: ?string}
     */
    public static function normalize(string $url): array
    {
        $trimmed = trim($url);
        if (!preg_match('#^https?://#i', $trimmed)) {
            $trimmed = 'https://' . ltrim($trimmed, '/');
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host'] ?? '');

        if ($host !== '' && function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                $host = strtolower($ascii);
            }
        }

        $port = $parts['port'] ?? null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $path = $parts['path'] ?? '';
        if ($path === '' || $path === '/') {
            $path = '';
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $portSuffix = $port !== null ? ':' . $port : '';

        $normalizedUrl = "{$scheme}://{$host}{$portSuffix}{$path}{$query}";

        return [
            'normalized_url' => $normalizedUrl,
            'url_hash' => hash('sha256', $normalizedUrl),
            'host' => $host,
            'registrable_domain' => self::extractRegistrableDomain($host),
        ];
    }

    /**
     * Extract the registrable root domain (e.g. api.example.com -> example.com) for WHOIS deduplication.
     */
    public static function extractRegistrableDomain(string $host): ?string
    {
        $host = strtolower(trim($host, '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        $labels = explode('.', $host);
        $count = count($labels);
        if ($count <= 2) {
            return $host;
        }

        $lastTwo = $labels[$count - 2] . '.' . $labels[$count - 1];
        if (in_array($lastTwo, self::MULTI_PART_TLDS, true) && $count >= 3) {
            return $labels[$count - 3] . '.' . $lastTwo;
        }

        return $lastTwo;
    }
}
