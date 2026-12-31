<?php

namespace App\Support;

/**
 * Whitelist key settings yang boleh di-expose publik / di-edit admin.
 */
class PublicSettings
{
    /** @var list<string> */
    public const KEYS = [
        'site_name',
        'site_tagline',
        'site_description',
        'footer_text',
        'copyright',
        'report_url',
        'contact_email',
        'contact_phone',
        'contact_address',
        'geo_placename',
        'geo_region',
        'geo_lat',
        'geo_lng',
        'organization_type',
        'twitter_handle',
        'google_site_verification',
        'bing_site_verification',
        'logo_path',
        'site_logo',
        'favicon_path',
        'favicon_16_path',
        'apple_touch_icon_path',
        'og_image',
        'default_og_image',
        'social_instagram',
        'social_facebook',
        'social_tiktok',
        'social_youtube',
        'allow_ai_crawlers',
        'robots_extra',
        'sitemap_frequency',
        'sitemap_include_achievements',
        'sitemap_include_extracurriculars',
        // Sidebar & Widgets
        'widget_search_enabled',
        'widget_popular_enabled',
        'widget_categories_enabled',
        'widget_social_enabled',
        'widget_announcement_enabled',
        'widget_announcement_title',
        'widget_announcement_content',
        'widget_announcement_url',
        'widget_announcement_btn_text',
        // Socialite / OIDC Auth Public Buttons
        'auth_social_google_enabled',
        'auth_social_google_button_text',
        'auth_social_github_enabled',
        'auth_social_github_button_text',
        'auth_social_facebook_enabled',
        'auth_social_facebook_button_text',
        'auth_social_oidc_enabled',
        'auth_social_oidc_name',
        'auth_social_oidc_button_text',
        'openai_display_model_name',
    ];

    /** @var list<string> Secret keys & endpoint sensitif khusus super_admin (disimpan terenkripsi & di-mask saat dibaca). */
    public const SUPER_ADMIN_ONLY_KEYS = [
        'openai_api_key',
        'openai_base_url',
        'instagram_scraper_api_key',
        'instagram_session_cookie',
        'instagram_proxy_url',
        'auth_social_google_client_secret',
        'auth_social_github_client_secret',
        'auth_social_facebook_client_secret',
        'auth_social_oidc_client_secret',
        'auth_social_oidc_base_url',
        'auth_social_oidc_auth_url',
        'auth_social_oidc_token_url',
        'auth_social_oidc_userinfo_url',
    ];

    /** @var list<string> */
    public const ADMIN_KEYS = [
        ...self::KEYS,
        'openai_api_key',
        'openai_base_url',
        'openai_model',
        'openai_embedding_model',
        'openai_display_model_name',
        'openai_custom_prompt',
        'instagram_scraper_provider',
        'instagram_scraper_api_key',
        'instagram_scraper_api_host',
        'instagram_session_cookie',
        'instagram_proxy_url',
        // Socialite / OIDC Auth Secrets & Endpoints
        'auth_social_google_client_id',
        'auth_social_google_client_secret',
        'auth_social_github_client_id',
        'auth_social_github_client_secret',
        'auth_social_facebook_client_id',
        'auth_social_facebook_client_secret',
        'auth_social_oidc_client_id',
        'auth_social_oidc_client_secret',
        'auth_social_oidc_base_url',
        'auth_social_oidc_auth_url',
        'auth_social_oidc_token_url',
        'auth_social_oidc_userinfo_url',
    ];

    /**
     * @param  array<string, mixed>  $all
     * @return array<string, mixed>
     */
    public static function filterPublic(array $all): array
    {
        $imageKeys = [
            'logo_path', 'site_logo', 'favicon_path', 'favicon_16_path',
            'apple_touch_icon_path', 'og_image', 'default_og_image',
        ];

        $out = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $all)) {
                $val = $all[$key];
                if (in_array($key, $imageKeys, true) && is_string($val) && $val !== '') {
                    if (function_exists('app') && app()->bound('config')) {
                        $val = MediaStorage::url($val);
                    }
                }
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $all
     * @return array<string, mixed>
     */
    public static function filterAdmin(array $all): array
    {
        $imageKeys = [
            'logo_path', 'site_logo', 'favicon_path', 'favicon_16_path',
            'apple_touch_icon_path', 'og_image', 'default_og_image',
        ];

        $out = [];
        foreach (self::ADMIN_KEYS as $key) {
            if (array_key_exists($key, $all)) {
                $val = $all[$key];
                if (in_array($key, $imageKeys, true) && is_string($val) && $val !== '') {
                    if (function_exists('app') && app()->bound('config')) {
                        $val = MediaStorage::url($val);
                    }
                }
                $out[$key] = $val;
            }
        }

        return $out;
    }

    public static function isAllowed(string $key): bool
    {
        return in_array($key, self::ADMIN_KEYS, true);
    }
}
