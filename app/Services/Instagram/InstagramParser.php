<?php

namespace App\Services\Instagram;

class InstagramParser
{
    /**
     * Ekstrak shortcode dari link postingan / reel / tv Instagram.
     */
    public static function extractShortcode(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ! self::isInstagramHost((string) ($parts['host'] ?? ''))
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }

        return preg_match('#^/(?:p|reel|reels|tv)/([A-Za-z0-9_-]+)/?$#i', (string) ($parts['path'] ?? ''), $matches)
            ? $matches[1]
            : null;
    }

    /**
     * Cek apakah URL merupakan tautan Instagram yang didukung (termasuk /share/ dan instagr.am).
     */
    public static function isSupportedUrl(string $url): bool
    {
        if (self::extractShortcode($url) !== null) {
            return true;
        }

        return self::isShareOrShortUrl($url);
    }

    /**
     * Deteksi URL pendek/share Instagram yang perlu resolusi redirect sebelum ekstraksi shortcode.
     */
    public static function isShareOrShortUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $path = (string) ($parts['path'] ?? '');

        if (in_array($host, ['instagr.am', 'www.instagr.am'], true)) {
            return preg_match('#^/(?:p|reel|reels|tv|share)/#i', $path) === 1;
        }

        if (self::isInstagramHost($host)) {
            return preg_match('#^/share/(?:p|reel|reels|tv)/[A-Za-z0-9_-]+/?$#i', $path) === 1;
        }

        return false;
    }

    /**
     * Tentukan tipe path kanonik ('p', 'reel', atau 'tv') dari URL.
     */
    public static function extractCanonicalType(string $url): string
    {
        $path = (string) parse_url(trim($url), PHP_URL_PATH);
        if (preg_match('#^/(?:share/)?(reel|reels|tv)/#i', $path, $matches)) {
            return strtolower($matches[1]) === 'reels' ? 'reel' : strtolower($matches[1]);
        }

        return 'p';
    }

    public static function isInstagramHost(string $host): bool
    {
        return in_array(
            strtolower(rtrim($host, '.')),
            ['instagram.com', 'www.instagram.com', 'm.instagram.com', 'instagr.am', 'www.instagr.am'],
            true
        );
    }

    public static function isAllowedImageUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        foreach (['cdninstagram.com', 'fbcdn.net'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function metaContents(string $html, string $key): array
    {
        $contents = [];
        if (class_exists(\DOMDocument::class)) {
            $previous = libxml_use_internal_errors(true);
            try {
                $document = new \DOMDocument;
                if ($document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
                    foreach ($document->getElementsByTagName('meta') as $meta) {
                        $name = strtolower($meta->getAttribute('property') ?: $meta->getAttribute('name'));
                        if ($name === strtolower($key) && $meta->hasAttribute('content')) {
                            $contents[] = html_entity_decode($meta->getAttribute('content'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        }
                    }
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
        }

        if ($contents === [] && preg_match_all('/<meta\b[^>]*>/is', $html, $metaTags)) {
            foreach ($metaTags[0] as $tag) {
                preg_match_all('/([a-z_:.-]+)\s*=\s*(["\'])(.*?)\2/is', $tag, $attributes, PREG_SET_ORDER);
                $values = [];
                foreach ($attributes as $attribute) {
                    $values[strtolower($attribute[1])] = html_entity_decode($attribute[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                if (strtolower((string) ($values['property'] ?? $values['name'] ?? '')) === strtolower($key) && isset($values['content'])) {
                    $contents[] = $values['content'];
                }
            }
        }

        return array_values(array_unique(array_filter($contents, fn ($value) => trim($value) !== '')));
    }

    public function metaContent(string $html, string $key): ?string
    {
        return $this->metaContents($html, $key)[0] ?? null;
    }

    /**
     * Bersihkan caption dari og:title ("User on/di Instagram: \"...\"").
     */
    public function cleanCaptionFromOgTitle(string $rawTitle): string
    {
        $decoded = html_entity_decode($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('/(?:on|di)\s+Instagram:\s*["\']?(.*?)["\']?\s*$/isu', $decoded, $matches)) {
            $inner = trim($matches[1]);
            if ($inner !== '') {
                return $inner;
            }
        }

        return trim($decoded);
    }

    /**
     * Bersihkan caption dari og:description ("45 likes, 3 comments - user on Date: \"...\"").
     */
    public function cleanCaptionFromOgDesc(string $rawDesc): string
    {
        $decoded = html_entity_decode($rawDesc, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('/:\s*["\'](.*?)["\']?\s*$/isu', $decoded, $matches)) {
            $inner = trim($matches[1]);
            if ($inner !== '') {
                return $inner;
            }
        }

        return trim($decoded);
    }

    /**
     * Filter ketat untuk membersihkan daftar gambar:
     * - Mengeliminasi foto profil (-19/, profile_pic, avatar, s150x150, dll)
     * - Mengeliminasi aset statis / icon Meta
     * - Menghilangkan duplikasi berdasarkan unik ID slide gambar
     *
     * @param  array<string>  $images
     * @return array<string>
     */
    public function filterPostImages(array $images): array
    {
        $filtered = [];
        $seenKeys = [];

        foreach ($images as $url) {
            $trimmed = trim((string) $url);
            if (! self::isAllowedImageUrl($trimmed)) {
                continue;
            }

            if (preg_match('#(/t51\.[0-9]+-19/|/s150x150/|/s320x320/|/s100x100/|150_n\.|profile_pic|rsrc\.php|static\.cdninstagram|avatar|emoji)#i', $trimmed)) {
                continue;
            }

            $path = (string) parse_url($trimmed, PHP_URL_PATH);
            $base = basename($path);

            if (preg_match('/([0-9]{8,}_[0-9]{8,})/', $base, $mId)) {
                $key = $mId[1];
            } else {
                $key = strtok($base, '?');
            }

            if ($key !== '' && ! isset($seenKeys[$key])) {
                $seenKeys[$key] = true;
                $filtered[] = $trimmed;
            }
        }

        return $filtered;
    }

    /**
     * Ekstrak gambar utama dan slide carousel dari OpenGraph dan Twitter tags.
     * HANYA melakukan regex fallback CDN jika meta tag og:image/twitter:image tidak tersedia,
     * untuk mencegah terambilnya foto postingan rekomendasi/footer dari postingan lain.
     *
     * @return array<string>
     */
    public function extractImagesFromHtml(string $html): array
    {
        $images = [];

        $images = array_merge($images, $this->metaContents($html, 'og:image'));
        $images = array_merge($images, $this->metaContents($html, 'twitter:image'));

        // HANYA jika meta tag og:image & twitter:image kosong, lakukan fallback CDN
        if (empty($images)) {
            $unescaped = str_replace('\/', '/', $html);
            if (preg_match_all('#https://[a-zA-Z0-9.-]*(?:cdninstagram\.com|fbcdn\.net)/[^\s"\'<>]+#i', $unescaped, $mCdn)) {
                foreach ($mCdn[0] as $cdnUrl) {
                    $images[] = html_entity_decode($cdnUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }

        return $this->filterPostImages($images);
    }

    /**
     * Cari objek data media spesifik untuk $shortcode di dalam script JSON SSR.
     */
    public function findTargetMediaInJson(string $html, string $shortcode): ?array
    {
        if (! preg_match_all('/<script[^>]*>(.*?)<\/script>/is', $html, $scripts)) {
            return null;
        }

        foreach ($scripts[1] as $s) {
            if (! str_contains($s, $shortcode) || ! str_contains($s, '{')) {
                continue;
            }

            $json = json_decode($s, true);

            if (! is_array($json)) {
                if (preg_match('/(?:window\.__additionalDataLoaded\(.*?\s*,\s*|window\._sharedData\s*=\s*|\=\s*)(\{.*?\});?/s', $s, $mJson)) {
                    $json = json_decode($mJson[1], true);
                }
            }

            if (! is_array($json)) {
                if (preg_match_all('/(\{(?:[^{}]|(?R))*\})/s', $s, $mBlocks)) {
                    foreach ($mBlocks[1] as $block) {
                        if (! str_contains($block, $shortcode)) {
                            continue;
                        }
                        $decoded = json_decode($block, true);
                        if (is_array($decoded)) {
                            $found = $this->searchMediaRecursive($decoded, $shortcode);
                            if ($found) {
                                return $found;
                            }
                        }
                    }
                }

                continue;
            }

            $found = $this->searchMediaRecursive($json, $shortcode);
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    private function searchMediaRecursive(array $obj, string $shortcode): ?array
    {
        if ((isset($obj['code']) && $obj['code'] === $shortcode) || (isset($obj['shortcode']) && $obj['shortcode'] === $shortcode)) {
            if (isset($obj['image_versions2']) || isset($obj['if_not_gated_logged_out']) || isset($obj['carousel_media']) || isset($obj['edge_sidecar_to_children']) || isset($obj['video_versions']) || isset($obj['display_url'])) {
                return $obj;
            }
        }

        foreach ($obj as $val) {
            if (is_array($val)) {
                $res = $this->searchMediaRecursive($val, $shortcode);
                if ($res) {
                    return $res;
                }
            }
        }

        return null;
    }

    /**
     * Ekstrak hashtag dan mention dari teks caption.
     *
     * @return array{hashtags: list<string>, mentions: list<string>}
     */
    public function extractCaptionEntities(string $caption): array
    {
        $hashtags = [];
        if (preg_match_all('/#([\p{L}\p{N}_]{1,64})/u', $caption, $mTags)) {
            $hashtags = array_values(array_unique($mTags[1]));
        }

        $mentions = [];
        if (preg_match_all('/(?<![A-Za-z0-9._])@([A-Za-z0-9._]{1,30})/u', $caption, $mMentions)) {
            $mentions = array_values(array_unique(array_map(
                static fn (string $u): string => rtrim($u, '.'),
                $mMentions[1]
            )));
            $mentions = array_values(array_filter($mentions, static fn (string $u): bool => $u !== ''));
        }

        return [
            'hashtags' => $hashtags,
            'mentions' => $mentions,
        ];
    }

    /**
     * Parse halaman publik /p/{shortcode}/embed/captioned/ menjadi struktur standar.
     *
     * @return array<string, mixed>
     */
    public function parseEmbedHtml(string $html, string $shortcode): array
    {
        $caption = '';
        $author = null;
        $authorFullName = null;
        $likesCount = null;
        $commentsCount = null;
        $images = [];

        if (class_exists(\DOMDocument::class)) {
            $previous = libxml_use_internal_errors(true);
            try {
                $dom = new \DOMDocument;
                if ($dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
                    $xpath = new \DOMXPath($dom);

                    $captionNodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " Caption ")]');
                    if ($captionNodes && $captionNodes->length > 0) {
                        $rawCaption = trim((string) $captionNodes->item(0)?->textContent);
                        // Hapus prefix username dan suffix "View all X comments" jika ada
                        $rawCaption = preg_replace('/\s*View all\s+[\d,.]+\s+comments\s*$/iu', '', $rawCaption) ?? $rawCaption;
                        $caption = trim($rawCaption);
                    }

                    $usernameNodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " UsernameText ")]');
                    if ($usernameNodes && $usernameNodes->length > 0) {
                        $candidate = ltrim(trim((string) $usernameNodes->item(0)?->textContent), '@');
                        if ($candidate !== '') {
                            $author = $candidate;
                        }
                    }

                    $imgNodes = $xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " EmbeddedMediaImage ")]');
                    if ($imgNodes) {
                        foreach ($imgNodes as $imgNode) {
                            if ($imgNode instanceof \DOMElement) {
                                $src = trim($imgNode->getAttribute('src'));
                                if ($src !== '') {
                                    $images[] = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                                }
                            }
                        }
                    }
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
        }

        // Embed page juga sering menyisipkan JSON SSR (contextJSON / timeSliceImpl)
        $targetMedia = $this->findTargetMediaInJson($html, $shortcode);
        if ($targetMedia) {
            $fromJson = $this->parseInstagramResponse($targetMedia, $shortcode);
            if ($fromJson['caption'] !== '' && $caption === '') {
                $caption = $fromJson['caption'];
            }
            if (! empty($fromJson['author'])) {
                $author = $fromJson['author'];
            }
            if (! empty($fromJson['author_full_name'])) {
                $authorFullName = $fromJson['author_full_name'];
            }
            if (! empty($fromJson['images'])) {
                $images = array_merge($fromJson['images'], $images);
            }
            $likesCount = $fromJson['likes_count'] ?? null;
            $commentsCount = $fromJson['comments_count'] ?? null;
        }

        if ($images === []) {
            $images = $this->extractImagesFromHtml($html);
        } else {
            $images = $this->filterPostImages($images);
        }

        if ($author && $caption !== '' && str_starts_with($caption, $author)) {
            $caption = trim(substr($caption, strlen($author)));
        }

        $entities = $this->extractCaptionEntities($caption);
        $mediaType = count($images) > 1 ? 'carousel' : 'image';

        return [
            'shortcode' => $shortcode,
            'media_type' => $mediaType,
            'caption' => trim($caption),
            'author' => $author,
            'author_full_name' => $authorFullName,
            'taken_at' => $targetMedia ? ($this->parseInstagramResponse($targetMedia, $shortcode)['taken_at'] ?? null) : null,
            'location' => $targetMedia ? ($this->parseInstagramResponse($targetMedia, $shortcode)['location'] ?? null) : null,
            'hashtags' => $entities['hashtags'],
            'mentions' => $entities['mentions'],
            'likes_count' => $likesCount,
            'comments_count' => $commentsCount,
            'video_poster_url' => null,
            'images' => $images,
        ];
    }

    /**
     * Parsing struktur JSON beragam dari penyedia scraper Instagram.
     */
    public function parseInstagramResponse(array $data, string $shortcode): array
    {
        $payload = $data['data']['xdt_shortcode_media']
            ?? $data['data']['xdt_api__v1__media__shortcode__web_info']['items'][0]
            ?? $data['data']
            ?? $data['items'][0]
            ?? $data['graphql']['shortcode_media']
            ?? $data;

        $caption = '';
        if (isset($payload['caption'])) {
            $caption = is_array($payload['caption'])
                ? ($payload['caption']['text'] ?? '')
                : (string) $payload['caption'];
        } elseif (! empty($payload['edge_media_to_caption']['edges'][0]['node']['text'])) {
            $caption = (string) $payload['edge_media_to_caption']['edges'][0]['node']['text'];
        } elseif (! empty($payload['title'])) {
            $caption = (string) $payload['title'];
        } elseif (! empty($payload['description'])) {
            $caption = (string) $payload['description'];
        }

        $author = null;
        $authorFullName = null;
        if (! empty($payload['user']['username'])) {
            $author = (string) $payload['user']['username'];
            $authorFullName = ! empty($payload['user']['full_name']) ? (string) $payload['user']['full_name'] : null;
        } elseif (! empty($payload['owner']['username'])) {
            $author = (string) $payload['owner']['username'];
            $authorFullName = ! empty($payload['owner']['full_name']) ? (string) $payload['owner']['full_name'] : null;
        } elseif (! empty($payload['author_name'])) {
            $author = (string) $payload['author_name'];
        }

        $takenAt = null;
        $timestamp = $payload['taken_at'] ?? $payload['taken_at_timestamp'] ?? $payload['created_time'] ?? null;
        if ($timestamp && is_numeric($timestamp)) {
            $takenAt = date('Y-m-d H:i:s', (int) $timestamp);
        }

        $location = null;
        if (! empty($payload['location']['name'])) {
            $location = trim((string) $payload['location']['name']);
        }

        $likesCount = null;
        if (isset($payload['like_count']) && is_numeric($payload['like_count'])) {
            $likesCount = (int) $payload['like_count'];
        } elseif (isset($payload['edge_media_preview_like']['count']) && is_numeric($payload['edge_media_preview_like']['count'])) {
            $likesCount = (int) $payload['edge_media_preview_like']['count'];
        }

        $commentsCount = null;
        if (isset($payload['comment_count']) && is_numeric($payload['comment_count'])) {
            $commentsCount = (int) $payload['comment_count'];
        } elseif (isset($payload['edge_media_to_parent_comment']['count']) && is_numeric($payload['edge_media_to_parent_comment']['count'])) {
            $commentsCount = (int) $payload['edge_media_to_parent_comment']['count'];
        } elseif (isset($payload['edge_media_to_comment']['count']) && is_numeric($payload['edge_media_to_comment']['count'])) {
            $commentsCount = (int) $payload['edge_media_to_comment']['count'];
        }

        $images = [];

        if (! empty($payload['carousel_media']) && is_array($payload['carousel_media'])) {
            foreach ($payload['carousel_media'] as $item) {
                $img = $this->extractBestImageFromItem($item);
                if ($img) {
                    $images[] = $img;
                }
            }
        } elseif (! empty($payload['edge_sidecar_to_children']['edges']) && is_array($payload['edge_sidecar_to_children']['edges'])) {
            foreach ($payload['edge_sidecar_to_children']['edges'] as $edge) {
                $node = $edge['node'] ?? [];
                $img = $this->extractBestImageFromItem($node);
                if ($img) {
                    $images[] = $img;
                }
            }
        } elseif (! empty($payload['images']) && is_array($payload['images'])) {
            foreach ($payload['images'] as $imgItem) {
                if (is_string($imgItem)) {
                    $images[] = $imgItem;
                } elseif (is_array($imgItem)) {
                    $best = $this->extractBestImageFromItem($imgItem);
                    if ($best) {
                        $images[] = $best;
                    }
                }
            }
        }

        if (empty($images)) {
            $singleImg = $this->extractBestImageFromItem($payload);
            if ($singleImg) {
                $images[] = $singleImg;
            }
        }

        $filteredImages = [];
        foreach ($images as $imgUrl) {
            $trimmed = trim((string) $imgUrl);
            if (self::isAllowedImageUrl($trimmed) && ! in_array($trimmed, $filteredImages, true)) {
                $filteredImages[] = $trimmed;
            }
        }

        $isVideo = ! empty($payload['is_video'])
            || ! empty($payload['video_versions'])
            || ! empty($payload['video_url'])
            || ((int) ($payload['media_type'] ?? 0) === 2);

        $mediaType = 'image';
        if (count($filteredImages) > 1 || ! empty($payload['carousel_media']) || ! empty($payload['edge_sidecar_to_children']['edges'])) {
            $mediaType = 'carousel';
        } elseif ($isVideo) {
            $mediaType = 'video';
        }

        $videoPosterUrl = $isVideo ? ($filteredImages[0] ?? null) : null;
        $entities = $this->extractCaptionEntities($caption);

        return [
            'shortcode' => $shortcode,
            'media_type' => $mediaType,
            'caption' => trim($caption),
            'author' => $author,
            'author_full_name' => $authorFullName,
            'taken_at' => $takenAt,
            'location' => $location,
            'hashtags' => $entities['hashtags'],
            'mentions' => $entities['mentions'],
            'likes_count' => $likesCount,
            'comments_count' => $commentsCount,
            'video_poster_url' => $videoPosterUrl,
            'images' => $filteredImages,
        ];
    }

    /**
     * Ambil URL gambar resolusi terbaik dari sebuah node media item.
     */
    public function extractBestImageFromItem(array $item): ?string
    {
        if (! empty($item['image_versions2']['candidates']) && is_array($item['image_versions2']['candidates'])) {
            return (string) ($item['image_versions2']['candidates'][0]['url'] ?? null);
        }

        if (! empty($item['display_url'])) {
            return (string) $item['display_url'];
        }

        if (! empty($item['display_resources']) && is_array($item['display_resources'])) {
            $last = end($item['display_resources']);
            if (! empty($last['src'])) {
                return (string) $last['src'];
            }
        }

        if (! empty($item['thumbnail_url'])) {
            return (string) $item['thumbnail_url'];
        }
        if (! empty($item['image_url'])) {
            return (string) $item['image_url'];
        }
        if (! empty($item['url']) && is_string($item['url'])) {
            return (string) $item['url'];
        }

        return null;
    }
}
