<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\Instagram\InstagramFetcher;
use App\Services\Instagram\InstagramParser;
use Illuminate\Support\Facades\Log;

class InstagramScraperService
{
    private InstagramParser $parser;

    private InstagramFetcher $fetcher;

    public function __construct(
        ?InstagramParser $parser = null,
        ?InstagramFetcher $fetcher = null
    ) {
        $this->parser = $parser ?? app(InstagramParser::class);
        $this->fetcher = $fetcher ?? app(InstagramFetcher::class, ['parser' => $this->parser]);
    }

    /**
     * Ekstrak shortcode dari link postingan / reel / tv Instagram.
     */
    public static function extractShortcode(string $url): ?string
    {
        return InstagramParser::extractShortcode($url);
    }

    /**
     * Ambil detail postingan dari Instagram dengan pipeline 5-tier & diagnostik.
     *
     * Prioritas Eksekusi:
     * 1. Native Direct Scraper (SSR JSON + OpenGraph, zero API key).
     * 2. Public Embed Captioned Scraper (/p/{shortcode}/embed/captioned/).
     * 3. Native Web API & GraphQL (dengan opsional Session Cookie & Proxy).
     * 4. RapidAPI Scraper (opsional fallback jika dikonfigurasi).
     * 5. Meta oEmbed API (publik fallback).
     *
     * @return array<string, mixed>
     */
    public function fetchPost(string $url): array
    {
        if (! InstagramParser::isSupportedUrl($url)) {
            throw new \InvalidArgumentException('URL Instagram tidak valid. Pastikan format tautan berupa postingan, reels, atau tautan share Instagram (contoh: https://www.instagram.com/p/...).');
        }

        $proxyUrl = $this->resolveConfiguredProxy();
        $targetUrl = $url;

        if (InstagramParser::isShareOrShortUrl($url)) {
            $targetUrl = $this->fetcher->resolveShareUrl($url, $proxyUrl);
        }

        $shortcode = self::extractShortcode($targetUrl);
        if (! $shortcode) {
            throw new \InvalidArgumentException('Shortcode postingan Instagram tidak dapat diekstrak dari tautan tersebut.');
        }

        $diagnostics = [];
        $sessionCookie = $this->readSecretSetting('instagram_session_cookie');
        $apiKey = $this->readSecretSetting('instagram_scraper_api_key') ?: trim((string) env('RAPIDAPI_KEY', ''));
        $host = trim((string) Setting::getValue('instagram_scraper_api_host', 'instagram-scraper-stable-api.p.rapidapi.com'));

        $tiers = [
            'native_direct' => fn (): array => $this->fetcher->fetchNativePost($targetUrl, $shortcode, $proxyUrl),
            'embed_captioned' => fn (): array => $this->fetcher->fetchFromEmbed($shortcode, $proxyUrl),
            'native_web_api' => fn (): array => $this->fetcher->fetchNativeWebApi($targetUrl, $shortcode, $sessionCookie ?: null, $proxyUrl),
        ];

        if ($apiKey !== '') {
            $tiers['rapidapi'] = fn (): array => $this->fetcher->fetchFromRapidApi($host, $apiKey, $shortcode, $targetUrl, $proxyUrl);
        }

        $tiers['oembed'] = fn (): array => $this->fetcher->fetchFromOembed($targetUrl, $shortcode, $proxyUrl);

        foreach ($tiers as $tierName => $runner) {
            try {
                $data = $runner();
                $hasContent = ! empty($data['images']) || ! empty($data['caption']);
                if ($hasContent) {
                    $diagnostics[] = ['tier' => $tierName, 'status' => 'hit'];
                    $data['scraper_tier'] = $tierName;
                    $data['tier_diagnostics'] = $diagnostics;
                    $data['resolved_url'] = $targetUrl;

                    return $data;
                }
                $diagnostics[] = ['tier' => $tierName, 'status' => 'empty'];
            } catch (\Throwable $e) {
                $safeMessage = $this->redactSecrets($e->getMessage(), $sessionCookie, $apiKey, $proxyUrl);
                $diagnostics[] = ['tier' => $tierName, 'status' => 'error'];
                Log::info("Instagram {$tierName} scraper failed for {$shortcode}: {$safeMessage}");
            }
        }

        throw new \RuntimeException('Gagal mengambil data dari tautan Instagram ini secara otomatis. Akun mungkin diproteksi (private) atau dibatasi oleh Instagram. Anda dapat memasukkan teks caption secara manual di form atau mengisi Cookie Instagram / Proxy di Pengaturan.');
    }

    private function resolveConfiguredProxy(): ?string
    {
        $rawProxy = $this->readSecretSetting('instagram_proxy_url');
        if ($rawProxy === '') {
            return null;
        }

        return InstagramFetcher::validateProxyUrl($rawProxy);
    }

    private function readSecretSetting(string $key): string
    {
        $raw = trim((string) Setting::getValue($key, ''));
        if ($raw === '') {
            return '';
        }

        try {
            return trim(\Illuminate\Support\Facades\Crypt::decryptString($raw));
        } catch (\Throwable) {
            return $raw;
        }
    }

    private function redactSecrets(string $message, string $sessionCookie, string $apiKey, ?string $proxyUrl): string
    {
        $redacted = $message;
        foreach ([$sessionCookie, $apiKey, (string) $proxyUrl] as $secret) {
            if ($secret !== '') {
                $redacted = str_replace($secret, '[REDACTED]', $redacted);
            }
        }

        return $redacted;
    }

    public function fetchNativePost(string $url, string $shortcode): array
    {
        return $this->fetcher->fetchNativePost($url, $shortcode);
    }

    public function fetchNativeWebApi(string $url, string $shortcode, ?string $sessionCookie = null): array
    {
        return $this->fetcher->fetchNativeWebApi($url, $shortcode, $sessionCookie);
    }

    public function parseInstagramResponse(array $data, string $shortcode): array
    {
        return $this->parser->parseInstagramResponse($data, $shortcode);
    }

    public function cleanCaptionFromOgTitle(string $rawTitle): string
    {
        return $this->parser->cleanCaptionFromOgTitle($rawTitle);
    }

    public function cleanCaptionFromOgDesc(string $rawDesc): string
    {
        return $this->parser->cleanCaptionFromOgDesc($rawDesc);
    }

    public function extractImagesFromHtml(string $html): array
    {
        return $this->parser->extractImagesFromHtml($html);
    }

    public function filterPostImages(array $images): array
    {
        return $this->parser->filterPostImages($images);
    }
}
