<?php

namespace Tests\Unit;

use App\Services\UrlNormalizer;
use PHPUnit\Framework\TestCase;

class MonitorTargetDeduplicationTest extends TestCase
{
    public function test_url_normalizer_canonicalizes_equivalent_urls(): void
    {
        $a = UrlNormalizer::normalize('https://Example.COM:443/');
        $b = UrlNormalizer::normalize('https://example.com');

        $this->assertSame('https://example.com', $a['normalized_url']);
        $this->assertSame($a['url_hash'], $b['url_hash']);
        $this->assertSame('example.com', $a['host']);
        $this->assertSame('example.com', $a['registrable_domain']);
    }

    public function test_url_normalizer_keeps_scheme_and_subdomain_distinct(): void
    {
        $http = UrlNormalizer::normalize('http://example.com');
        $https = UrlNormalizer::normalize('https://example.com');
        $www = UrlNormalizer::normalize('https://www.example.com');

        $this->assertNotSame($http['url_hash'], $https['url_hash']);
        $this->assertNotSame($https['url_hash'], $www['url_hash']);
        $this->assertSame('example.com', $www['registrable_domain']);
    }

    public function test_url_normalizer_handles_multipart_tlds(): void
    {
        $uk = UrlNormalizer::normalize('https://api.shop.co.uk/health');
        $this->assertSame('shop.co.uk', $uk['registrable_domain']);
        $this->assertSame('https://api.shop.co.uk/health', $uk['normalized_url']);
    }
}
