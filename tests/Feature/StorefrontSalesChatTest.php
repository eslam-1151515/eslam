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
use App\Models\StorefrontAiMessage;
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

    public function test_arabic_fuzzy_search_and_fallback_returns_products(): void
    {
        $tenant = $this->makeTenant('fuzzy-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طرحة كريب تركي فاخرة',
            'description' => 'خامة ناعمة ومريحة للصيف',
            'price' => 150,
            'price_after' => 150,
            'stock' => 20,
        ]);

        $executor = new StorefrontSalesToolExecutor();

        // 1. بحث بالمثنى "طرحتين" يلاقي "طرحة كريب"
        $dualRes = $executor->execute($tenant, 'search_products', ['query' => 'طرحتين']);
        $this->assertTrue($dualRes['result']['ok']);
        $this->assertGreaterThan(0, $dualRes['result']['count']);
        $this->assertStringContainsString('كريب', $dualRes['result']['products'][0]['name']);

        // 2. بحث بالهاء "طرحه" يلاقي "طرحة كريب"
        $haaRes = $executor->execute($tenant, 'search_products', ['query' => 'طرحه']);
        $this->assertTrue($haaRes['result']['ok']);
        $this->assertGreaterThan(0, $haaRes['result']['count']);
        $this->assertEmpty($haaRes['result']['fallback_used'] ?? false);

        // 3. Fallback ذكي لما الكلمة غير موجودة يرجع أبرز منتجات المتجر
        $fallbackRes = $executor->execute($tenant, 'search_products', ['query' => 'جاكيت جلد شتوي']);
        $this->assertTrue($fallbackRes['result']['ok']);
        $this->assertTrue($fallbackRes['result']['fallback_used'] ?? false);
        $this->assertGreaterThan(0, $fallbackRes['result']['count']);
    }

    public function test_catalog_brief_injected_into_prompt_with_tiers_and_sales_rules(): void
    {
        $tenant = $this->makeTenant('brief-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طرحة شيفون بيزك',
            'price' => 120,
            'price_after' => 120,
            'price_tiers' => [
                ['min_qty' => 2, 'price' => 100],
            ],
            'stock' => 10,
        ]);

        $capturedPrompt = '';
        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->withArgs(function ($systemInstruction) use (&$capturedPrompt) {
                $capturedPrompt = $systemInstruction;

                return true;
            })
            ->andReturn([
                'success' => true,
                'text' => 'أهلاً بيكي يا قمر، دي الطرح المتاحة عندنا!',
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 100,
                'tokens_out' => 30,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 100,
                'error' => null,
            ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $res = $service->handleMessage($tenant, 'v_brief', 'وريني اللي عندك', '1.1.1.1');

        $this->assertTrue($res['ok']);
        $this->assertStringContainsString('طرحة شيفون بيزك', $capturedPrompt);
        $this->assertStringContainsString('2 قطع: 100', $capturedPrompt);
        $this->assertStringContainsString('اعرضي الأول وبعدين اسألي', $capturedPrompt);
        // صمام الأمان أرفق كروت المنتجات تلقائياً حتى لو الـ mock مرجعش أدوات
        $this->assertNotEmpty($res['message']['rich_payload']['products'] ?? []);
    }

    public function test_voice_message_transcribes_and_returns_sales_reply(): void
    {
        $tenant = $this->makeTenant('voice-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طرحة كريب سادة',
            'price' => 110,
            'price_after' => 110,
            'stock' => 15,
        ]);

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('transcribeAudio')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => 'وريني اللي عندك في الطرح',
                'latency_ms' => 250,
                'error' => null,
            ]);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => 'تحت أمرك يا قمر، دي أحلى طرح كريب متوفرة حالياً!',
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 90,
                'tokens_out' => 25,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 180,
                'error' => null,
            ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $fakeAudio = str_repeat('a', 512);
        $res = $service->handleVoiceMessage($tenant, 'v_voice_1', $fakeAudio, 'audio/webm', '2.2.2.2');

        $this->assertTrue($res['ok']);
        $this->assertSame('وريني اللي عندك في الطرح', $res['transcript']);
        $this->assertStringContainsString('طرح كريب', $res['message']['content']);
    }

    public function test_custom_variant_option_key_normalization_fixes_code_mismatch(): void
    {
        $tenant = $this->makeTenant('norm-opt-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'الحجاب',
            'name_ar' => 'الحجاب',
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3×1',
            'price' => 200,
            'price_after' => 200,
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 2', 'كود 3']],
            ],
            'variants_stock' => [
                ['options' => ['الكود' => 'كود 2'], 'qty' => 10],
                ['options' => ['الكود' => 'كود 3'], 'qty' => 8],
            ],
            'stock' => 18,
        ]);

        $executor = new StorefrontSalesToolExecutor();

        // الموديل بعت مفتاح "الأكواد" بدل "الكود"
        $res = $executor->execute($tenant, 'sync_cart_item', [
            'action' => 'add',
            'product_id' => $product->id,
            'qty' => 1,
            'options' => ['الأكواد' => 'كود 2'],
        ]);

        $this->assertTrue($res['result']['ok']);
        $this->assertSame('كود 2', $res['result']['cart_item']['options']['الكود'] ?? null);
    }

    public function test_shown_products_order_persisted_in_ai_history_for_ordinal_reference(): void
    {
        $tenant = $this->makeTenant('history-order-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'الحجاب',
            'name_ar' => 'الحجاب',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3×1',
            'price' => 200,
            'price_after' => 200,
            'stock' => 15,
        ]);

        $capturedContents = [];
        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => 'أهلاً بيكي، دي أبرز المنتجات عندنا.',
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 80,
                'tokens_out' => 20,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 100,
                'error' => null,
            ]);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->withArgs(function ($systemInstruction, $contents) use (&$capturedContents) {
                $capturedContents = $contents;

                return true;
            })
            ->andReturn([
                'success' => true,
                'text' => 'تمام، أول واحدة هي طباقية كابتشوه 3×1 وسعرها 200 جنيه.',
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 120,
                'tokens_out' => 25,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 110,
                'error' => null,
            ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $service->handleMessage($tenant, 'v_ord_1', 'وريني اللي عندك', '3.3.3.3');
        $service->handleMessage($tenant, 'v_ord_1', 'عايزة أول واحدة', '3.3.3.3');

        $historyJoined = json_encode($capturedContents, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('المنتجات الظاهرة للعميل بالترتيب', (string) $historyJoined);
        $this->assertStringContainsString('طباقية كابتشوه 3×1', (string) $historyJoined);
    }

    public function test_sanitize_assistant_text_removes_raw_image_links_and_fixes_fake_domains(): void
    {
        $vertexMock = Mockery::mock(VertexAiService::class);
        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        $dirty = "تمام يا حبيبتي، دي صور لأبرز الأكواد:\n\n"
            . "* صورة كود 2: [Image: https://deja.style/assets/images/61/code-2.webp]\n"
            . "* صورة كود 3: [Image: https://deja.style/assets/images/61/code-3.webp]\n"
            . "ممكن تشوف كل الصور من هنا: https://deja.style/shop/product.html?id=61";

        $cleaned = $service->sanitizeAssistantText($dirty);

        $this->assertStringNotContainsString('[Image:', $cleaned);
        $this->assertStringNotContainsString('code-2.webp', $cleaned);
        $this->assertStringNotContainsString('deja.style', $cleaned);
        $this->assertStringContainsString('/shop/product.html?id=61', $cleaned);
    }

    public function test_get_product_images_returns_product_link_and_does_not_auto_attach_random_products(): void
    {
        $tenant = $this->makeTenant('img-link-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'الحجاب',
            'name_ar' => 'الحجاب',
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3×1',
            'price' => 200,
            'price_after' => 200,
            'image_url' => 'https://example.com/main.jpg',
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 2', 'كود 3', 'كود 4']],
            ],
            'stock' => 15,
        ]);

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => '',
                'function_calls' => [
                    ['name' => 'get_product_images', 'args' => ['product_id' => $product->id]],
                ],
                'raw_parts' => [
                    ['functionCall' => ['name' => 'get_product_images', 'args' => ['product_id' => $product->id]]],
                ],
                'tokens_in' => 90,
                'tokens_out' => 20,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 100,
                'error' => null,
            ]);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => "دي أبرز الصور المتاحة!\n* صورة كود 2: [Image: https://deja.style/assets/images/{$product->id}/code-2.webp]\nشوف كل الأكواد من https://deja.style/shop/product.html?id={$product->id} وقولي الكود هنا.",
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 120,
                'tokens_out' => 30,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 110,
                'error' => null,
            ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $res = $service->handleMessage($tenant, 'v_imgs_1', 'وريني الصور', '4.4.4.4');

        $this->assertTrue($res['ok']);
        $this->assertStringNotContainsString('[Image:', $res['message']['content']);
        $this->assertStringNotContainsString('deja.style', $res['message']['content']);
        $this->assertStringContainsString("/shop/product.html?id={$product->id}", $res['message']['content']);
        $this->assertEmpty($res['message']['rich_payload']['products'] ?? []);
        $this->assertSame("/shop/product.html?id={$product->id}", $res['message']['rich_payload']['product_link']['url'] ?? null);
    }

    public function test_calculate_order_quote_reports_missing_required_variants(): void
    {
        $tenant = $this->makeTenant('quote-var-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'الحجاب',
            'name_ar' => 'الحجاب',
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3×1',
            'price' => 200,
            'price_after' => 200,
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 2', 'كود 3']],
            ],
            'stock' => 10,
        ]);

        $executor = new StorefrontSalesToolExecutor();
        $res = $executor->execute($tenant, 'calculate_order_quote', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
        ]);

        $this->assertTrue($res['result']['ok']);
        $this->assertNotEmpty($res['result']['missing_variants'] ?? []);
        $this->assertContains('الكود', $res['result']['missing_variants'][0]['missing']);
        $this->assertSame("/shop/product.html?id={$product->id}", $res['result']['missing_variants'][0]['product_url']);
        $this->assertStringContainsString('لا تطلبي بيانات العميل', $res['result']['warning'] ?? '');
    }

    public function test_quick_replies_focus_on_offers_bestsellers_and_ordering(): void
    {
        $egTenant = $this->makeTenant('qr-eg-store', 'EGP', 'EG');
        $saTenant = $this->makeTenant('qr-sa-store', 'SAR', 'SA');

        $egReplies = StorefrontSalesDialectResolver::resolve($egTenant)['quick_replies'];
        $saReplies = StorefrontSalesDialectResolver::resolve($saTenant)['quick_replies'];

        $egJoined = implode(' ', $egReplies);
        $saJoined = implode(' ', $saReplies);

        $this->assertStringNotContainsString('الشحن', $egJoined);
        $this->assertStringNotContainsString('الأقسام', $egJoined);
        $this->assertStringContainsString('العروض', $egJoined);
        $this->assertStringContainsString('الأكثر مبيعاً', $egJoined);

        $this->assertStringNotContainsString('الشحن', $saJoined);
        $this->assertStringNotContainsString('الأقسام', $saJoined);
        $this->assertStringContainsString('العروض', $saJoined);
        $this->assertStringContainsString('الأكثر مبيعاً', $saJoined);
    }

    public function test_search_products_only_offers_filters_calculates_discount_and_sorts_desc(): void
    {
        $tenant = $this->makeTenant('offers-sort-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        // منتج بدون خصم (لا يجب أن يظهر)
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'منتج عادي بدون خصم',
            'price' => 200,
            'price_before' => null,
            'price_after' => 200,
            'stock' => 10,
        ]);

        // منتج خصم 20%
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'منتج خصم 20',
            'price' => 250,
            'price_before' => 250,
            'price_after' => 200,
            'stock' => 10,
        ]);

        // منتج خصم 40%
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'منتج خصم 40',
            'price' => 300,
            'price_before' => 300,
            'price_after' => 180,
            'stock' => 10,
        ]);

        $executor = new StorefrontSalesToolExecutor();

        $res = $executor->execute($tenant, 'search_products', [
            'query' => '',
            'only_offers' => true,
        ]);

        $this->assertTrue($res['result']['ok']);
        $products = $res['result']['products'];
        $this->assertCount(2, $products);
        $this->assertSame('منتج خصم 40', $products[0]['name']);
        $this->assertSame(40, $products[0]['discount_percent']);
        $this->assertTrue($products[0]['on_sale']);
        $this->assertSame('منتج خصم 20', $products[1]['name']);
        $this->assertSame(20, $products[1]['discount_percent']);

        // اختبار الكشف التلقائي عند البحث بنص "إيه العروض والخصومات؟"
        $autoRes = $executor->execute($tenant, 'search_products', [
            'query' => 'إيه العروض والخصومات؟',
        ]);
        $this->assertCount(2, $autoRes['result']['products']);
        $this->assertSame(40, $autoRes['result']['products'][0]['discount_percent']);
    }

    public function test_search_products_bestsellers_returns_top_3_by_real_orders_and_ignores_cancelled(): void
    {
        $tenant = $this->makeTenant('best-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        $products = [];
        for ($i = 1; $i <= 5; $i++) {
            $products[$i] = Product::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'category_id' => $cat->id,
                'name' => "منتج رقم {$i}",
                'price' => 200,
                'price_after' => 200,
                'stock' => 50,
            ]);
        }

        // طلب مؤكد: منتج 3 باع 12 قطعة، منتج 1 باع 7 قطع، منتج 5 باع 4 قطع، منتج 2 باع قطعة واحدة
        Order::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'BEST-1001',
            'customer_name' => 'عميلة اختبار',
            'customer_phone' => '01011112222',
            'customer_address' => 'القاهرة - مدينة نصر',
            'governorate' => 'القاهرة',
            'subtotal' => 4800,
            'shipping_cost' => 50,
            'total' => 4850,
            'status' => 'confirmed',
            'payment_method' => 'cod',
            'items' => [
                ['id' => $products[3]->id, 'name' => 'منتج رقم 3', 'quantity' => 12, 'price' => 200],
                ['id' => $products[1]->id, 'name' => 'منتج رقم 1', 'quantity' => 7, 'price' => 200],
                ['id' => $products[5]->id, 'name' => 'منتج رقم 5', 'quantity' => 4, 'price' => 200],
                ['id' => $products[2]->id, 'name' => 'منتج رقم 2', 'quantity' => 1, 'price' => 200],
            ],
        ]);

        // طلب ملغي على منتج 4 بكمية ضخمة (يجب تجاهله تماماً)
        Order::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'BEST-1002',
            'customer_name' => 'طلب ملغي',
            'customer_phone' => '01033334444',
            'customer_address' => 'الجيزة',
            'governorate' => 'الجيزة',
            'subtotal' => 10000,
            'shipping_cost' => 50,
            'total' => 10050,
            'status' => 'cancelled',
            'payment_method' => 'cod',
            'items' => [
                ['id' => $products[4]->id, 'name' => 'منتج رقم 4', 'quantity' => 50, 'price' => 200],
            ],
        ]);

        $executor = new StorefrontSalesToolExecutor();

        $res = $executor->execute($tenant, 'search_products', [
            'sort_by' => 'bestsellers',
            'limit' => 8,
        ]);

        $this->assertTrue($res['result']['ok']);
        $this->assertTrue($res['result']['bestsellers_mode']);
        $this->assertSame('real_orders', $res['result']['bestseller_source']);
        $this->assertCount(3, $res['result']['products']);
        $this->assertSame($products[3]->id, $res['result']['products'][0]['id']);
        $this->assertSame(1, $res['result']['products'][0]['bestseller_rank']);
        $this->assertTrue($res['result']['products'][0]['is_bestseller']);
        $this->assertSame(12, $res['result']['products'][0]['sold_units']);
        $this->assertSame($products[1]->id, $res['result']['products'][1]['id']);
        $this->assertSame($products[5]->id, $res['result']['products'][2]['id']);

        // اختبار الكشف التلقائي عند كتابة زر "✨ الأكثر مبيعاً عندكم"
        $autoRes = $executor->execute($tenant, 'search_products', [
            'query' => '✨ الأكثر مبيعاً عندكم',
        ]);
        $this->assertCount(3, $autoRes['result']['products']);
        $this->assertSame($products[3]->id, $autoRes['result']['products'][0]['id']);
    }

    public function test_persona_stays_same_on_reset_within_two_hours_and_rotates_after_timeout(): void
    {
        $tenant = $this->makeTenant('persona-sticky-store', 'EGP', 'EG');
        $vertexMock = Mockery::mock(VertexAiService::class);
        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        $first = $service->getInitState($tenant, 'v_sticky_1', '5.5.5.5');
        $firstPersona = $first['persona_name'];
        $firstAvatar = $first['persona_avatar'];

        // إنشاء محادثة فعلية عند أول تفاعل حتى نتحقق من قاعدة الساعتين على قاعدة البيانات
        $conv = $service->getOrCreateConversation($tenant, 'v_sticky_1', '5.5.5.5');
        $this->assertSame($firstPersona, $conv->persona_name);

        // إعادة تعيين المحادثة خلال أقل من ساعتين -> تثبيت نفس الشخصية والأفاتار
        $resetSoon = $service->startNewConversation($tenant, 'v_sticky_1', '5.5.5.5');
        $this->assertSame($firstPersona, $resetSoon['persona_name']);
        $this->assertSame($firstAvatar, $resetSoon['persona_avatar']);

        // بعد مرور أكثر من ساعتين -> يسمح بتغيير الشخصية
        StorefrontAiConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('visitor_token', 'v_sticky_1')
            ->update([
                'last_message_at' => now()->subHours(3),
                'updated_at' => now()->subHours(3),
                'created_at' => now()->subHours(3),
            ]);

        $resetLater = $service->startNewConversation($tenant, 'v_sticky_1', '5.5.5.5');
        $this->assertNotSame($firstPersona, $resetLater['persona_name']);
    }

    public function test_order_intent_without_product_pitches_single_hero_product(): void
    {
        $tenant = $this->makeTenant('hero-pitch-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3×1',
            'price' => 350,
            'price_before' => 350,
            'price_after' => 200,
            'price_tiers' => [
                ['min_qty' => 3, 'price' => 170],
                ['min_qty' => 4, 'price' => 150],
            ],
            'stock' => 20,
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'منتج تاني',
            'price' => 180,
            'price_after' => 180,
            'stock' => 15,
        ]);

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')
            ->once()
            ->andReturn([
                'success' => true,
                'text' => 'يا قمر ده أكتر منتج مطلوب عندنا، إيه رأيك تاخدي 3 قطع عشان توفري أكتر؟ ولو عايزة منتج تاني غيره قوليلي!',
                'function_calls' => [],
                'raw_parts' => [],
                'tokens_in' => 90,
                'tokens_out' => 30,
                'model_used' => 'gemini-2.5-flash',
                'latency_ms' => 120,
                'error' => null,
            ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $res = $service->handleMessage($tenant, 'v_order_pitch', '🛍️ عايزة أعمل أوردر', '6.6.6.6', []);

        $this->assertTrue($res['ok']);
        $products = $res['message']['rich_payload']['products'] ?? [];
        $this->assertCount(1, $products);
        $this->assertTrue($products[0]['is_bestseller'] ?? false);
        $this->assertNotEmpty($products[0]['price_tiers'] ?? []);
    }

    public function test_init_state_does_not_create_empty_conversation_rows(): void
    {
        $tenant = $this->makeTenant('lazy-init-store', 'EGP', 'EG');
        $vertexMock = Mockery::mock(VertexAiService::class);
        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());

        $countBefore = StorefrontAiConversation::where('tenant_id', $tenant->id)->count();
        $state1 = $service->getInitState($tenant, 'v_lazy_1', '7.7.7.7');
        $state2 = $service->getInitState($tenant, 'v_lazy_1', '7.7.7.7');

        $this->assertTrue($state1['enabled']);
        $this->assertSame($state1['persona_name'], $state2['persona_name']);
        $this->assertSame($countBefore, StorefrontAiConversation::where('tenant_id', $tenant->id)->count());
    }

    public function test_ai_failure_rolls_back_user_message_does_not_attach_products_and_returns_whatsapp_fallback(): void
    {
        $tenant = $this->makeTenant('fail-wa-store', 'EGP', 'EG');
        Setting::set('whatsapp', '01099887766', 'general', $tenant->id);
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طرحة تجريبية',
            'price' => 200,
            'price_after' => 200,
            'stock' => 10,
        ]);

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')->once()->andReturn([
            'success' => false,
            'text' => '',
            'function_calls' => [],
            'raw_parts' => [],
            'tokens_in' => null,
            'tokens_out' => null,
            'model_used' => 'gemini-2.5-flash',
            'latency_ms' => 500,
            'error' => 'Vertex AI HTTP 403: billing disabled',
            'fatal' => true,
            'error_code' => 'billing_disabled',
        ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $res = $service->handleMessage($tenant, 'v_fail_1', 'بكام الطرحة؟', '8.8.8.9');

        $this->assertTrue($res['ok']);
        $this->assertTrue($res['ai_failed'] ?? false);
        $this->assertSame('billing_disabled', $res['error_code'] ?? null);
        $this->assertEmpty($res['message']['rich_payload']['products'] ?? []);
        $this->assertStringContainsString('wa.me/201099887766', $res['message']['rich_payload']['whatsapp_fallback']['url'] ?? '');

        $conv = StorefrontAiConversation::where('tenant_id', $tenant->id)->where('visitor_token', 'v_fail_1')->first();
        $this->assertNotNull($conv);
        $this->assertSame(0, (int) $conv->message_count);
        $this->assertSame(0, $conv->messages()->count());
    }

    public function test_big_size_search_synonyms_match_3x_4x_5x_products(): void
    {
        $tenant = $this->makeTenant('bigsize-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'ملابس شبابي',
            'name_ar' => 'ملابس شبابي',
        ]);

        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'تراك رياضي مريح',
            'price' => 650,
            'price_after' => 650,
            'sizes' => ['3X', '4X', '5X'],
            'stock' => 20,
        ]);

        $executor = new StorefrontSalesToolExecutor();

        $res1 = $executor->execute($tenant, 'search_products', ['query' => 'اي الموجود مقاسات كبيرة']);
        $this->assertTrue($res1['result']['ok']);
        $this->assertEmpty($res1['result']['fallback_used'] ?? false);
        $this->assertCount(1, $res1['result']['products']);

        $res2 = $executor->execute($tenant, 'search_products', ['query' => '4xl']);
        $this->assertTrue($res2['result']['ok']);
        $this->assertEmpty($res2['result']['fallback_used'] ?? false);
        $this->assertCount(1, $res2['result']['products']);
    }

    public function test_coupon_question_does_not_auto_attach_random_products(): void
    {
        $tenant = $this->makeTenant('coupon-q-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'ملابس',
            'name_ar' => 'ملابس',
        ]);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'جاكيت شتوي',
            'price' => 500,
            'price_after' => 500,
            'stock' => 10,
        ]);

        $vertexMock = Mockery::mock(VertexAiService::class);
        $vertexMock->shouldReceive('generateContent')->once()->andReturn([
            'success' => true,
            'text' => 'لو معاك كود خصم ابعته وهنطبقه فوراً!',
            'function_calls' => [],
            'raw_parts' => [],
            'tokens_in' => 80,
            'tokens_out' => 20,
            'model_used' => 'gemini-2.5-flash',
            'latency_ms' => 100,
            'error' => null,
        ]);

        $service = new StorefrontSalesAiService($vertexMock, new StorefrontSalesToolExecutor());
        $res = $service->handleMessage($tenant, 'v_coupon_1', 'فين كود الخصم', '9.9.9.1');

        $this->assertTrue($res['ok']);
        $this->assertEmpty($res['message']['rich_payload']['products'] ?? []);
    }

    public function test_super_admin_sales_chat_paginates_and_breaks_down_by_store(): void
    {
        $admin = User::factory()->create([
            'tenant_id' => null,
            'user_type' => 'super_admin',
            'is_active' => true,
            'email' => 'sa-sales-chat-page@ordersaif.test',
        ]);

        $tenantA = $this->makeTenant('deja-stats', 'EGP', 'EG');
        $tenantB = $this->makeTenant('vestora-stats', 'EGP', 'EG');

        // 22 محادثة لمتجر A (للتأكد من التقسيم 20 في الصفحة الأولى)
        for ($i = 1; $i <= 22; $i++) {
            $conv = StorefrontAiConversation::create([
                'tenant_id' => $tenantA->id,
                'visitor_token' => "v_a_{$i}",
                'persona_name' => 'سارة',
                'dialect' => 'eg',
                'currency' => 'EGP',
                'message_count' => 1,
                'last_message_at' => now()->subMinutes($i),
            ]);
            StorefrontAiMessage::create([
                'conversation_id' => $conv->id,
                'tenant_id' => $tenantA->id,
                'role' => 'user',
                'content' => "رسالة {$i}",
            ]);
            StorefrontAiMessage::create([
                'conversation_id' => $conv->id,
                'tenant_id' => $tenantA->id,
                'role' => 'assistant',
                'content' => "رد {$i}",
            ]);
        }

        // محادثة واحدة لمتجر B فيها 4 رسائل (2 عميل + 2 رد)
        $convB = StorefrontAiConversation::create([
            'tenant_id' => $tenantB->id,
            'visitor_token' => 'v_b_1',
            'persona_name' => 'زينب',
            'dialect' => 'eg',
            'currency' => 'EGP',
            'message_count' => 2,
            'last_message_at' => now(),
        ]);
        for ($m = 1; $m <= 2; $m++) {
            StorefrontAiMessage::create([
                'conversation_id' => $convB->id,
                'tenant_id' => $tenantB->id,
                'role' => 'user',
                'content' => "سؤال {$m}",
            ]);
            StorefrontAiMessage::create([
                'conversation_id' => $convB->id,
                'tenant_id' => $tenantB->id,
                'role' => 'assistant',
                'content' => "جواب {$m}",
            ]);
        }

        $host = parse_url((string) config('app.url', 'http://app.ordersaif.test'), PHP_URL_HOST) ?: 'app.ordersaif.test';
        $host = str_starts_with($host, 'app.') ? $host : "app.{$host}";

        $res = $this->actingAs($admin)
            ->get("http://{$host}/sales-chat");

        $res->assertOk();
        $res->assertInertia(fn ($page) => $page
            ->component('SuperAdmin/SalesChat/Index')
            ->has('conversations.data', 20)
            ->where('conversations.total', 23)
            ->where('conversations.last_page', 2)
            ->has('storeBreakdown', 2)
            ->where('storeBreakdown.0.tenant_id', $tenantA->id)
            ->where('storeBreakdown.0.chats_count', 22)
            ->where('storeBreakdown.0.total_messages', 44)
            ->where('storeBreakdown.0.customer_messages', 22)
            ->where('storeBreakdown.1.tenant_id', $tenantB->id)
            ->where('storeBreakdown.1.chats_count', 1)
            ->where('storeBreakdown.1.total_messages', 4)
        );

        // فلترة حسب متجر B فقط
        $filtered = $this->actingAs($admin)
            ->get("http://{$host}/sales-chat?tenant_id={$tenantB->id}");

        $filtered->assertOk();
        $filtered->assertInertia(fn ($page) => $page
            ->has('conversations.data', 1)
            ->where('conversations.total', 1)
            ->where('conversations.data.0.tenant_id', $tenantB->id)
            ->where('conversations.data.0.total_messages_count', 4)
        );
    }

    public function test_get_product_images_supports_comma_separated_codes_with_word_boundary(): void
    {
        $tenant = $this->makeTenant('multi-code-img-store', 'EGP', 'EG');
        $cat = Category::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'name' => 'طرح',
            'name_ar' => 'طرح',
        ]);
        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'name' => 'طباقية كابتشوه 3*1',
            'price' => 200,
            'price_after' => 200,
            'stock' => 50,
            'image_url' => 'https://example.com/main.webp',
        ]);

        foreach (['كود 6', 'كود 7', 'كود 70', 'كود 91', 'كود 97'] as $label) {
            $num = trim(str_replace('كود ', '', $label));
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => "https://example.com/code-{$num}.webp",
                'variant_label' => $label,
            ]);
        }

        $executor = new StorefrontSalesToolExecutor();

        $res = $executor->execute($tenant, 'get_product_images', [
            'product_id' => $product->id,
            'variant_query' => '97, 6, 91, 7',
        ]);

        $this->assertTrue($res['result']['ok']);
        $this->assertTrue($res['result']['exact_variant_match']);
        $labels = array_column($res['ui']['images'], 'label');
        $this->assertSame(['كود 97', 'كود 6', 'كود 91', 'كود 7'], $labels);
        $this->assertNotContains('كود 70', $labels);
    }
}
