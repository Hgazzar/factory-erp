<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CompanySetting;
use App\Models\Nursery\NurserySetting;
use App\Models\TenantFeature;
use App\Models\TenantProfile;
use App\Models\User;
use App\Services\ChartOfAccountsProvisioner;
use App\Services\Nursery\NurserySubscriptionService;
use App\Services\Tenant\NicheCatalog;
use App\Services\Tenant\TenantFeatureRegistry;
use App\Services\Tenant\TenantModuleRegistry;
use App\Support\PremiumFeatureKeys;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * حساب حضانة ميرادا (إنتاج / محلي).
 *
 * تشغيل: php artisan db:seed --class=MiradaNurserySeeder
 */
final class MiradaNurserySeeder extends Seeder
{
    public const SLUG = 'mirada';

    public const EMAIL = 'mirada@nursery.test';

    public const PASSWORD = 'password';

    public function run(): void
    {
        $this->call(SystemModuleSeeder::class);

        $nicheCatalog = app(NicheCatalog::class);
        $moduleRegistry = app(TenantModuleRegistry::class);
        $featureRegistry = app(TenantFeatureRegistry::class);

        $tenant = DB::transaction(function () use ($nicheCatalog, $moduleRegistry) {
            $tenant = User::query()->firstOrCreate(
                ['email' => self::EMAIL],
                [
                    'name' => 'مدير حضانة ميرادا',
                    'role' => 'admin',
                    'password' => Hash::make(self::PASSWORD),
                ],
            );

            $tenant->forceFill([
                'name' => 'مدير حضانة ميرادا',
                'password' => Hash::make(self::PASSWORD),
                'role' => 'admin',
            ])->save();

            CompanySetting::query()->updateOrCreate(
                ['user_id' => $tenant->id],
                ['name' => 'حضانة ميرادا'],
            );

            $profile = TenantProfile::query()->firstOrNew(['tenant_user_id' => (int) $tenant->id]);
            $profile->fill([
                'tenant_user_id' => (int) $tenant->id,
                'niche_key' => 'nurseries',
                'domain' => self::SLUG,
                'slug' => self::SLUG,
                'status' => TenantProfile::STATUS_ACTIVE,
            ]);
            $profile->save();

            $moduleRegistry->syncModulesForTenant(
                (int) $tenant->id,
                $nicheCatalog->defaultModuleKeys('nurseries'),
            );

            ChartOfAccountsProvisioner::ensureForUser((int) $tenant->id);

            NurserySetting::query()->updateOrCreate(
                ['user_id' => (int) $tenant->id],
                [
                    'nursery_name' => 'حضانة ميرادا',
                    'contact_email' => self::EMAIL,
                    'city' => 'الرياض',
                    'region' => 'riyadh',
                ],
            );

            app(NurserySubscriptionService::class)->ensureDefaultPlans((int) $tenant->id);

            return $tenant->fresh();
        });

        $tenantId = (int) $tenant->id;

        foreach ([
            PremiumFeatureKeys::NURSERY_PARENT_PORTAL,
            PremiumFeatureKeys::NURSERY_WHATSAPP_AUTOMATION,
            PremiumFeatureKeys::NURSERY_SUBSCRIPTION_FINANCE,
        ] as $featureKey) {
            TenantFeature::query()->firstOrCreate([
                'tenant_id' => $tenantId,
                'feature_key' => $featureKey,
            ]);
        }

        $moduleRegistry->forgetCache($tenantId);
        $featureRegistry->forgetCache($tenantId);

        $this->command?->info('✓ Mirada nursery tenant ready.');
        $this->command?->line("  Tenant user id: {$tenantId}");
        $this->command?->line('  Admin login: '.self::EMAIL.' / '.self::PASSWORD);
        $this->command?->line('  Slug: '.self::SLUG);
    }
}
