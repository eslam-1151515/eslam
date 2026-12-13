<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DefaultBannerProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function createMerchant(string $slug): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'متجر البانرات',
            'slug' => $slug,
            'email' => "{$slug}@ordersaif.com",
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'تاجر',
            'email' => "merchant_{$slug}@ordersaif.com",
            'password' => bcrypt('password'),
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        return [$tenant, $user];
    }

    public function test_public_api_banners_falls_back_to_bundled_default_banners_when_storage_file_is_missing()
    {
        Storage::fake('public');

        [$tenant] = $this->createMerchant('banner-fallback');
        // Tenant auto-seeds banners/default_banner_1.jpg & default_banner_2.jpg
        $res = $this->getJson('http://banner-fallback.fastorder.test/public-api/banners');
        $res->assertStatus(200);

        $data = $res->json('data');
        $this->assertNotEmpty($data);
        $this->assertStringContainsString('/images/default_banners/default_banner_1.jpg', $data[0]['image_url']);
        $this->assertStringContainsString('/images/default_banners/default_banner_2.jpg', $data[1]['image_url']);
    }

    public function test_deleting_default_banner_does_not_delete_shared_default_file_while_custom_banner_file_is_deleted()
    {
        Storage::fake('public');
        Storage::disk('public')->put('banners/default_banner_1.jpg', 'default-bytes');
        Storage::disk('public')->put('banners/custom_store_banner.jpg', 'custom-bytes');

        [$tenant, $user] = $this->createMerchant('banner-protect');

        $defaultBanner = Banner::where('tenant_id', $tenant->id)
            ->where('image_path', 'banners/default_banner_1.jpg')
            ->firstOrFail();

        $customBanner = Banner::create([
            'tenant_id' => $tenant->id,
            'title' => 'بانر خاص',
            'image_path' => 'banners/custom_store_banner.jpg',
            'is_active' => true,
            'order' => 3,
        ]);

        // Deleting a merchant's default banner record must NOT erase the shared file for other stores
        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->delete("http://banner-protect.fastorder.test/admin/banners/{$defaultBanner->id}")
            ->assertRedirect();

        Storage::disk('public')->assertExists('banners/default_banner_1.jpg');

        // Deleting via MediaController also must NOT erase the shared default file
        $defaultBanner2 = Banner::where('tenant_id', $tenant->id)
            ->where('image_path', 'banners/default_banner_2.jpg')
            ->firstOrFail();
        Storage::disk('public')->put('banners/default_banner_2.jpg', 'default-bytes-2');

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->delete("http://banner-protect.fastorder.test/admin/media", [
                'path' => 'banners/default_banner_2.jpg',
                'model_type' => 'Banner',
                'model_id' => $defaultBanner2->id,
                'field' => 'image_path',
            ])
            ->assertRedirect();

        Storage::disk('public')->assertExists('banners/default_banner_2.jpg');

        // Deleting a custom uploaded banner MUST delete its file
        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->delete("http://banner-protect.fastorder.test/admin/banners/{$customBanner->id}")
            ->assertRedirect();

        Storage::disk('public')->assertMissing('banners/custom_store_banner.jpg');
    }
}
