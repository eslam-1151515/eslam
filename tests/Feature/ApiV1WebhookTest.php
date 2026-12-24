<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Category;
use App\Models\InboundWebhookLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingGovernorate;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiV1WebhookTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $merchant;
    protected ApiKey $apiKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->tenant = Tenant::create([
            'uuid' => 'tenant-api-test-uuid',
            'name' => 'API Test Store',
            'slug' => 'apitest',
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $this->merchant = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        $this->apiKey = ApiKey::generate($this->tenant->id, 'Main Integration');
    }

    public function test_api_v1_authentication_and_tenant_status_checks(): void
    {
        // 1. Missing API key
        $this->getJson('http://apitest.fastorder.test/api/v1/orders')
            ->assertStatus(401);

        // 2. X-API-Key header works
        $this->withHeaders(['X-API-Key' => $this->apiKey->key])
            ->getJson('http://apitest.fastorder.test/api/v1/governorates')
            ->assertOk()
            ->assertJson(['success' => true]);

        // 3. Revoked API key rejected
        $revoked = ApiKey::generate($this->tenant->id, 'Temp Key');
        $revoked->revoke();

        $this->withHeaders(['Authorization' => 'Bearer ' . $revoked->key])
            ->getJson('http://apitest.fastorder.test/api/v1/orders')
            ->assertStatus(401);

        // 4. Inactive tenant rejected
        $this->tenant->update(['is_active' => false]);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiKey->key])
            ->getJson('http://apitest.fastorder.test/api/v1/orders')
            ->assertStatus(403);
    }

    public function test_api_v1_product_creation_and_update_supports_custom_variants_and_variants_stock(): void
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/products', [
            'name' => 'قميص بمتغيرات مخصصة',
            'description' => 'وصف المنتج التجريبي',
            'price_before' => 600,
            'price_after' => 450,
            'shipping_type' => 'governorate',
            'sizes' => ['L', 'XL'],
            'colors' => ['أسود', 'أبيض'],
            'custom_variants' => [
                ['name' => 'الخامة', 'values' => ['قطن 100%', 'كتان']],
                ['name' => 'العرض', 'values' => ['عادي', 'تغليف هدية']],
            ],
            'variants_stock' => [
                [
                    'size' => 'L',
                    'color' => 'أسود',
                    'options' => ['الخامة' => 'قطن 100%', 'العرض' => 'عادي'],
                    'price' => 450,
                    'qty' => 12,
                ],
                [
                    'size' => 'XL',
                    'color' => 'أبيض',
                    'options' => ['الخامة' => 'كتان', 'العرض' => 'تغليف هدية'],
                    'price' => 520,
                    'qty' => 8,
                ],
            ],
            'price_tiers' => [
                ['min_qty' => 2, 'price' => 850],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'قميص بمتغيرات مخصصة')
            ->assertJsonPath('data.price_after', 450)
            ->assertJsonPath('data.stock', 20);

        $productId = $response->json('data.id');
        $product = Product::withoutGlobalScopes()->findOrFail($productId);

        $this->assertSame($this->tenant->id, $product->tenant_id);
        $this->assertNotNull($product->category_id);
        $this->assertEquals('الخامة', $product->custom_variants[0]['name']);
        $this->assertEquals(['قطن 100%', 'كتان'], $product->custom_variants[0]['values']);
        $this->assertEquals(20, $product->stock);

        // Update with associative custom_variants shorthand
        $updateRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey->key,
        ])->putJson("http://apitest.fastorder.test/api/v1/products/{$productId}", [
            'custom_variants' => [
                'التغليف' => ['هدية فاخرة', 'عادي'],
            ],
        ]);

        $updateRes->assertOk();
        $product->refresh();
        $this->assertEquals([['name' => 'التغليف', 'values' => ['هدية فاخرة', 'عادي']]], $product->custom_variants);
    }

    public function test_api_v1_inbound_order_webhook_with_custom_variants_shipping_and_deduplication(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'ملابس',
            'name_ar' => 'ملابس',
        ]);

        $governorate = ShippingGovernorate::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'القاهرة',
            'price' => 65,
            'is_active' => true,
        ]);

        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'جاكيت شتوي',
            'price' => 800,
            'price_before' => 950,
            'price_after' => 800,
            'stock' => 10,
            'shipping_type' => 'governorate',
            'sizes' => ['L', 'XL'],
            'colors' => ['أسود'],
            'custom_variants' => [
                ['name' => 'البطانة', 'values' => ['فرو', 'عادي']],
            ],
            'variants_stock' => [
                [
                    'size' => 'XL',
                    'color' => 'أسود',
                    'options' => ['البطانة' => 'فرو'],
                    'price' => 850,
                    'qty' => 10,
                ],
            ],
        ]);

        $payload = [
            'customer_name' => 'كريم علي',
            'customer_phone' => '+201012345678',
            'customer_address' => 'مدينة نصر - القاهرة',
            'governorate_id' => $governorate->id,
            'external_order_id' => 'EXT-ORDER-9001',
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                    'selectedSize' => 'XL',
                    'selectedColor' => 'أسود',
                    'options' => [
                        'البطانة' => 'فرو',
                    ],
                ],
            ],
        ];

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.customer_phone', '01012345678')
            ->assertJsonPath('data.governorate', 'القاهرة')
            ->assertJsonPath('data.shipping_cost', 65)
            ->assertJsonPath('data.subtotal', 1700) // 2 * 850
            ->assertJsonPath('data.total', 1765);   // 1700 + 65

        $orderId = $response->json('data.id');
        $order = Order::withoutGlobalScopes()->findOrFail($orderId);

        $this->assertEquals('XL', $order->items[0]['selectedSize']);
        $this->assertEquals('أسود', $order->items[0]['selectedColor']);
        $this->assertEquals(['البطانة' => 'فرو'], $order->items[0]['options']);

        // Variant stock and total stock decremented accurately
        $product->refresh();
        $this->assertEquals(8, $product->stock);
        $this->assertEquals(8, $product->variants_stock[0]['qty']);

        // Stock movement recorded with custom option
        $movement = StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->latest('id')->first();
        $this->assertNotNull($movement);
        $this->assertEquals(2, $movement->quantity);
        $this->assertStringContainsString('البطانة: فرو', $movement->description);

        // Inbound webhook log recorded
        $this->assertDatabaseHas('inbound_webhook_logs', [
            'tenant_id' => $this->tenant->id,
            'order_reference' => $order->reference_number,
            'external_order_id' => 'EXT-ORDER-9001',
            'response_status' => 201,
        ]);

        // Duplicate submission with same external_order_id returns 200 duplicate without second order
        $dupRes = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', $payload);

        $dupRes->assertStatus(200)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('reference_number', $order->reference_number);

        $this->assertEquals(1, Order::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_api_v1_inbound_order_supports_external_product_and_pieces_selections(): void
    {
        $response = $this->withHeaders([
            'X-API-Key' => $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', [
            'name' => 'سارة محمود',
            'phone' => '01122334455',
            'address' => 'سموحة - الإسكندرية',
            'governorate' => 'الإسكندرية',
            'shipping_cost' => 80,
            'items' => [
                [
                    'name' => 'طقم هدايا من صفحة الهبوط',
                    'price' => 500,
                    'qty' => 2,
                    'piecesSelections' => [
                        ['size' => 'M', 'color' => 'وردي', 'options' => ['العطر' => 'عود']],
                        ['size' => 'L', 'color' => 'بيج', 'options' => ['العطر' => 'مسك']],
                    ],
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.subtotal', 1000)
            ->assertJsonPath('data.shipping_cost', 80)
            ->assertJsonPath('data.total', 1080);

        $order = Order::withoutGlobalScopes()->findOrFail($response->json('data.id'));
        $this->assertEquals('ق1: M | ق2: L', $order->items[0]['selectedSize']);
        $this->assertEquals('ق1: وردي | ق2: بيج', $order->items[0]['selectedColor']);
        $this->assertEquals(['العطر' => 'ق1: عود | ق2: مسك'], $order->items[0]['options']);
    }

    public function test_api_v1_tenant_isolation(): void
    {
        $otherTenant = Tenant::create([
            'uuid' => 'other-tenant-uuid',
            'name' => 'Other Store',
            'slug' => 'otherstore',
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $otherCat = Category::create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Other Cat',
        ]);

        $otherProd = Product::create([
            'tenant_id' => $otherTenant->id,
            'category_id' => $otherCat->id,
            'name' => 'Secret Product',
            'price' => 100,
            'price_after' => 100,
            'stock' => 5,
            'shipping_type' => 'free',
        ]);

        // Tenant A cannot fetch Tenant B product or place order using Tenant B product ID
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiKey->key])
            ->getJson("http://apitest.fastorder.test/api/v1/products/{$otherProd->id}")
            ->assertStatus(404);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiKey->key])
            ->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', [
                'customer_name' => 'Test',
                'customer_phone' => '01012345678',
                'customer_address' => 'Address',
                'governorate' => 'القاهرة',
                'items' => [
                    ['product_id' => $otherProd->id, 'qty' => 1],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_api_v1_messenger_bot_payload_decrements_each_code_from_variants_stock(): void
    {
        $category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'حجاب',
            'name_ar' => 'حجاب',
        ]);

        $gov = ShippingGovernorate::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'القاهرة',
            'price' => 60,
            'is_active' => true,
        ]);

        $product = Product::create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $category->id,
            'name' => 'طباقية كابتشينو 3*1',
            'price' => 250,
            'price_before' => 500,
            'price_after' => 250,
            'stock' => 300,
            'shipping_type' => 'governorate',
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 51', 'كود 52', 'كود 53']],
            ],
            'variants_stock' => [
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 51'], 'price' => null, 'qty' => '100'],
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 52'], 'price' => null, 'qty' => '100'],
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 53'], 'price' => null, 'qty' => '100'],
            ],
            'price_tiers' => [
                ['min_qty' => '2', 'price' => '380'],
                ['min_qty' => '3', 'price' => '540'],
            ],
        ]);

        $response = $this->withHeaders([
            'X-API-Key' => $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', [
            'customer_name' => 'عميلة ماسنجر',
            'customer_phone' => '01012345678',
            'customer_address' => 'مدينة نصر',
            'governorate_id' => $gov->id,
            'shipping_cost' => 60,
            'use_store_price' => false,
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 3,
                    'price' => 180,
                    'use_store_price' => false,
                    'piecesSelections' => [
                        ['options' => ['الكود' => 'كود 51']],
                        ['options' => ['الكود' => 'كود 51']],
                        ['options' => ['الكود' => 'كود 52']],
                    ],
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.subtotal', 540)
            ->assertJsonPath('data.shipping_cost', 60)
            ->assertJsonPath('data.total', 600);

        $product->refresh();
        $this->assertEquals(297, $product->stock);
        $this->assertEquals(98, $product->variants_stock[0]['qty']); // كود 51: 100 - 2 = 98
        $this->assertEquals(99, $product->variants_stock[1]['qty']); // كود 52: 100 - 1 = 99
        $this->assertEquals(100, $product->variants_stock[2]['qty']); // كود 53 untouched
    }

    public function test_merchant_can_access_api_keys_and_webhooks_pages(): void
    {
        session(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->merchant)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->get('http://apitest.fastorder.test/admin/api-keys')
            ->assertOk();

        $this->actingAs($this->merchant)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->get('http://apitest.fastorder.test/admin/webhooks')
            ->assertOk();
    }

    public function test_merchant_can_delete_webhook_order_from_dashboard(): void
    {
        $response = $this->withHeaders([
            'X-API-Key' => $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', [
            'name' => 'أحمد علي',
            'phone' => '01099887766',
            'address' => 'مدينة نصر - القاهرة',
            'governorate' => 'القاهرة',
            'shipping_cost' => 50,
            'items' => [
                [
                    'name' => 'منتج اختبار ويب هوك',
                    'price' => 300,
                    'qty' => 1,
                ],
            ],
        ]);

        $response->assertStatus(201);
        $orderId = $response->json('data.id');

        \App\Models\Shipment::create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $orderId,
            'provider' => 'bosta',
            'tracking_number' => 'TRK-DEL-1',
            'status' => 'pending',
        ]);

        $deleteResponse = $this->actingAs($this->merchant)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->delete("http://apitest.fastorder.test/admin/orders/{$orderId}");

        $deleteResponse->assertRedirect(route('orders.index'));
        $deleteResponse->assertSessionHas('success');

        $this->assertDatabaseMissing('orders', ['id' => $orderId]);
        $this->assertDatabaseMissing('shipments', ['order_id' => $orderId]);
    }

    public function test_reference_number_checks_uniqueness_across_all_tenants_and_validation_returns_422(): void
    {
        $otherTenant = Tenant::create([
            'uuid' => 'ref-check-tenant-uuid',
            'name' => 'Ref Check Store',
            'slug' => 'refcheckstore',
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        // Force TenantScope to current tenant while another tenant already holds a reference_number
        session(['tenant_id' => $this->tenant->id]);
        Order::withoutGlobalScopes()->create([
            'tenant_id' => $otherTenant->id,
            'reference_number' => '99999',
            'customer_name' => 'عميل آخر',
            'customer_phone' => '01000000001',
            'customer_address' => 'عنوان',
            'governorate' => 'القاهرة',
            'items' => [['name' => 'منتج', 'price' => 100, 'quantity' => 1]],
            'subtotal' => 100,
            'total' => 100,
            'status' => 'pending',
        ]);

        // Validation error on webhook returns 422, not 500
        $this->withHeaders([
            'X-API-Key' => $this->apiKey->key,
        ])->postJson('http://apitest.fastorder.test/api/v1/webhooks/orders', [
            'name' => 'بدون رقم هاتف',
        ])->assertStatus(422)
          ->assertJsonPath('success', false);
    }

    public function test_api_v1_saudi_messenger_bot_full_payload_currency_phone_codes_and_deduplication(): void
    {
        $saTenant = Tenant::create([
            'uuid' => 'saudi-tenant-api-test-uuid',
            'name' => 'ديجا سعودي',
            'slug' => 'deja-saudi-test',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'enabled_currencies' => ['SAR'],
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $saKey = ApiKey::generate($saTenant->id, 'Saudi Bot');

        $category = Category::create([
            'tenant_id' => $saTenant->id,
            'name' => 'حجاب',
            'name_ar' => 'حجاب',
        ]);

        $product = Product::create([
            'tenant_id' => $saTenant->id,
            'category_id' => $category->id,
            'name' => 'طرحة ( طباقيه ) كابتشوه 3×1 فاخر',
            'price' => 69,
            'price_before' => 75,
            'price_after' => 69,
            'stock' => 300,
            'shipping_type' => 'free',
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 8', 'كود 51', 'كود 85']],
            ],
            'variants_stock' => [
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 8'], 'price' => null, 'qty' => '100'],
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 51'], 'price' => null, 'qty' => '100'],
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 85'], 'price' => null, 'qty' => '100'],
            ],
        ]);

        $payload = [
            'source' => 'messenger_bot',
            'bot_order_id' => 101,
            'external_order_id' => 'messenger_bot_101',
            'page_id' => '1580884948432329',
            'page_name' => 'ديجا سعودي',
            'fb_account_name' => 'حساب عميلة فيسبوك',
            'sender_id' => '123456789',
            'customer_name' => 'سارة العتيبي',
            'customer_phone' => '+966512345678',
            'secondary_phone' => '0599887766',
            'phones' => ['+966512345678', '0599887766'],
            'governorate' => 'جدة',
            'customer_address' => 'حي النرجس، شارع الملك فهد',
            'payment_method' => 'cod',
            'shipping_cost' => 0,
            'use_store_price' => false,
            'notes' => 'ملاحظات الطلب',
            'quantity' => 2,
            'codes' => ['51', '85'],
            'products_price' => 199,
            'shipping_price' => 0,
            'total_price' => 199,
            'is_test' => false,
            'items' => [
                [
                    'product_id' => $product->id,
                    'name' => 'الطبقية كابتشوه 3×1 (2 قطع)',
                    'price' => 99.5,
                    'qty' => 2,
                    'selectedSize' => null,
                    'selectedColor' => null,
                    'options' => ['الكود' => 'ق1: كود 51 | ق2: كود 85'],
                    'piecesSelections' => [
                        ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 51']],
                        ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 85']],
                    ],
                ],
            ],
        ];

        $response = $this->withHeaders([
            'X-API-Key' => $saKey->key,
        ])->postJson('http://deja-saudi-test.fastorder.test/api/v1/webhooks/orders', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'تم تسجيل الطلب بنجاح')
            ->assertJsonPath('data.customer_phone', '0512345678')
            ->assertJsonPath('data.governorate', 'جدة')
            ->assertJsonPath('data.shipping_cost', 0)
            ->assertJsonPath('data.subtotal', 199)
            ->assertJsonPath('data.total', 199)
            ->assertJsonPath('data.currency', 'SAR')
            ->assertJsonPath('data.base_currency', 'SAR')
            ->assertJsonPath('data.ip_country', 'sa');

        $ref = $response->json('reference_number');
        $orderId = $response->json('data.id');
        $this->assertNotEmpty($ref);
        $this->assertSame($ref, $response->json('data.reference_number'));

        $order = Order::withoutGlobalScopes()->findOrFail($orderId);
        $this->assertEquals(['الكود' => 'ق1: كود 51 | ق2: كود 85'], $order->items[0]['options']);
        $this->assertStringContainsString('0599887766', $order->notes);

        $product->refresh();
        $this->assertEquals(298, $product->stock);
        $this->assertEquals(100, $product->variants_stock[0]['qty']); // كود 8 untouched
        $this->assertEquals(99, $product->variants_stock[1]['qty']);  // كود 51 decremented
        $this->assertEquals(99, $product->variants_stock[2]['qty']);  // كود 85 decremented

        // Duplicate submission returns 200 with duplicate flag and same reference number
        $dupResponse = $this->withHeaders([
            'X-API-Key' => $saKey->key,
        ])->postJson('http://deja-saudi-test.fastorder.test/api/v1/webhooks/orders', $payload);

        $dupResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('reference_number', $ref);

        $this->assertEquals(1, Order::withoutGlobalScopes()->where('tenant_id', $saTenant->id)->count());
    }

    public function test_api_v1_saudi_top_level_codes_fallback_and_leading_zero_normalization(): void
    {
        $saTenant = Tenant::create([
            'uuid' => 'saudi-tenant-codes-test-uuid',
            'name' => 'ديجا سعودي أكواد',
            'slug' => 'deja-saudi-codes',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'enabled_currencies' => ['SAR'],
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $saKey = ApiKey::generate($saTenant->id, 'Saudi Codes Bot');

        $category = Category::create([
            'tenant_id' => $saTenant->id,
            'name' => 'حجاب',
            'name_ar' => 'حجاب',
        ]);

        $product = Product::create([
            'tenant_id' => $saTenant->id,
            'category_id' => $category->id,
            'name' => 'طرحة كابتشوه 3×1',
            'price' => 69,
            'price_before' => 75,
            'price_after' => 69,
            'stock' => 200,
            'shipping_type' => 'free',
            'custom_variants' => [
                ['name' => 'الكود', 'values' => ['كود 8', 'كود 51']],
            ],
            'variants_stock' => [
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 8'], 'price' => null, 'qty' => '100'],
                ['size' => null, 'color' => null, 'options' => ['الكود' => 'كود 51'], 'price' => null, 'qty' => '100'],
            ],
        ]);

        $this->withHeaders([
            'X-API-Key' => $saKey->key,
        ])->getJson('http://deja-saudi-codes.fastorder.test/api/v1/store-info')
            ->assertOk()
            ->assertJsonPath('data.currency', 'SAR')
            ->assertJsonPath('data.country_code', 'SA');

        $response = $this->withHeaders([
            'X-API-Key' => $saKey->key,
        ])->postJson('http://deja-saudi-codes.fastorder.test/api/v1/webhooks/orders', [
            'external_order_id' => 'messenger_bot_codes_202',
            'customer_name' => 'نورة القحطاني',
            'customer_phone' => '0512345678',
            'governorate' => 'الرياض',
            'customer_address' => 'حي العليا',
            'shipping_price' => 0,
            'codes' => ['08', '51'],
            'is_test' => true,
            'items' => [
                [
                    'product_id' => $product->id,
                    'name' => 'طرحة كابتشوه 3×1 (2 قطع)',
                    'price' => 65,
                    'qty' => 2,
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.currency', 'SAR')
            ->assertJsonPath('data.shipping_cost', 0)
            ->assertJsonPath('data.total', 130);

        $order = Order::withoutGlobalScopes()->findOrFail($response->json('data.id'));
        $this->assertEquals(['الكود' => 'ق1: كود 8 | ق2: كود 51'], $order->items[0]['options']);
        $this->assertCount(2, $order->items[0]['piecesSelections']);
        $this->assertStringContainsString('[طلب تجريبي - Test]', $order->notes);

        $product->refresh();
        $this->assertEquals(198, $product->stock);
        $this->assertEquals(99, $product->variants_stock[0]['qty']); // كود 8 decremented
        $this->assertEquals(99, $product->variants_stock[1]['qty']); // كود 51 decremented
    }
}
