<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\ShippingGateway;
use App\Models\ShippingGovernorate;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Services\CurrencyService;
use App\Services\MoyasarService;
use App\Services\Shipping\AramexKsaService;
use App\Services\Shipping\RedboxService;
use App\Services\Shipping\SmsaService;
use App\Services\TabbyService;
use App\Services\TamaraService;
use App\Services\TapPaymentService;
use App\Services\ZatcaQrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaudiMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected CurrencyService $currencyService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->currencyService = app(CurrencyService::class);
    }

    public function test_currency_conversion_and_rounding_rules(): void
    {
        // USD keeps 2 decimal places
        $this->assertSame(1.98, $this->currencyService->roundAmount(1.984, 'USD'));
        $this->assertSame(1.99, $this->currencyService->roundAmount(1.986, 'USD'));
        $this->assertSame(1.98, $this->currencyService->convert(99, 'EGP', 'USD'));
        $this->assertSame(2.0, $this->currencyService->convert(100, 'EGP', 'USD'));

        // SAR & EGP round to nearest whole integer
        $this->assertSame(39, $this->currencyService->roundAmount(39.375, 'SAR'));
        $this->assertSame(40, $this->currencyService->roundAmount(39.6, 'SAR'));
        $this->assertSame(500, $this->currencyService->roundAmount(499.7, 'EGP'));

        // 10.5 USD -> 39.375 SAR -> rounded to 39
        $this->assertSame(39.0, $this->currencyService->convert(10.5, 'USD', 'SAR'));
        // 10 USD -> 500 EGP
        $this->assertSame(500.0, $this->currencyService->convert(10, 'USD', 'EGP'));

        // Formatting checks
        $this->assertSame('$19.99', $this->currencyService->format(19.99, 'USD'));
        $this->assertSame('$20', $this->currencyService->format(20.00, 'USD'));
        $this->assertSame('150 ر.س', $this->currencyService->format(150.4, 'SAR'));
        $this->assertSame('250 ج.م', $this->currencyService->format(250.2, 'EGP'));

        // Tenant custom exchange rate override
        $tenant = new Tenant([
            'base_currency' => 'SAR',
            'exchange_rates' => ['SAR' => 4.0, 'EGP' => 48.0],
        ]);
        $this->assertSame(25.0, $this->currencyService->convert(100, 'SAR', 'USD', $tenant));
        $this->assertSame(1200.0, $this->currencyService->convert(100, 'SAR', 'EGP', $tenant));
    }

    public function test_product_custom_currency_prices_and_fallback_conversion(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Saudi Fashion',
            'slug' => 'saudi-fashion',
            'email' => 'owner@saudifashion.test',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'USD',
            'is_active' => true,
        ]);

        $categoryId = Category::where('tenant_id', $tenant->id)->value('id');

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $categoryId,
            'name' => 'Thobe Classic',
            'slug' => 'thobe-classic',
            'price' => 150,
            'price_before' => 200,
            'price_after' => 150,
            'currency_prices' => [
                'USD' => ['price' => 44.99, 'price_before' => 59.99],
                'EGP' => 1950,
            ],
            'stock' => 20,
            'is_active' => true,
        ]);

        // Custom prices take precedence
        $this->assertSame(44.99, $product->getPriceInCurrency('USD', $tenant, 'price'));
        $this->assertSame(59.99, $product->getPriceInCurrency('USD', $tenant, 'price_before'));
        $this->assertSame(1950.0, $product->getPriceInCurrency('EGP', $tenant, 'price'));

        // Base currency returns base price
        $this->assertSame(150.0, $product->getPriceInCurrency('SAR', $tenant, 'price'));

        // Product without custom currency_prices falls back to CurrencyService conversion
        $autoProduct = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $categoryId,
            'name' => 'Shemagh',
            'slug' => 'shemagh',
            'price' => 75,
            'stock' => 15,
            'is_active' => true,
        ]);

        // 75 SAR / 3.75 = 20 USD
        $this->assertSame(20.0, $autoProduct->getPriceInCurrency('USD', $tenant, 'price'));
    }

    public function test_saudi_merchant_registration_seeds_13_regions_and_sets_sar_and_usd_wallet(): void
    {
        SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 200,
            'price_yearly' => 2000,
            'is_active' => true,
        ]);

        $response = $this->post('http://fastorder.test/register', [
            'name' => 'سعود العتيبي',
            'country_code' => 'SA',
            'phone' => '+966501234567',
            'store_name' => 'متجر نجد',
            'slug' => 'najd-store',
            'activity' => 'ملابس',
            'email' => 'saud@najdstore.sa',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        $tenant = Tenant::where('slug', 'najd-store')->first();
        $this->assertNotNull($tenant);
        $this->assertSame('SA', $tenant->country_code);
        $this->assertSame('SAR', $tenant->base_currency);
        $this->assertSame('USD', $tenant->wallet_currency);

        $regions = ShippingGovernorate::where('tenant_id', $tenant->id)->get();
        $this->assertCount(13, $regions);
        $this->assertTrue($regions->contains('name', 'الرياض'));
        $this->assertTrue($regions->contains('name', 'مكة المكرمة'));
    }

    public function test_vat_15_percent_calculation_and_zatca_tlv_base64_qr(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'متجر الرياض للتقنية',
            'slug' => 'riyadh-tech',
            'email' => 'info@riyadhtech.sa',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'USD',
            'enabled_currencies' => ['SAR', 'USD', 'EGP'],
            'vat_enabled' => true,
            'vat_rate' => 15.00,
            'vat_number' => '310123456700003',
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $categoryId = Category::where('tenant_id', $tenant->id)->value('id');

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $categoryId,
            'name' => 'سماعة لاسلكية',
            'slug' => 'wireless-headset',
            'price' => 200,
            'shipping_type' => 'paid',
            'stock' => 50,
            'is_active' => true,
        ]);

        $riyadh = ShippingGovernorate::where('tenant_id', $tenant->id)
            ->where('name', 'الرياض')
            ->firstOrFail();

        $response = $this->postJson('http://riyadh-tech.fastorder.test/checkout', [
            'customer_name' => 'خالد الدوسري',
            'customer_phone' => '0551234567',
            'customer_address' => 'حي العليا، الرياض',
            'governorate_id' => $riyadh->id,
            'payment_method' => 'cod',
            'currency' => 'SAR',
            'items' => [
                [
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => 200,
                    'qty' => 1,
                ],
            ],
        ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $order = Order::where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame('SAR', $order->currency);
        $this->assertSame('SAR', $order->base_currency);
        $this->assertEquals(200.0, (float) $order->subtotal);
        $this->assertEquals(15.0, (float) $order->vat_rate);
        $this->assertEquals(30.0, (float) $order->vat_amount); // 15% of 200
        $expectedTotal = 200.0 + 30.0 + (float) $riyadh->price;
        $this->assertEquals($expectedTotal, (float) $order->total);

        // Verify ZATCA Phase 1 TLV Base64 QR generation and decoding
        $zatca = app(ZatcaQrService::class);
        $qrBase64 = $zatca->generateForOrder($order, $tenant);
        $this->assertNotEmpty($qrBase64);

        $decoded = $zatca->decode($qrBase64);
        $this->assertSame('متجر الرياض للتقنية', $decoded[1]);
        $this->assertSame('310123456700003', $decoded[2]);
        $this->assertNotEmpty($decoded[3]);
        $this->assertSame(number_format($expectedTotal, 2, '.', ''), $decoded[4]);
        $this->assertSame('30.00', $decoded[5]);
    }

    public function test_saudi_payment_and_shipping_gateways_sandbox_sessions(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Sandbox KSA Store',
            'slug' => 'sandbox-ksa',
            'email' => 'sandbox@ksa.test',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'USD',
            'is_active' => true,
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'KSA-1001',
            'order_number' => 'KSA-1001',
            'customer_name' => 'أحمد القحطاني',
            'customer_phone' => '+966509876543',
            'customer_address' => 'طريق الملك فهد، الرياض',
            'governorate' => 'الرياض',
            'subtotal' => 200,
            'vat_amount' => 30,
            'vat_rate' => 15,
            'shipping_cost' => 25,
            'total' => 255,
            'currency' => 'SAR',
            'base_currency' => 'SAR',
            'base_total' => 255,
            'payment_method' => 'moyasar',
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'items' => [
                ['id' => 1, 'name' => 'عطر عربي', 'price' => 200, 'quantity' => 1],
            ],
        ]);

        // 1. Moyasar Sandbox
        $moyasarGw = PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'moyasar',
            'is_active' => true,
            'credentials' => [
                'publishable_key' => 'pk_test_sandbox_moyasar_ordersaif',
                'secret_key' => 'sk_test_sandbox_moyasar_ordersaif',
            ],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $moyasarRes = MoyasarService::forGateway($moyasarGw)->createStoreOrderCheckout($order, 'SAR', 'mada');
        $this->assertTrue($moyasarRes['success']);
        $this->assertSame('sandbox', $moyasarRes['mode']);
        $this->assertStringContainsString('simulated=1', $moyasarRes['redirect_url']);

        // 2. Tap Sandbox
        $tapGw = PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'tap',
            'is_active' => true,
            'credentials' => [
                'secret_key' => 'sk_test_sandbox_tap_ordersaif',
                'public_key' => 'pk_test_sandbox_tap_ordersaif',
            ],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $tapRes = TapPaymentService::forGateway($tapGw)->createStoreOrderCheckout($order, 'SAR', 'mada');
        $this->assertTrue($tapRes['success']);
        $this->assertSame('sandbox', $tapRes['mode']);
        $this->assertStringContainsString('simulated=1', $tapRes['redirect_url']);

        // 3. Tamara Sandbox
        $tamaraGw = PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'tamara',
            'is_active' => true,
            'credentials' => [
                'api_token' => 'tamara_sandbox_token_ordersaif',
            ],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $tamaraRes = TamaraService::forGateway($tamaraGw)->createStoreOrderCheckout($order, 'SAR');
        $this->assertTrue($tamaraRes['success']);
        $this->assertSame('sandbox', $tamaraRes['mode']);
        $this->assertSame('SAR', $tamaraRes['currency']);

        // 4. Tabby Sandbox
        $tabbyGw = PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'tabby',
            'is_active' => true,
            'credentials' => [
                'secret_key' => 'sk_test_sandbox_tabby_ordersaif',
                'public_key' => 'pk_test_sandbox_tabby_ordersaif',
            ],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $tabbyRes = TabbyService::forGateway($tabbyGw)->createStoreOrderCheckout($order, 'SAR');
        $this->assertTrue($tabbyRes['success']);
        $this->assertSame('sandbox', $tabbyRes['mode']);
        $this->assertSame('SAR', $tabbyRes['currency']);

        // 5. SMSA Sandbox
        $smsaGw = ShippingGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'smsa',
            'is_active' => true,
            'credentials' => ['api_key' => 'smsa_sandbox_passkey_ordersaif'],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $smsaRes = app(SmsaService::class)->createShipment($order, $smsaGw);
        $this->assertTrue($smsaRes['success']);
        $this->assertSame('sandbox', $smsaRes['mode']);
        $this->assertStringStartsWith('SMSA', $smsaRes['tracking_number']);

        // 6. RedBox Sandbox
        $redboxGw = ShippingGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'redbox',
            'is_active' => true,
            'credentials' => ['api_key' => 'redbox_sandbox_token_ordersaif'],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $redboxRes = app(RedboxService::class)->createShipment($order, $redboxGw);
        $this->assertTrue($redboxRes['success']);
        $this->assertSame('sandbox', $redboxRes['mode']);
        $this->assertStringStartsWith('RBX', $redboxRes['tracking_number']);

        // 7. Aramex KSA Sandbox
        $aramexGw = ShippingGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'aramex_ksa',
            'is_active' => true,
            'credentials' => [
                'user_name' => 'aramex_sandbox@ordersaif.com',
                'password' => 'aramex_sandbox_pass_ordersaif',
            ],
            'settings' => ['mode' => 'sandbox', 'is_live' => false],
        ]);
        $aramexRes = app(AramexKsaService::class)->createShipment($order, $aramexGw);
        $this->assertTrue($aramexRes['success']);
        $this->assertSame('sandbox', $aramexRes['mode']);
        $this->assertStringStartsWith('ARXSA', $aramexRes['tracking_number']);
    }

    public function test_saudi_store_opened_from_egyptian_visitor_keeps_sar_and_injects_versioned_shared_js(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Saudi Isolated Store',
            'slug' => 'saudi-iso',
            'email' => 'iso@saudi.test',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'USD',
            'enabled_currencies' => null,
            'auto_detect_currency' => true,
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        // Empty enabled_currencies defaults strictly to the store base currency (no switcher shown)
        $enabled = $this->currencyService->getTenantEnabledCurrencies($tenant);
        $this->assertSame(['SAR'], $enabled);
        $this->assertNotContains('EGP', $enabled);

        $response = $this->withHeaders(['CF-IPCountry' => 'EG'])
            ->get('http://saudi-iso.fastorder.test/');

        $response->assertStatus(200);
        $html = $response->getContent();
        $this->assertStringContainsString('"base_currency":"SAR"', $html);
        $this->assertStringContainsString('"currency":"SAR"', $html);
        $this->assertStringNotContainsString('"currency":"EGP"', $html);
        $this->assertStringContainsString('shared.js?v=', $html);
    }

    public function test_no_hardcoded_egp_remains_in_storefront_themes_or_merchant_dashboard_views(): void
    {
        $themes = ['default', 'bold', 'modern', 'starter'];
        $pages = ['product.html', 'cart.html', 'products.html', 'search.html', 'wishlist.html', 'tracking.html', 'order-success.html'];

        foreach ($themes as $theme) {
            foreach ($pages as $page) {
                $path = resource_path("views/shop/themes/{$theme}/{$page}");
                if (file_exists($path)) {
                    $content = file_get_contents($path);
                    // Strip legitimate JS fallback expressions when BirdCart is unavailable
                    $cleaned = preg_replace('/window\.BirdCart\s*\?\s*window\.BirdCart\.formatEGP\([^)]+\)\s*:\s*\([^;]+ج\.م[^;]*\)/u', '', $content);
                    $this->assertStringNotContainsString('ج.م', $cleaned, "Found hardcoded ج.م in {$theme}/{$page}");
                }
            }
        }

        foreach (['Dashboard.jsx', 'Products/Index.jsx'] as $jsx) {
            $path = resource_path("js/Pages/Merchant/{$jsx}");
            $this->assertFileExists($path);
            $content = file_get_contents($path);
            $this->assertStringContainsString('tenantCurrency', $content, "Merchant/{$jsx} should read tenantCurrency");
            // Strip legitimate default/fallback expressions like `|| 'ج.م'`, `: 'ج.م'`, `= 'ج.م'`
            $cleaned = preg_replace('/(\|\||:|=)\s*[\'"]ج\.م[\'"]/u', '', $content);
            $this->assertStringNotContainsString('ج.م', $cleaned, "Found hardcoded ج.م in Merchant/{$jsx}");
        }
    }

    public function test_live_exchange_rates_fetch_and_usd_rtl_isolation_html(): void
    {
        Cache::forget('live_exchange_rates_usd');

        Http::fake([
            'open.er-api.com/*' => Http::response([
                'result' => 'success',
                'rates' => [
                    'USD' => 1,
                    'SAR' => 3.7512,
                    'EGP' => 47.8543,
                ],
            ], 200),
        ]);

        $rates = $this->currencyService->fetchLiveUsdRates(true);
        $this->assertSame(1.0, $rates['USD']);
        $this->assertSame(3.75, $rates['SAR']);
        $this->assertSame(47.85, $rates['EGP']);

        // USD HTML formatting wraps with dir="ltr" and unicode-bidi:isolate
        $usdHtml = $this->currencyService->format(19.99, 'USD', true);
        $this->assertStringContainsString('dir="ltr"', $usdHtml);
        $this->assertStringContainsString('unicode-bidi:isolate', $usdHtml);
        $this->assertStringContainsString('$19.99', $usdHtml);
    }

    public function test_egypt_store_without_custom_enabled_currencies_returns_egp_only(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'متجر مصري عادي',
            'slug' => 'eg-single-' . Str::lower(Str::random(6)),
            'email' => 'eg@example.com',
            'phone' => '01012345678',
            'country_code' => 'EG',
            'base_currency' => 'EGP',
            'wallet_currency' => 'EGP',
            'enabled_currencies' => null,
            'is_active' => true,
        ]);

        $this->assertSame(['EGP'], $this->currencyService->getTenantEnabledCurrencies($tenant));
    }

    public function test_categories_page_uses_tenant_logo_and_store_name(): void
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'ديجا السعودية',
            'slug' => 'deja-sa-' . Str::lower(Str::random(6)),
            'email' => 'deja@example.com',
            'phone' => '+966501112233',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'USD',
            'enabled_currencies' => ['SAR', 'USD'],
            'is_active' => true,
        ]);

        \App\Models\Setting::set('logo', 'settings/deja_custom_logo.png', 'general', $tenant->id);
        \App\Models\Setting::set('store_name', 'ديجا السعودية', 'general', $tenant->id);

        $response = $this->get('http://' . $tenant->slug . '.fastorder.test/shop/categories.html');
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString('settings/deja_custom_logo.png', $html);
        $this->assertStringNotContainsString('/images/logo.png', $html);
        $this->assertStringContainsString('ديجا السعودية', $html);
        $this->assertStringNotContainsString('<span>Store</span>', $html);
    }

    public function test_shop_templates_have_no_utf8_bom(): void
    {
        $dir = resource_path('views/shop');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        $filesWithBom = [];

        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            $name = $file->getFilename();
            if (!str_ends_with($name, '.html') && !str_ends_with($name, '.blade.php')) continue;
            $handle = fopen($file->getPathname(), 'rb');
            $head = fread($handle, 3);
            fclose($handle);
            if ($head === "\xEF\xBB\xBF") {
                $filesWithBom[] = $file->getPathname();
            }
        }

        $this->assertEmpty($filesWithBom, 'Found UTF-8 BOM in: ' . implode(', ', $filesWithBom));
    }

    public function test_shared_js_has_no_mobile_currency_topbar_and_saudi_register_defaults_to_sar_only(): void
    {
        $sharedJs = file_get_contents(public_path('shop/shared.js'));
        $this->assertStringNotContainsString('mobileCurrencyTopbar', $sharedJs);
        $this->assertStringContainsString('#currencyDropdownBtn', $sharedJs);

        SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 200,
            'price_yearly' => 2000,
            'is_active' => true,
        ]);

        $slug = 'riyadh-' . Str::lower(Str::random(6));
        $response = $this->post('http://fastorder.test/register', [
            'name' => 'تاجر سعودي فردي',
            'country_code' => 'SA',
            'phone' => '+966501112233',
            'store_name' => 'متجر الرياض',
            'slug' => $slug,
            'activity' => 'ملابس',
            'email' => 'sa-single-' . Str::random(6) . '@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertSessionHasNoErrors();
        $tenant = Tenant::where('slug', $slug)->first();
        $this->assertNotNull($tenant);
        $this->assertSame('SAR', $tenant->base_currency);
        $this->assertSame(['SAR'], $tenant->enabled_currencies);
    }
}
