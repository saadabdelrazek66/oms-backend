<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class VaultPlatform extends Model
{
    protected $fillable = [
        'name',
        'category',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Comprehensive default catalog of platforms used by agencies and clients.
     */
    public static function defaultCatalog(): array
    {
        return [
            // Social Media
            ['name' => 'Facebook', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Instagram', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'TikTok', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'YouTube', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'X (Twitter)', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'LinkedIn', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Snapchat', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Pinterest', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Threads', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Telegram', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'WhatsApp Business', 'category' => 'التواصل الاجتماعي'],
            ['name' => 'Reddit', 'category' => 'التواصل الاجتماعي'],

            // Ads & Analytics
            ['name' => 'Meta Business Suite', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Ads', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'TikTok Ads Manager', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Snapchat Ads Manager', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Analytics', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Tag Manager', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Search Console', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Merchant Center', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'Google Business Profile', 'category' => 'الإعلانات والتحليلات'],
            ['name' => 'LinkedIn Campaign Manager', 'category' => 'الإعلانات والتحليلات'],

            // Web & E-commerce
            ['name' => 'WordPress', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Shopify', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Salla (سلة)', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Zid (زد)', 'category' => 'المواقع والمتاجر'],
            ['name' => 'WooCommerce', 'category' => 'المواقع والمتاجر'],
            ['name' => 'EasyOrder', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Webflow', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Wix', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Squarespace', 'category' => 'المواقع والمتاجر'],
            ['name' => 'Magento', 'category' => 'المواقع والمتاجر'],
            ['name' => 'OpenCart', 'category' => 'المواقع والمتاجر'],

            // Hosting, Domains & Cloud
            ['name' => 'Hostinger', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'GoDaddy', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Namecheap', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Cloudflare', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'cPanel', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'WHM', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'AWS', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Google Cloud', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'DigitalOcean', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Vercel', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Bluehost', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'SiteGround', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Contabo', 'category' => 'الاستضافة والدومينات'],
            ['name' => 'Hetzner', 'category' => 'الاستضافة والدومينات'],

            // Email, CRM & Payments
            ['name' => 'Gmail / Google Workspace', 'category' => 'البريد والأنظمة'],
            ['name' => 'Outlook / Microsoft 365', 'category' => 'البريد والأنظمة'],
            ['name' => 'Zoho Mail / CRM', 'category' => 'البريد والأنظمة'],
            ['name' => 'HubSpot', 'category' => 'البريد والأنظمة'],
            ['name' => 'Mailchimp', 'category' => 'البريد والأنظمة'],
            ['name' => 'Klaviyo', 'category' => 'البريد والأنظمة'],
            ['name' => 'Brevo', 'category' => 'البريد والأنظمة'],
            ['name' => 'Bitrix24', 'category' => 'البريد والأنظمة'],
            ['name' => 'Paymob', 'category' => 'بوابات الدفع'],
            ['name' => 'Stripe', 'category' => 'بوابات الدفع'],
            ['name' => 'PayPal', 'category' => 'بوابات الدفع'],
            ['name' => 'Fawry', 'category' => 'بوابات الدفع'],
            ['name' => 'Moyasar', 'category' => 'بوابات الدفع'],

            // Design & Productivity Tools
            ['name' => 'Canva', 'category' => 'التصميم والأدوات'],
            ['name' => 'Figma', 'category' => 'التصميم والأدوات'],
            ['name' => 'Adobe Creative Cloud', 'category' => 'التصميم والأدوات'],
            ['name' => 'Envato Elements', 'category' => 'التصميم والأدوات'],
            ['name' => 'Freepik', 'category' => 'التصميم والأدوات'],
            ['name' => 'Shutterstock', 'category' => 'التصميم والأدوات'],
            ['name' => 'CapCut', 'category' => 'التصميم والأدوات'],
            ['name' => 'Notion', 'category' => 'التصميم والأدوات'],
            ['name' => 'Trello', 'category' => 'التصميم والأدوات'],
            ['name' => 'Slack', 'category' => 'التصميم والأدوات'],
            ['name' => 'Zoom', 'category' => 'التصميم والأدوات'],
            ['name' => 'Google Drive', 'category' => 'التصميم والأدوات'],
        ];
    }

    /**
     * Seed the default catalog if the table is empty and backfill any custom credential platforms.
     */
    public static function syncDefaultsAndExisting(): void
    {
        if (static::count() === 0) {
            $now = now();
            $rows = [];
            foreach (static::defaultCatalog() as $index => $item) {
                $rows[] = [
                    'name' => $item['name'],
                    'category' => $item['category'],
                    'is_active' => true,
                    'sort_order' => $index + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            static::insert($rows);
        }

        // Ensure any historical credential platform names also appear in the catalog.
        $existingPlatforms = DB::table('client_credentials')
            ->select('platform')
            ->whereNotNull('platform')
            ->where('platform', '!=', '')
            ->distinct()
            ->pluck('platform');

        foreach ($existingPlatforms as $platformName) {
            static::ensureExists((string) $platformName, 'مخصصة');
        }
    }

    /**
     * Find an existing platform case-insensitively or create a new catalog entry.
     */
    public static function ensureExists(string $name, string $category = 'أخرى'): self
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        $existing = static::whereRaw('LOWER(name) = ?', [mb_strtolower($normalized)])->first();
        if ($existing) {
            if (!$existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        $nextOrder = ((int) static::max('sort_order')) + 1;

        return static::create([
            'name' => $normalized,
            'category' => $category,
            'is_active' => true,
            'sort_order' => $nextOrder,
        ]);
    }
}
