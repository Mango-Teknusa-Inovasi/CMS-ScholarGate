<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Media;
use App\Models\Setting;
use App\Services\Instagram\InstagramFetcher;
use App\Services\Instagram\InstagramParser;
use App\Support\MediaStorage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InstagramArticleImportService
{
    public function __construct(
        private InstagramScraperService $scraper,
        private OpenAiArticleService $aiService,
        private ImageOptimizer $imageOptimizer
    ) {}

    /**
     * Proses lengkap: Scrape Instagram -> Unduh Gambar -> Optimasi WebP -> Tulis Artikel AI -> Tata Foto.
     *
     * @param  array{tone?: string, manual_caption?: ?string}  $options
     * @return array<string, mixed>
     */
    public function importFromInstagram(string $url, array $options = [], ?string $userId = null): array
    {
        // 1. Ambil data dari Instagram
        $caption = trim((string) ($options['manual_caption'] ?? ''));
        if (! InstagramParser::isSupportedUrl($url)) {
            throw new \InvalidArgumentException('Tautan postingan Instagram tidak valid.');
        }

        $shortcode = InstagramScraperService::extractShortcode($url) ?? 'ig-'.Str::lower(Str::random(8));

        try {
            $scraped = $this->scraper->fetchPost($url);
        } catch (\RuntimeException $e) {
            if ($caption === '') {
                throw $e;
            }
            $scraped = [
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
                'scraper_tier' => 'manual',
                'images' => [],
            ];
        }

        if ($caption === '') {
            $caption = trim((string) ($scraped['caption'] ?? ''));
        }

        if ($caption === '' && empty($scraped['images'])) {
            throw new \RuntimeException('Tidak ada caption maupun gambar yang berhasil diambil dari tautan Instagram ini.');
        }

        // 2. Download dan simpan gambar-gambar dari Instagram ke Media Library
        $localImages = [];
        $shortcode = $scraped['shortcode'] ?: $shortcode;
        $proxyUrl = null;
        $rawProxy = trim((string) Setting::getValue('instagram_proxy_url', ''));
        if ($rawProxy !== '') {
            try {
                $rawProxy = trim(\Illuminate\Support\Facades\Crypt::decryptString($rawProxy));
            } catch (\Throwable) {
                // fallback nilai legacy plaintext
            }
            $proxyUrl = InstagramFetcher::validateProxyUrl($rawProxy);
        }

        foreach (array_slice($scraped['images'] ?? [], 0, 10) as $idx => $remoteImgUrl) {
            try {
                if (! InstagramParser::isAllowedImageUrl((string) $remoteImgUrl)) {
                    continue;
                }

                $httpOptions = ['allow_redirects' => false];
                if ($proxyUrl !== null) {
                    $httpOptions['proxy'] = $proxyUrl;
                }

                $response = Http::connectTimeout(5)
                    ->timeout(20)
                    ->withOptions($httpOptions)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                        'Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
                    ])
                    ->get($remoteImgUrl);

                if (! $response->successful()) {
                    continue;
                }

                $contentLength = (int) $response->header('Content-Length', 0);
                if ($contentLength > 12 * 1024 * 1024) {
                    continue;
                }

                $binary = $response->body();
                $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
                $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
                if (strlen($binary) < 20 || strlen($binary) > 12 * 1024 * 1024
                    || ! in_array($mime, $allowedMimes, true)) {
                    continue;
                }

                $imgInfo = @getimagesizefromstring($binary);
                if ($imgInfo === false || ! in_array($imgInfo['mime'] ?? '', $allowedMimes, true)) {
                    continue;
                }

                $originalName = "instagram-{$shortcode}-".($idx + 1);
                $stored = $this->imageOptimizer->storeBinary($binary, $originalName, 'uploads');

                // Daftarkan ke Media Library agar admin bisa menggunakannya kembali
                $media = Media::create([
                    'user_id' => $userId,
                    'path' => $stored['path'],
                    'filename' => $stored['filename'],
                    'original_filename' => "{$originalName}.webp",
                    'disk' => $stored['disk'] ?? MediaStorage::diskName(),
                    'mime' => $stored['mime'] ?? 'image/webp',
                    'size' => $stored['size'],
                    'alt' => "Dokumentasi Instagram {$shortcode} foto ".($idx + 1),
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'optimized' => true,
                ]);

                $localImages[] = [
                    'id' => $media->id,
                    'path' => $stored['path'],
                    'url' => MediaStorage::url($stored['path']) ?: $stored['url'],
                    'width' => $stored['width'],
                    'height' => $stored['height'],
                    'alt' => $media->alt,
                ];
            } catch (\Throwable $e) {
                Log::warning("Gagal mengunduh gambar {$idx} dari Instagram: ".$e->getMessage());
            }
        }

        // 3. Tentukan Cover Image
        $coverPath = '';
        $coverUrl = '';
        if (! empty($localImages)) {
            $coverPath = $localImages[0]['path'];
            $coverUrl = $localImages[0]['url'];
        }

        // 4. Generate Artikel menggunakan OpenAI
        $contextCaption = $caption;
        if (! empty($scraped['location'])) {
            $contextCaption .= "\n\nLokasi: ".$scraped['location'];
        }

        $aiResult = $this->aiService->generateArticle([
            'caption' => $contextCaption,
            'image_count' => count($localImages),
            'tone' => $options['tone'] ?? 'formal_news',
            'author' => $scraped['author'] ?? null,
            'date' => $scraped['taken_at'] ?? null,
        ]);

        // 5. Penataan Gambar (Carousel / Multiple Images)
        $bodyHtml = $aiResult['body_html'];
        $placedIndices = [];

        // Gambar ke-2, 3, dst (index 1..)
        $additionalImages = array_slice($localImages, 1);

        if (! empty($additionalImages)) {
            // A. Ganti placeholder {{IMAGE_1}}, {{IMAGE_2}}, dst jika AI menyisipkannya
            foreach ($additionalImages as $relativeIdx => $img) {
                $placeholderIdx = $relativeIdx + 1; // 1-indexed placeholder
                $token = "{{IMAGE_{$placeholderIdx}}}";

                if (str_contains($bodyHtml, $token)) {
                    $imageUrl = e($img['url']);
                    $imageAlt = e($img['alt']);
                    $imgFigure = <<<HTML
<figure class="my-6 block overflow-hidden rounded-xl border border-slate-200 shadow-xs dark:border-slate-800">
  <img src="{$imageUrl}" alt="{$imageAlt}" class="w-full h-auto object-cover" loading="lazy" />
  <figcaption class="px-4 py-2 text-center text-xs text-slate-500 bg-slate-50 dark:bg-slate-900/50">Dokumentasi kegiatan (Foto {$placeholderIdx})</figcaption>
</figure>
HTML;
                    $bodyHtml = str_replace($token, $imgFigure, $bodyHtml);
                    $placedIndices[] = $relativeIdx;
                }
            }

            // B. Jika masih ada gambar yang belum terpasang di placeholder, SELIPKAN secara cerdas di sela-sela paragraf berita!
            $unplacedImages = [];
            foreach ($additionalImages as $relativeIdx => $img) {
                if (! in_array($relativeIdx, $placedIndices, true)) {
                    $unplacedImages[] = $img;
                }
            }

            if (! empty($unplacedImages)) {
                // Cari semua posisi penutup paragraf </p>
                $pPositions = [];
                $offset = 0;
                while (($pos = strpos($bodyHtml, '</p>', $offset)) !== false) {
                    $pPositions[] = $pos + strlen('</p>');
                    $offset = $pos + strlen('</p>');
                }

                $totalP = count($pPositions);
                if ($totalP >= 2) {
                    // Hitung langkah interval pembagian foto di antara paragraf
                    $step = max(1, (int) floor($totalP / (count($unplacedImages) + 1)));

                    $insertPlan = [];
                    foreach ($unplacedImages as $uIdx => $uImg) {
                        $targetPIndex = min($totalP - 1, max(0, ($uIdx + 1) * $step - 1));
                        $picNum = $uIdx + 2;

                        $imageUrl = e($uImg['url']);
                        $imageAlt = e($uImg['alt']);
                        $imgFigure = <<<HTML

<figure class="my-6 block overflow-hidden rounded-xl border border-slate-200 shadow-xs dark:border-slate-800">
  <img src="{$imageUrl}" alt="{$imageAlt}" class="w-full h-auto object-cover" loading="lazy" />
  <figcaption class="px-4 py-2 text-center text-xs text-slate-500 bg-slate-50 dark:bg-slate-900/50">Dokumentasi foto kegiatan (Foto {$picNum})</figcaption>
</figure>

HTML;
                        $insertPlan[] = [
                            'pos' => $pPositions[$targetPIndex],
                            'html' => $imgFigure,
                        ];
                    }

                    // Urutkan posisi dari terbesar ke terkecil agar penggantian string presisi
                    usort($insertPlan, fn ($a, $b) => $b['pos'] <=> $a['pos']);

                    foreach ($insertPlan as $item) {
                        $bodyHtml = substr_replace($bodyHtml, $item['html'], $item['pos'], 0);
                    }
                } else {
                    // Jika paragraf < 2, selipkan gambar di bagian akhir secara berurutan
                    foreach ($unplacedImages as $uIdx => $uImg) {
                        $picNum = $uIdx + 2;
                        $imageUrl = e($uImg['url']);
                        $imageAlt = e($uImg['alt']);
                        $bodyHtml .= <<<HTML

<figure class="my-6 block overflow-hidden rounded-xl border border-slate-200 shadow-xs dark:border-slate-800">
  <img src="{$imageUrl}" alt="{$imageAlt}" class="w-full h-auto object-cover" loading="lazy" />
  <figcaption class="px-4 py-2 text-center text-xs text-slate-500 bg-slate-50 dark:bg-slate-900/50">Dokumentasi foto kegiatan (Foto {$picNum})</figcaption>
</figure>
HTML;
                    }
                }
            }
        }

        // Bersihkan token placeholder yang mungkin tidak terpakai
        $bodyHtml = preg_replace('/\{\{IMAGE_\d+\}\}/', '', $bodyHtml);

        $categoryId = null;
        $categoryName = $aiResult['category'] ?? '';
        if ($categoryName !== '') {
            $catSlug = Str::slug($categoryName) ?: 'cat-'.Str::random(4);
            $category = Category::query()->firstOrCreate(
                ['slug' => $catSlug],
                ['name' => $categoryName]
            );
            $categoryId = $category->id;
            $categoryName = $category->name;
        }

        return [
            'title' => $aiResult['title'],
            'slug' => $aiResult['slug'],
            'excerpt' => $aiResult['excerpt'],
            'body' => $bodyHtml,
            'cover_path' => $coverPath,
            'cover_url' => $coverUrl,
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'tags_text' => implode(', ', $aiResult['tags']),
            'focus_keyword' => $aiResult['focus_keyword'],
            'meta_title' => $aiResult['meta_title'],
            'meta_description' => $aiResult['meta_description'],
            'images_count' => count($localImages),
            'images' => $localImages,
            'source_url' => $scraped['resolved_url'] ?? $url,
            'author' => $scraped['author'] ?? null,
            'scraper_tier' => $scraped['scraper_tier'] ?? null,
            'metadata' => [
                'media_type' => $scraped['media_type'] ?? 'image',
                'location' => $scraped['location'] ?? null,
                'hashtags' => $scraped['hashtags'] ?? [],
                'mentions' => $scraped['mentions'] ?? [],
                'likes_count' => $scraped['likes_count'] ?? null,
                'comments_count' => $scraped['comments_count'] ?? null,
            ],
            'sources' => array_merge($aiResult['sources'] ?? [], [[
                'type' => 'Instagram',
                'title' => 'Sumber materi Instagram',
                'url' => $url,
            ]]),
            'fact_check_notes' => $aiResult['fact_check_notes'] ?? [],
        ];
    }
}
