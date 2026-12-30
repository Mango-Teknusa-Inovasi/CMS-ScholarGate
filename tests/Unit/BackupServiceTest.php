<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Models\Plugin;
use App\Models\Tag;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackupServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_creates_portable_archive_handling_composite_keys_and_plugins(): void
    {
        $service = app(BackupService::class);

        // Seed an article with tag (populates article_tag composite pivot table)
        $article = Article::create([
            'title' => 'Judul Uji Backup',
            'slug' => 'judul-uji-backup',
            'body' => '<p>Konten artikel untuk backup.</p>',
            'status' => 'published',
        ]);
        $tag = Tag::create(['name' => 'Uji', 'slug' => 'uji']);
        $article->tags()->attach($tag->id);

        // Seed a plugin
        Plugin::create([
            'slug' => 'test-plugin',
            'name' => 'Test Plugin',
            'version' => '1.0.0',
            'is_active' => true,
            'manifest' => ['author' => 'ScholarGate'],
            'settings' => ['theme' => 'dark'],
        ]);

        $result = $service->create();

        $this->assertNotEmpty($result['filename']);
        $this->assertFileExists($result['path']);
        $this->assertGreaterThan(0, $result['size']);

        // Clean up generated backup file
        if (File::exists($result['path'])) {
            File::delete($result['path']);
        }
    }

    public function test_backup_restore_from_json_preserves_content_and_plugins(): void
    {
        $service = app(BackupService::class);

        $jsonPayload = json_encode([
            'app' => 'scholargate',
            'version' => BackupService::FORMAT_VERSION,
            'portable' => true,
            'source_connection' => 'mysql',
            'tables' => [
                'articles' => [
                    [
                        'id' => '01a07503-aa64-70d3-a9ac-7c5f79369590',
                        'title' => 'Artikel Restore',
                        'slug' => 'artikel-restore',
                        'body' => '<p>Konten yang di-restore.</p>',
                        'status' => 'published',
                        'is_featured' => 1,
                        'published_at' => '2026-09-01T10:00:00+07:00',
                    ],
                ],
                'plugins' => [
                    [
                        'slug' => 'portal-addon',
                        'name' => 'Portal Addon',
                        'version' => '1.2.0',
                        'is_active' => true,
                        'manifest' => ['type' => 'feature'],
                        'settings' => ['enabled' => true],
                    ],
                ],
            ],
        ]);

        // In replace mode, systemSettingTables (including plugins) are restored
        $res = $service->restoreFromJson($jsonPayload, 'replace');

        $this->assertGreaterThan(0, $res['rows']);
        $this->assertDatabaseHas('articles', ['title' => 'Artikel Restore']);
        $this->assertDatabaseHas('plugins', ['slug' => 'portal-addon', 'version' => '1.2.0']);
    }

    public function test_backup_export_and_restore_include_all_ppid_tables_and_skip_storage_configuration(): void
    {
        $service = app(BackupService::class);

        \Illuminate\Support\Facades\DB::table('ppid_settings')->insert([
            'id' => 1,
            'data' => json_encode(['enabled' => true, 'accepting' => false, 'name' => 'PPID Uji']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('ppid_forms')->insert([
            'kind' => 'request',
            'version' => 1,
            'fields' => json_encode([['key' => 'name', 'type' => 'text', 'label' => 'Nama']]),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('ppid_documents')->insert([
            'id' => '01a07503-bb64-70d3-a9ac-7c5f79369591',
            'title' => 'Dokumen PPID Backup',
            'classification' => 'berkala',
            'source' => 'link',
            'source_url' => 'https://example.com/dokumen.pdf',
            'status' => 'draft',
            'version' => 0,
            'origin' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $service->create();
        $json = $service->extractJsonFromUpload($result['path'], $result['filename']);
        $payload = json_decode($json, true);

        foreach (\App\Services\Backup\BackupConfig::$ppidTables as $table) {
            $this->assertArrayHasKey($table, $payload['tables'], "Tabel {$table} harus ada di export backup");
        }

        // Inject storage.configuration and ensure restore skips it safely
        $payload['tables']['settings'][] = [
            'id' => '01a07503-bb64-70d3-a9ac-7c5f79369592',
            'key' => 'storage.configuration',
            'value' => 'corrupted-ciphertext',
        ];
        $payload['tables']['settings'][] = [
            'id' => '01a07503-bb64-70d3-a9ac-7c5f79369593',
            'key' => 'site_name',
            'value' => 'Portal Setelah Restore',
        ];

        $res = $service->restoreFromJson(json_encode($payload), 'replace');

        $this->assertDatabaseHas('ppid_documents', ['title' => 'Dokumen PPID Backup']);
        $this->assertDatabaseHas('ppid_settings', ['id' => 1]);
        $this->assertDatabaseHas('settings', ['key' => 'site_name', 'value' => 'Portal Setelah Restore']);
        $this->assertDatabaseMissing('settings', ['key' => 'storage.configuration']);
        $this->assertContains('settings.storage.configuration (dilewati — konfigurasi ulang per lingkungan)', $res['skipped']);

        if (File::exists($result['path'])) {
            File::delete($result['path']);
        }
    }
}
