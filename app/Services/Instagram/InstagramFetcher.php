<?php

namespace App\Services\Instagram;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class InstagramFetcher
{
    public function __construct(
        private InstagramParser $parser
    ) {}

    /**
     * Validasi URL proxy opsional untuk mencegah SSRF ke jaringan internal/loopback.
     */
    public static function validateProxyUrl(?string $proxyUrl): ?string
    {
        $trimmed = trim((string) $proxyUrl);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw new \InvalidArgumentException('Format URL proxy Instagram tidak valid.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https', 'socks5'], true)) {
            throw new \InvalidArgumentException('Skema proxy Instagram harus http, https, atau socks5.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new \InvalidArgumentException('Host proxy Instagram tidak boleh mengarah ke jaringan lokal atau internal.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            if (! $isPublic) {
                throw new \InvalidArgumentException('IP proxy Instagram harus berupa alamat publik.');
            }
        } else {
            // Cek hasil resolusi DNS untuk mencegah DNS rebinding ke IP privat/reserved
            $ips = @gethostbynamel($host);
            if (is_array($ips)) {
                foreach ($ips as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                        throw new \InvalidArgumentException('Hostname proxy Instagram mengarah ke IP lokal atau internal.');
                    }
                }
            }
        }

        return $trimmed;
    }

    /**
     * Buat HTTP client standar dengan timeout, anti-redirect otomatis, dan proxy tervalidasi.
     *
     * @param  array<string, string>  $headers
     */
    private function buildHttpClient(array $headers = [], int $timeout = 15, ?string $proxyUrl = null): PendingRequest
    {
        $options = ['allow_redirects' => false];
        $validatedProxy = self::validateProxyUrl($proxyUrl);
        if ($validatedProxy !== null) {
            $options['proxy'] = $validatedProxy;
        }

        return Http::connectTimeout(5)
            ->timeout($timeout)
            ->withOptions($options)
            ->withHeaders($headers);
    }

    /**
     * Resolusi URL pendek/share Instagram (instagr.am atau /share/...) secara aman terhadap SSRF.
     */
    public function resolveShareUrl(string $url, ?string $proxyUrl = null): string
    {
        $current = trim($url);

        for ($hop = 0; $hop < 3; $hop++) {
            $parts = parse_url($current);
            if (! is_array($parts) || ! InstagramParser::isInstagramHost((string) ($parts['host'] ?? ''))) {
                break;
            }

            $res = $this->buildHttpClient([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ], 10, $proxyUrl)->get($current);

            if (! in_array($res->status(), [301, 302, 303, 307, 308], true)) {
                break;
            }

            $location = trim((string) $res->header('Location'));
            if ($location === '') {
                break;
            }

            if (str_starts_with($location, '/')) {
                $location = 'https://www.instagram.com'.$location;
            }

            $nextParts = parse_url($location);
            if (! is_array($nextParts)
                || strtolower((string) ($nextParts['scheme'] ?? '')) !== 'https'
                || ! InstagramParser::isInstagramHost((string) ($nextParts['host'] ?? ''))
                || isset($nextParts['user'])
                || isset($nextParts['pass'])) {
                throw new \InvalidArgumentException('Redirect tautan Instagram mengarah ke domain yang tidak diizinkan.');
            }

            $current = $location;
            if (InstagramParser::extractShortcode($current) !== null) {
                return $current;
            }
        }

        return $current;
    }

    /**
     * Scraper internal mandiri berbasis emulasi bot OpenGraph & SSR payload.
     *
     * @return array<string, mixed>
     */
    public function fetchNativePost(string $url, string $shortcode, ?string $proxyUrl = null): array
    {
        $type = InstagramParser::extractCanonicalType($url);
        $cleanUrl = "https://www.instagram.com/{$type}/{$shortcode}/";

        $userAgents = [
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'Twitterbot/1.0',
            'TelegramBot (like TwitterBot)',
            'WhatsApp/2.24.12.78 A',
        ];

        $html = '';
        foreach ($userAgents as $ua) {
            try {
                $response = $this->buildHttpClient([
                    'User-Agent' => $ua,
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
                    'Cache-Control' => 'no-cache',
                ], 15, $proxyUrl)->get($cleanUrl);

                if ($response->successful() && strlen($response->body()) > 200 && strlen($response->body()) <= 8 * 1024 * 1024) {
                    $html = $response->body();
                    break;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        if ($html === '') {
            return $this->emptyResult($shortcode);
        }

        $targetMedia = $this->parser->findTargetMediaInJson($html, $shortcode);
        if ($targetMedia) {
            $parsed = $this->parser->parseInstagramResponse($targetMedia, $shortcode);
            $filteredImages = $this->parser->filterPostImages($parsed['images']);

            if (! empty($parsed['caption']) || ! empty($filteredImages)) {
                $parsed['images'] = $filteredImages;

                return $parsed;
            }
        }

        $caption = '';
        $ogTitle = $this->parser->metaContent($html, 'og:title');
        if ($ogTitle !== null) {
            $caption = $this->parser->cleanCaptionFromOgTitle($ogTitle);
        }
        $ogDescription = $this->parser->metaContent($html, 'og:description');
        if ($caption === '' && $ogDescription !== null) {
            $caption = $this->parser->cleanCaptionFromOgDesc($ogDescription);
        }
        $description = $this->parser->metaContent($html, 'description');
        if ($caption === '' && $description !== null) {
            $caption = $this->parser->cleanCaptionFromOgDesc($description);
        }

        $author = null;
        $twitterTitle = $this->parser->metaContent($html, 'twitter:title');
        if ($twitterTitle !== null && preg_match('/\(@([A-Za-z0-9._]+)\)/', $twitterTitle, $mUser)) {
            $author = $mUser[1];
        }

        $openGraphUrl = $this->parser->metaContent($html, 'og:url');
        if (! $author && $openGraphUrl !== null) {
            $parts = parse_url($openGraphUrl);
            $segments = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
            if (InstagramParser::isInstagramHost((string) ($parts['host'] ?? ''))
                && isset($segments[0])
                && ! in_array(strtolower($segments[0]), ['p', 'reel', 'reels', 'tv', 'explore', 'share'], true)) {
                $author = $segments[0];
            }
        }

        $images = $this->parser->extractImagesFromHtml($html);
        $entities = $this->parser->extractCaptionEntities($caption);
        $mediaType = count($images) > 1 ? 'carousel' : ($type === 'reel' ? 'video' : 'image');

        return [
            'shortcode' => $shortcode,
            'media_type' => $mediaType,
            'caption' => trim($caption),
            'author' => $author,
            'author_full_name' => null,
            'taken_at' => null,
            'location' => null,
            'hashtags' => $entities['hashtags'],
            'mentions' => $entities['mentions'],
            'likes_count' => null,
            'comments_count' => null,
            'video_poster_url' => $type === 'reel' ? ($images[0] ?? null) : null,
            'images' => $images,
        ];
    }

    /**
     * Tier Embed Captioned publik (/p/{shortcode}/embed/captioned/) yang tangguh untuk postingan publik.
     *
     * @return array<string, mixed>
     */
    public function fetchFromEmbed(string $shortcode, ?string $proxyUrl = null): array
    {
        $embedUrl = "https://www.instagram.com/p/{$shortcode}/embed/captioned/";
        $res = $this->buildHttpClient([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
        ], 15, $proxyUrl)->get($embedUrl);

        if ($res->successful() && strlen($res->body()) > 200 && strlen($res->body()) <= 8 * 1024 * 1024) {
            return $this->parser->parseEmbedHtml($res->body(), $shortcode);
        }

        return $this->emptyResult($shortcode);
    }

    /**
     * Native Web API & GraphQL Instagram menggunakan App ID dan opsional session cookie.
     *
     * @return array<string, mixed>
     */
    public function fetchNativeWebApi(string $url, string $shortcode, ?string $sessionCookie = null, ?string $proxyUrl = null): array
    {
        $type = InstagramParser::extractCanonicalType($url);
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'X-IG-App-ID' => '936619743392459',
            'Accept' => '*/*',
            'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8',
            'Sec-Fetch-Mode' => 'cors',
            'Referer' => "https://www.instagram.com/{$type}/{$shortcode}/",
        ];

        if ($sessionCookie) {
            if (! str_contains($sessionCookie, '=')) {
                $sessionCookie = "sessionid={$sessionCookie}";
            }
            $headers['Cookie'] = $sessionCookie;
        }

        $res = $this->buildHttpClient($headers, 15, $proxyUrl)
            ->get("https://www.instagram.com/{$type}/{$shortcode}/?__a=1&__d=dis");

        if ($res->successful()) {
            $json = $res->json();
            if (is_array($json) && ! empty($json)) {
                return $this->parser->parseInstagramResponse($json, $shortcode);
            }
        }

        // GraphQL fallback untuk postingan publik
        $gqlRes = $this->buildHttpClient(array_merge($headers, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-FB-Friendly-Name' => 'PolarisPostActionLoadPostQueryQuery',
        ]), 15, $proxyUrl)->asForm()->post('https://www.instagram.com/graphql/query', [
            'variables' => json_encode(['shortcode' => $shortcode]),
            'doc_id' => '8845758582119845',
        ]);

        if ($gqlRes->successful()) {
            $gqlJson = $gqlRes->json();
            if (is_array($gqlJson) && ! empty($gqlJson)) {
                return $this->parser->parseInstagramResponse($gqlJson, $shortcode);
            }
        }

        return $this->emptyResult($shortcode);
    }

    /**
     * Ambil data postingan menggunakan RapidAPI.
     *
     * @return array<string, mixed>
     */
    public function fetchFromRapidApi(string $host, string $apiKey, string $shortcode, string $fullUrl, ?string $proxyUrl = null): array
    {
        $encodedUrl = urlencode($fullUrl);
        $endpoints = [
            "/get_media_data.php?reel_post_code_or_url={$encodedUrl}&type=post",
            "/get_media_data.php?reel_post_code_or_url={$shortcode}&type=post",
            "/get_media_data.php?reel_post_code_or_url={$encodedUrl}&type=reel",
            "/get_reel_title.php?reel_post_code_or_url={$encodedUrl}&type=post",
            "/post_info?shortcode={$shortcode}",
            "/get_post?code_or_id_or_url={$shortcode}",
            "/media?url={$encodedUrl}",
            "/media_info?shortcode={$shortcode}",
        ];

        $normalizedHost = strtolower(trim($host));
        if (! filter_var($normalizedHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_contains($normalizedHost, '/')
            || ! str_ends_with($normalizedHost, '.p.rapidapi.com')) {
            throw new \InvalidArgumentException('Host RapidAPI tidak valid. Hanya subdomain *.p.rapidapi.com yang diizinkan.');
        }

        $client = $this->buildHttpClient([
            'x-rapidapi-host' => $normalizedHost,
            'x-rapidapi-key' => $apiKey,
        ], 20, $proxyUrl);

        $response = null;
        $baseUrl = 'https://'.rtrim($normalizedHost, '/');

        foreach ($endpoints as $ep) {
            try {
                $res = $client->get($baseUrl.$ep);
                if ($res->successful() && ! empty($res->json())) {
                    $response = $res;
                    break;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        if (! $response || ! $response->successful()) {
            throw new \RuntimeException('Respon RapidAPI gagal atau status error: '.($response ? $response->status() : 'No response'));
        }

        $json = $response->json();

        return $this->parser->parseInstagramResponse($json, $shortcode);
    }

    /**
     * Fallback menggunakan oEmbed resmi publik dari Instagram.
     *
     * @return array<string, mixed>
     */
    public function fetchFromOembed(string $url, string $shortcode, ?string $proxyUrl = null): array
    {
        $oembedUrl = 'https://api.instagram.com/oembed/?url='.urlencode($url);
        $res = $this->buildHttpClient([], 10, $proxyUrl)->get($oembedUrl);

        if ($res->successful()) {
            $data = $res->json();
            $caption = (string) ($data['title'] ?? '');
            $author = (string) ($data['author_name'] ?? '');
            $images = [];

            if (! empty($data['thumbnail_url']) && InstagramParser::isAllowedImageUrl((string) $data['thumbnail_url'])) {
                $images[] = (string) $data['thumbnail_url'];
            }

            $entities = $this->parser->extractCaptionEntities($caption);

            return [
                'shortcode' => $shortcode,
                'media_type' => 'image',
                'caption' => $caption,
                'author' => $author ?: null,
                'author_full_name' => null,
                'taken_at' => null,
                'location' => null,
                'hashtags' => $entities['hashtags'],
                'mentions' => $entities['mentions'],
                'likes_count' => null,
                'comments_count' => null,
                'video_poster_url' => null,
                'images' => $images,
            ];
        }

        return $this->emptyResult($shortcode);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResult(string $shortcode): array
    {
        return [
            'shortcode' => $shortcode,
            'media_type' => 'image',
            'caption' => '',
            'author' => null,
            'author_full_name' => null,
            'taken_at' => null,
            'location' => null,
            'hashtags' => [],
            'mentions' => [],
            'likes_count' => null,
            'comments_count' => null,
            'video_poster_url' => null,
            'images' => [],
        ];
    }
}
