<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ArticleInstagramAiTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_authentication_to_generate_article(): void
    {
        $response = $this->postJson('/api/v1/admin/articles/generate-from-instagram', [
            'url' => 'https://www.instagram.com/p/DF123abc/',
        ]);

        $response->assertUnauthorized();
    }

    public function test_validates_instagram_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/articles/generate-from-instagram', [
            'url' => 'https://facebook.com/not-instagram',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('instagram.com', $response->json('message'));

        $this->postJson('/api/v1/admin/articles/generate-from-instagram', [
            'url' => 'https://instagram.com.evil.example/p/DF123abc/',
        ])->assertStatus(422);
    }

    public function test_successfully_processes_instagram_post_with_ai(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        Setting::setValue('openai_api_key', 'sk-test-mock-key');
        Setting::setValue('instagram_scraper_api_key', 'rapid-mock-key');

        // Fake image binary (1x1 PNG)
        $fakePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        Http::fake([
            // Mock RapidAPI endpoint
            'https://instagram-scraper-stable-api.p.rapidapi.com/*' => Http::response([
                'data' => [
                    'caption' => ['text' => 'Upacara bendera memperingati HUT RI ke-81 di SMA Negeri 1 Gedeg berjalan khidmat.'],
                    'user' => ['username' => 'sman1gedeg'],
                    'taken_at' => 1725619200,
                    'carousel_media' => [
                        [
                            'image_versions2' => [
                                'candidates' => [['url' => 'https://scontent.cdninstagram.com/mock-slide1.jpg']],
                            ],
                        ],
                        [
                            'image_versions2' => [
                                'candidates' => [['url' => 'https://scontent.cdninstagram.com/mock-slide2.jpg']],
                            ],
                        ],
                    ],
                ],
            ], 200),

            // Mock Image CDN downloads
            'https://scontent.cdninstagram.com/*' => Http::response($fakePng, 200, ['Content-Type' => 'image/png']),

            // Mock OpenAI chat completions
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'title' => 'Peringatan HUT RI ke-81 di SMAN 1 Gedeg Berlangsung Khidmat',
                                'slug' => 'peringatan-hut-ri-ke-81-di-sman-1-gedeg-berlangsung-khidmat',
                                'excerpt' => 'Upacara bendera memperingati HUT RI di SMAN 1 Gedeg berjalan dengan penuh khidmat dan semarak.',
                                'body_html' => '<p>Upacara kemerdekaan berlangsung di lapangan utama.</p>{{IMAGE_1}}<p>Seluruh dewan guru dan siswa mengikuti kegiatan dengan disiplin.</p>',
                                'tags' => ['HUT RI', 'Upacara', 'Kesiswaan'],
                                'focus_keyword' => 'Upacara HUT RI SMAN 1 Gedeg',
                                'meta_title' => 'Peringatan HUT RI ke-81 di SMAN 1 Gedeg',
                                'meta_description' => 'Upacara bendera memperingati HUT RI di SMAN 1 Gedeg berjalan dengan penuh khidmat dan semarak.',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/admin/articles/generate-from-instagram', [
            'url' => 'https://www.instagram.com/p/DF123abc/',
            'tone' => 'formal_news',
        ]);

        $response->assertOk();
        $this->assertTrue($response->json('success'));

        $data = $response->json('data');
        $this->assertSame('Peringatan HUT RI ke-81 di SMAN 1 Gedeg Berlangsung Khidmat', $data['title']);
        $this->assertNotEmpty($data['cover_path']);
        $this->assertNotEmpty($data['cover_url']);
        $this->assertStringContainsString('Upacara kemerdekaan', $data['body']);
        $this->assertSame('HUT RI, Upacara, Kesiswaan', $data['tags_text']);
        $this->assertSame(2, $data['images_count']);
        $this->assertContains('Instagram', array_column($data['sources'], 'type'));
    }

    public function test_manual_caption_can_complete_import_when_instagram_is_unavailable(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);
        Setting::setValue('openai_api_key', 'sk-test-mock-key');
        Http::fake([
            'https://www.instagram.com/*' => Http::response([], 403),
            'https://api.instagram.com/*' => Http::response([], 403),
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'title' => 'Kegiatan Sekolah Berlangsung',
                    'body_html' => '<p>Kegiatan sekolah berlangsung.</p>',
                    'tags' => [],
                ])]]],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/admin/articles/generate-from-instagram', [
            'url' => 'https://www.instagram.com/p/DF123abc/',
            'manual_caption' => 'Kegiatan literasi siswa dilaksanakan di perpustakaan sekolah.',
        ]);

        $response->assertOk()->assertJsonPath('data.images_count', 0);
        $this->assertContains('Instagram', array_column($response->json('data.sources'), 'type'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/completions')
            && str_contains($request['messages'][1]['content'], 'Kegiatan literasi siswa'));
    }

    public function test_can_save_article_with_tags_and_bulk_delete_with_uuids(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/articles', [
            'title' => 'Artikel Prestasi Sekolah',
            'slug' => 'artikel-prestasi-sekolah',
            'body' => '<p>Konten artikel prestasi sekolah.</p>',
            'status' => 'published',
            'tags' => ['Prestasi Siswa', 'SMAN 1 Gedeg'],
        ]);

        $response->assertCreated();
        $articleId = $response->json('id');
        $this->assertNotEmpty($articleId);
        $this->assertCount(2, $response->json('tags'));

        // Test bulk delete with UUID
        $bulkResponse = $this->postJson('/api/v1/admin/articles/bulk-delete', [
            'ids' => [$articleId],
        ]);

        $bulkResponse->assertOk();
        $this->assertSame(1, $bulkResponse->json('count'));
    }

    public function test_can_preview_instagram_post_via_embed_fallback_and_share_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);

        $embedHtml = <<<'HTML'
<html><body>
  <span class="UsernameText">@sman1gedeg</span>
  <img class="EmbeddedMediaImage" src="https://scontent.cdninstagram.com/v/t51.82787-15/embed_slide1.jpg" />
  <div class="Caption">sman1gedeg Dokumentasi seminar literasi digital #literasi</div>
</body></html>
HTML;

        Http::fake([
            'https://www.instagram.com/share/p/*' => Http::response('', 302, [
                'Location' => 'https://www.instagram.com/p/EmbedShare99/',
            ]),
            'https://www.instagram.com/p/EmbedShare99/' => Http::response('', 403),
            'https://www.instagram.com/p/EmbedShare99/embed/captioned/' => Http::response($embedHtml, 200),
        ]);

        $response = $this->postJson('/api/v1/admin/articles/preview-instagram', [
            'url' => 'https://www.instagram.com/share/p/abc123/',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.shortcode', 'EmbedShare99')
            ->assertJsonPath('data.author', 'sman1gedeg')
            ->assertJsonPath('data.scraper_tier', 'embed_captioned')
            ->assertJsonPath('data.hashtags.0', 'literasi');
    }

    public function test_public_settings_never_expose_instagram_proxy_or_cookie(): void
    {
        Setting::setValue('instagram_proxy_url', 'http://proxy.example.com:8080');
        Setting::setValue('instagram_session_cookie', 'secret-session-cookie');

        $response = $this->getJson('/api/v1/settings/public');
        $response->assertOk();

        $json = $response->json();
        $this->assertArrayNotHasKey('instagram_proxy_url', $json);
        $this->assertArrayNotHasKey('instagram_session_cookie', $json);
    }
}
