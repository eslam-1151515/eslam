<?php

namespace Tests\Feature;

use App\Models\BlacklistRecord;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\ShippingGovernorate;
use App\Models\StorefrontAiConversation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\StorefrontSalesAiService;
use App\Services\Ai\StorefrontSalesDialectResolver;
use App\Services\Ai\StorefrontSalesToolExecutor;
use App\Services\Ai\VertexAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class StorefrontSalesChatTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(string $slug, string $currency = 'EGP', string $country = 'EG'): Tenant
    {
        $owner = User::factory()->create([
            'user_type' => 'merchant',
            'email' => "owner_{$slug}@test.local",
        ]);

        $tenant = Tenant::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => "متجر {$slug}",
            'slug' => $slug,
            'owner_id' => $owner->id,
            'country_code' => $country,
            'base_currency' => $currency,
            'is_active' => true,
        ]);

        $owner->update(['tenant_id' => $tenant->id]);

        return $tenant;
    }

    public function test_dialect_strictly_follows_store_base_currency(): void
    {
        $egTenant = $this->makeTenant('eg-store', 'EGP', 'EG');
        $saTenant = $this->makeTenant('sa-store', 'SAR', 'SA');

        $egMeta = StorefrontSalesDialectResolver::resolve($egTenant);
        $saMeta = StorefrontSalesDialectResolver::resolve($saTenant);

        $this->assertSame('eg', $egMeta['dialect']);
        $this->assertSame('EGP', $egMeta['currency']);
        $this->assertSame('sa', $saMeta['dialect']);
        $this->assertSame('SAR', $saMeta['currency']);
    }

    public function test_persona_name_rotates_from_defaults_and_persists_per_visitor(): void
    {
        $tenant = $this->makeTenant('persona-store', 'SAR', 'SA');
        $vertexMock = Mockery::mock(VertexAiService::class);
        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        $first = $service->getInitState($tenant, 'visitor_abc_123', '1.2.3.4');
        $second = $service->getInitState($tenant, 'visitor_abc_123', '1.2.3.4');

        $this->assertTrue($first['enabled']);
        $this->assertSame('sa', $first['dialect']);
        $this->assertContains($first['persona_name'], ['سارة', 'سعاد', 'زينب']);
        $this->assertSame($first['persona_name'], $second['persona_name']);
        $this->assertSame($first['persona_avatar'], $second['persona_avatar']);
    }

    public function test_spam_guard_blocks_junk_and_repeated_and_blacklisted_without_calling_ai(): void
    {
        $tenant = $this->makeTenant('spam-store', 'EGP', 'EG');
        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldNotReceive('generateContent');

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        // 1. حروف مكررة عشوائية
        $junk = $service->handleMessage($tenant, 'vis_1', 'aaaaaaaaaaaa', '10.0.0.1');
        $this->assertFalse($junk['ok']);
        $this->assertSame(429, $junk['status']);

        // 2. رموز فقط
        $symbols = $service->handleMessage($tenant, 'vis_1', '?????!!!!', '10.0.0.1');
        $this->assertFalse($symbols['ok']);
        $this->assertSame(429, $symbols['status']);

        // 3. IP محظور في BlacklistRecord
        BlacklistRecord::create([
            'tenant_id' => $tenant->id,
            'type' => 'ip',
            'value' => '9.9.9.9',
            'reason' => 'سبام',
        ]);
        $blocked = $service->handleMessage($tenant, 'vis_2', 'عايزة أشوف الطرح', '9.9.9.9');
        $this->assertFalse($blocked['ok']);
        $this->assertSame(403, $blocked['status']);
    }

    public function test_product_search_images_quote_and_create_order_flow(): void
    {
        $tenant = $this->makeTenant('deja-test', 'SAR', 'SA');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طرحة كابتشينو 3×1',
            'description' => 'طرحة قطن تركي ناعم',
            'price' => 100,
            'price_after' => 100,
            'price_tiers' => [
                ['min_qty' => 2, 'price' => 90],
                ['min_qty' => 3, 'price' => 80],
            ],
            'shipping_type' => 'paid',
            'custom_variants' => [
                ['name' => 'الأكواد', 'values' => ['كود 21', 'كود 26']],
            ],
            'variants_stock' => [
                ['options' => ['الأكواد' => 'كود 21'], 'qty' => 10],
                ['options' => ['الأكواد' => 'كود 26'], 'qty' => 5],
            ],
            'stock' => 15,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/code21.jpg',
            'variant_label' => 'كود 21',
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/code26.jpg',
            'variant_label' => 'كود 26',
        ]);

        $gov = ShippingGovernorate::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->first();

        Coupon::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'code' => 'SAVE10',
            'type' => 'fixed',
            'value' => 10,
            'is_active' => true,
        ]);

        $executor = new StorefrontSalesToolExecutor();

        // 1. صور كود 21 بالظبط
        $imgRes = $executor->execute($tenant, 'get_product_images', [
            'product_id' => $product->id,
            'variant_query' => 'كود 21',
        ]);
        $this->assertTrue($imgRes['result']['ok']);
        $this->assertTrue($imgRes['result']['exact_variant_match']);
        $this->assertCount(1, $imgRes['ui']['images']);
        $this->assertSame('كود 21', $imgRes['ui']['images'][0]['label']);

        // 2. حساب الفاتورة بشريحة 2 قطعة + كوبون + شحن
        $quoteRes = $executor->execute($tenant, 'calculate_order_quote', [
            'items' => [
                ['product_id' => $product->id, 'qty' => 2, 'options' => ['الأكواد' => 'كود 21']],
            ],
            'governorate' => $gov->name,
            'coupon_code' => 'SAVE10',
        ]);
        $this->assertTrue($quoteRes['result']['ok']);
        $quote = $quoteRes['result']['quote'];
        $this->assertSame(180, $quote['subtotal']); // 2 * 90
        $this->assertSame(10, $quote['discount']);
        $this->assertSame((int) round((float) $gov->price), $quote['shipping_cost']);
        $this->assertSame(170 + (int) round((float) $gov->price), $quote['total']);

        // 3. رفض تنفيذ الأوردر بدون تأكيد سعر الشحن
        $noConfirm = $executor->execute($tenant, 'create_order', [
            'customer_name' => 'نورة',
            'customer_phone' => '0512345678',
            'customer_address' => 'حي العليا شارع التحلية',
            'governorate' => $gov->name,
            'shipping_confirmed_by_customer' => false,
            'items' => [['product_id' => $product->id, 'qty' => 1, 'options' => ['الأكواد' => 'كود 21']]],
        ]);
        $this->assertFalse($noConfirm['result']['ok']);

        // 4. رفض رقم جوال سعودي غلط
        $badPhone = $executor->execute($tenant, 'create_order', [
            'customer_name' => 'نورة',
            'customer_phone' => '01012345678',
            'customer_address' => 'حي العليا شارع التحلية',
            'governorate' => $gov->name,
            'shipping_confirmed_by_customer' => true,
            'items' => [['product_id' => $product->id, 'qty' => 1, 'options' => ['الأكواد' => 'كود 21']]],
        ]);
        $this->assertFalse($badPhone['result']['ok']);

        // 5. تنفيذ الأوردر بنجاح وخصم مخزون كود 21
        $okOrder = $executor->execute($tenant, 'create_order', [
            'customer_name' => 'نورة العتيبي',
            'customer_phone' => '966559876543',
            'customer_address' => 'حي النرجس، شارع الملك سلمان، مبنى 12',
            'governorate' => $gov->name,
            'coupon_code' => 'SAVE10',
            'shipping_confirmed_by_customer' => true,
            'items' => [['product_id' => $product->id, 'qty' => 2, 'options' => ['الأكواد' => 'كود 21']]],
        ], ['ip' => '5.5.5.5', 'persona_name' => 'سارة']);

        $this->assertTrue($okOrder['result']['ok']);
        $this->assertNotEmpty($okOrder['result']['reference_number']);
        $this->assertSame('0559876543', $okOrder['result']['customer_phone']);

        $createdOrder = Order::withoutGlobalScopes()->where('reference_number', $okOrder['result']['reference_number'])->first();
        $this->assertNotNull($createdOrder);
        $this->assertStringContainsString('[طلب عبر الشات الذكي - سارة]', (string) $createdOrder->notes);

        // 6. تتبع الطلب
        $track = $executor->execute($tenant, 'track_order', [
            'reference_number' => $createdOrder->reference_number,
            'customer_phone' => '6543',
        ]);
        $this->assertTrue($track['result']['ok']);
        $this->assertSame('pending', $track['result']['status']);

        // 7. التحقق من خصم مخزون كود 21
        $product->refresh();
        $row21 = collect($product->variants_stock)->first(fn ($r) => ($r['options']['الأكواد'] ?? null) === 'كود 21');
        $this->assertSame(8, (int) ($row21['qty'] ?? -1));
    }

    public function test_tenant_isolation_prevents_accessing_other_store_products(): void
    {
        $tenantA = $this->makeTenant('store-a', 'EGP', 'EG');
        $tenantB = $this->makeTenant('store-b', 'EGP', 'EG');

        $catB = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'name' => 'قسم ب',
            'name_ar' => 'قسم ب',
        ]);

        $productB = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenantB->id,
            'category_id' => $catB->id,
            'name' => 'منتج سري لمتجر ب',
            'price' => 200,
            'price_after' => 200,
            'stock' => 5,
        ]);

        $executor = new StorefrontSalesToolExecutor();
        $res = $executor->execute($tenantA, 'get_product_details', ['product_id' => $productB->id]);
        $this->assertFalse($res['result']['ok']);
    }

    public function test_rate_limit_per_minute_stops_spammer(): void
    {
        $tenant = $this->makeTenant('rate-store', 'EGP', 'EG');
        Setting::setGlobal('sales_chat_limit_per_minute', '2', 'sales_chat');

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')->twice()->andReturn([
            'success' => true,
            'text' => 'أهلاً بيكي يا قمر، تحت أمرك!',
            'function_calls' => [],
            'raw_parts' => [],
            'tokens_in' => 50,
            'tokens_out' => 20,
            'model_used' => 'gemini-2.5-flash',
            'latency_ms' => 120,
            'error' => null,
        ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        $r1 = $service->handleMessage($tenant, 'v_rate', 'إيه العروض؟', '8.8.8.8');
        $r2 = $service->handleMessage($tenant, 'v_rate', 'عايزة أشوف الأقسام', '8.8.8.8');
        $r3 = $service->handleMessage($tenant, 'v_rate', 'عندكم شحن؟', '8.8.8.8');

        $this->assertTrue($r1['ok']);
        $this->assertTrue($r2['ok']);
        $this->assertFalse($r3['ok']);
        $this->assertSame(429, $r3['status']);
    }
}
