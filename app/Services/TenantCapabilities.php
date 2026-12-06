<?php

namespace App\Services;

use App\Models\IndustryTemplate;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantModuleEntitlement;

class TenantCapabilities
{
    public const DIRECT_SALES = 'inventory.direct_sales';

    public const RECIPES = 'inventory.recipes';

    public const BOM = 'inventory.bom';

    public const PRODUCTION = 'inventory.production';

    public const SERVICE_CONSUMPTION = 'inventory.service_consumption';

    public const NEGATIVE_STOCK = 'inventory.negative_stock';

    public const UNIT_CONVERSIONS = 'inventory.unit_conversions';

    public const BATCH_TRACKING = 'inventory.batch_tracking';

    public const EXPIRY_TRACKING = 'inventory.expiry_tracking';

    public const MULTIPLE_LOCATIONS = 'inventory.multiple_locations';

    /**
     * @var array<int, string>
     */
    public const ALL_KEYS = [
        self::DIRECT_SALES,
        self::RECIPES,
        self::BOM,
        self::PRODUCTION,
        self::SERVICE_CONSUMPTION,
        self::NEGATIVE_STOCK,
        self::UNIT_CONVERSIONS,
        self::BATCH_TRACKING,
        self::EXPIRY_TRACKING,
        self::MULTIPLE_LOCATIONS,
    ];

    public function __construct(
        private readonly ModuleService $modules,
    ) {}

    public function allows(Tenant $tenant, string $capability): bool
    {
        $resolved = $this->all($tenant);

        return (bool) ($resolved[$capability] ?? false);
    }

    public function allowsNegativeStock(Tenant $tenant): bool
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $caps = is_array($settings['capabilities'] ?? null) ? $settings['capabilities'] : [];

        if (array_key_exists(self::NEGATIVE_STOCK, $caps)) {
            return (bool) $caps[self::NEGATIVE_STOCK];
        }

        if (is_array($caps['inventory'] ?? null) && array_key_exists('negative_stock', $caps['inventory'])) {
            return (bool) $caps['inventory']['negative_stock'];
        }

        if (array_key_exists('allow_negative_stock', $settings)) {
            return (bool) $settings['allow_negative_stock'];
        }

        return false;
    }

    /**
     * Resolve all capability flags for a tenant from industry defaults, module entitlements,
     * industry template settings, and explicit tenant-level overrides.
     *
     * @return array<string, bool>
     */
    public function all(Tenant $tenant): array
    {
        $industry = $this->normalizeIndustry((string) ($tenant->industry ?? 'retail'));

        $defaults = [
            self::DIRECT_SALES => ! in_array($industry, ['gym-fitness', 'car-hire-fleet', 'parcel-delivery'], true),
            self::RECIPES => in_array($industry, ['restaurant', 'hotel', 'bakery', 'cafe', 'hospitality'], true),
            self::BOM => in_array($industry, ['manufacturing', 'printing-branding', 'bakery'], true),
            self::PRODUCTION => in_array($industry, ['manufacturing', 'printing-branding', 'bakery'], true),
            self::SERVICE_CONSUMPTION => in_array($industry, ['auto-garage', 'printing-branding', 'salon', 'hotel'], true),
            self::NEGATIVE_STOCK => false,
            self::UNIT_CONVERSIONS => true,
            self::BATCH_TRACKING => in_array($industry, ['pharmacy', 'agrovet'], true),
            self::EXPIRY_TRACKING => in_array($industry, ['pharmacy', 'agrovet', 'restaurant', 'hotel'], true),
            self::MULTIPLE_LOCATIONS => Shop::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count() > 1,
        ];

        // Module entitlements can grant capabilities across industries.
        $enabledSlugs = TenantModuleEntitlement::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'enabled')
            ->with('module')
            ->get()
            ->pluck('module.slug')
            ->filter()
            ->all();

        if (in_array('mod-restaurant', $enabledSlugs, true) || in_array('mod-hospitality', $enabledSlugs, true)) {
            $defaults[self::RECIPES] = true;
            $defaults[self::DIRECT_SALES] = true;
        }
        if (in_array('mod-pharmacy', $enabledSlugs, true) || in_array('agrovet', $enabledSlugs, true)) {
            $defaults[self::BATCH_TRACKING] = true;
            $defaults[self::EXPIRY_TRACKING] = true;
        }
        if (in_array('garage', $enabledSlugs, true) || in_array('printing', $enabledSlugs, true) || in_array('salon', $enabledSlugs, true)) {
            $defaults[self::SERVICE_CONSUMPTION] = true;
        }
        if (in_array('printing', $enabledSlugs, true)) {
            $defaults[self::BOM] = true;
            $defaults[self::PRODUCTION] = true;
        }
        if (in_array('mod-multishop', $enabledSlugs, true) || in_array('mod-transfers', $enabledSlugs, true)) {
            $defaults[self::MULTIPLE_LOCATIONS] = true;
        }

        // IndustryTemplate JSON settings override if configured.
        $template = IndustryTemplate::query()->where('slug', $tenant->industry)->first();
        $templateCaps = data_get($template?->settings, 'capabilities', []);
        if (is_array($templateCaps)) {
            foreach ($templateCaps as $key => $value) {
                if (is_string($key)) {
                    $defaults[$key] = (bool) $value;
                }
            }
        }

        // Per-tenant explicit overrides allow hybrid business models (e.g., hotel with retail + recipes + laundry).
        $tenantCaps = data_get($tenant->settings, 'capabilities', []);
        if (is_array($tenantCaps)) {
            foreach ($tenantCaps as $key => $value) {
                if (is_string($key)) {
                    $defaults[$key] = (bool) $value;
                }
            }
        }

        if (data_get($tenant->settings, 'allow_negative_stock') !== null && ! array_key_exists(self::NEGATIVE_STOCK, (array) $tenantCaps)) {
            $defaults[self::NEGATIVE_STOCK] = (bool) data_get($tenant->settings, 'allow_negative_stock');
        }

        return $defaults;
    }

    private function normalizeIndustry(string $industry): string
    {
        return match (strtolower(trim($industry))) {
            'garage', 'auto-garage' => 'auto-garage',
            'printing', 'printing-branding' => 'printing-branding',
            'fleet', 'car-hire-fleet' => 'car-hire-fleet',
            'gym', 'gym-fitness' => 'gym-fitness',
            'courier', 'parcel-delivery' => 'parcel-delivery',
            'beauty-salon', 'spa', 'salon' => 'salon',
            default => strtolower(trim($industry)),
        };
    }
}
