<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Models\ShippingGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipping\Drivers\AramexShippingDriver;
use App\Services\Shipping\Drivers\BostaShippingDriver;
use App\Services\Shipping\Drivers\EgyptPostShippingDriver;
use App\Services\Shipping\Drivers\JntShippingDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnlinePaymentAndShippingTest extends TestCase
{
    use RefreshDatabase;

    protected function createTenantAndMerchant(string $slug = 'dejatest'): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'متجر اختبار الدفع',
            'slug' => $slug,
            'email' => "{$slug}@ordersaif.com",
            'is_active' => true,
            'wallet_balance' => 500.00,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'تاجر تجريبي',
            'email' => "merchant_{$slug}@ordersaif.com",
            'password' => bcrypt('password'),
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        return [$tenant, $user];
    }

    public function test_kashier_store_order_webhook_verifies_per_tenant_signature_keys_and_confirms_order()
    {
        Setting::setGlobal('kashier_active', '1', 'payment');
        Setting::setGlobal('kashier_mode', 'test', 'payment');
        Setting::setGlobal('kashier_merchant_id', 'MID-PLATFORM', 'payment');
        Setting::setGlobal('kashier_payment_api_key', 'platform_api_key', 'payment');
        Setting::setGlobal('kashier_secret_key', 'platform_secret_key', 'payment');

        [$tenant] = $this->createTenantAndMerchant('kashier-tenant');

        PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'kashier',
            'is_active' => true,
            'display_name' => 'Kashier',
            'credentials' => [
                'merchant_id' => 'MID-TENANT-99',
                'api_key' => 'tenant_payment_api_key_abc',
                'secret_key' => 'tenant_secret_xyz',
            ],
            'settings' => ['is_live' => true],
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-KSH100',
            'customer_name' => 'سارة أحمد',
            'customer_phone' => '01099887766',
            'customer_address' => 'مدينة نصر، القاهرة',
            'governorate' => 'القاهرة',
            'subtotal' => 550,
            'shipping_cost' => 50,
            'total' => 600,
            'payment_method' => 'kashier',
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'is_unlocked' => true,
            'items' => [['id' => 1, 'name' => 'فستان صيفي', 'price' => 550, 'quantity' => 1]],
        ]);

        $payload = [
            'event' => 'pay',
            'data' => [
                'amount' => '600',
                'currency' => 'EGP',
                'merchantOrderId' => "STORE_ORDER_{$tenant->id}_{$order->id}",
                'kashierOrderId' => 'KSH_ORD_9988',
                'paymentStatus' => 'SUCCESS',
                'transactionId' => 'TX-DEJA-100',
                'method' => 'card',
                'signatureKeys' => ['amount', 'currency', 'kashierOrderId', 'merchantOrderId', 'method', 'paymentStatus', 'transactionId'],
            ],
        ];

        // 1. Missing signature must be rejected (400)
        $this->postJson(route('api.webhooks.kashier'), $payload)->assertStatus(400);
        $this->assertEquals('unpaid', $order->fresh()->payment_status);

        // 2. Signature generated with wrong (platform) key must be rejected (400)
        $sigKeys = $payload['data']['signatureKeys'];
        sort($sigKeys, SORT_STRING);
        $parts = [];
        foreach ($sigKeys as $k) {
            $parts[] = "{$k}={$payload['data'][$k]}";
        }
        $msg = implode('&', $parts);

        $wrongSig = hash_hmac('sha256', $msg, 'platform_api_key');
        $this->withHeaders(['x-kashier-signature' => $wrongSig])
            ->postJson(route('api.webhooks.kashier'), $payload)
            ->assertStatus(400);
        $this->assertEquals('unpaid', $order->fresh()->payment_status);

        // 3. Valid signature generated with tenant's own Kashier API key succeeds and confirms order
        $validTenantSig = hash_hmac('sha256', $msg, 'tenant_payment_api_key_abc');
        $this->withHeaders(['x-kashier-signature' => $validTenantSig])
            ->postJson(route('api.webhooks.kashier'), $payload)
            ->assertStatus(200)
            ->assertJson(['status' => 'STORE_ORDER_PROCESSED']);

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('confirmed', $order->status);
        $this->assertEquals('TX-DEJA-100', $order->transaction_id);

        // 4. Must not downgrade an already shipped order on duplicate webhook, or revert paid on late failure
        $order->update(['status' => 'shipped']);
        $this->withHeaders(['x-kashier-signature' => $validTenantSig])
            ->postJson(route('api.webhooks.kashier'), $payload)
            ->assertStatus(200);
        $this->assertEquals('shipped', $order->fresh()->status);

        $failPayload = $payload;
        $failPayload['data']['paymentStatus'] = 'FAILED';
        $failParts = [];
        foreach ($sigKeys as $k) {
            $failParts[] = "{$k}={$failPayload['data'][$k]}";
        }
        $failSig = hash_hmac('sha256', implode('&', $failParts), 'tenant_payment_api_key_abc');
        $this->withHeaders(['x-kashier-signature' => $failSig])
            ->postJson(route('api.webhooks.kashier'), $failPayload)
            ->assertStatus(200);
        $this->assertEquals('paid', $order->fresh()->payment_status);
    }

    public function test_paymob_store_order_webhook_verifies_tenant_hmac_with_nested_object_and_confirms_order()
    {
        [$tenant] = $this->createTenantAndMerchant('paymob-tenant');

        $hmacSecret = 'TENANT_PAYMOB_HMAC_SECRET_555';
        PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'paymob',
            'is_active' => true,
            'display_name' => 'Paymob',
            'credentials' => [
                'api_key' => 'pm_api_key',
                'hmac_secret' => $hmacSecret,
            ],
            'settings' => ['is_live' => true],
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-PM500',
            'customer_name' => 'أحمد علي',
            'customer_phone' => '01122334455',
            'customer_address' => 'المعادي، القاهرة',
            'governorate' => 'القاهرة',
            'subtotal' => 400,
            'shipping_cost' => 50,
            'total' => 450,
            'payment_method' => 'paymob',
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'is_unlocked' => true,
            'items' => [['id' => 2, 'name' => 'حقيبة جلد', 'price' => 400, 'quantity' => 1]],
        ]);

        $obj = [
            'id' => 778899,
            'pending' => false,
            'amount_cents' => 45000,
            'success' => true,
            'is_auth' => false,
            'is_capture' => false,
            'is_standalone_payment' => true,
            'is_voided' => false,
            'is_refunded' => false,
            'is_3d_secure' => true,
            'integration_id' => 12345,
            'has_parent_transaction' => false,
            'order' => [
                'id' => 654321,
                'special_reference' => "ORDER_{$order->reference_number}_{$order->id}",
            ],
            'created_at' => '2026-12-06T10:00:00',
            'currency' => 'EGP',
            'error_occured' => false,
            'owner' => 101,
            'source_data' => [
                'pan' => '2346',
                'sub_type' => 'MasterCard',
                'type' => 'card',
            ],
        ];

        $webhookBody = ['type' => 'TRANSACTION', 'obj' => $obj];

        // Reject invalid HMAC
        $this->postJson(route('api.webhooks.paymob') . '?hmac=bad_hmac', $webhookBody)
            ->assertStatus(400);
        $this->assertEquals('unpaid', $order->fresh()->payment_status);

        $hmacKeys = [
            $obj['amount_cents'],
            $obj['created_at'],
            $obj['currency'],
            $obj['error_occured'] ? 'true' : 'false',
            $obj['has_parent_transaction'] ? 'true' : 'false',
            $obj['id'],
            $obj['integration_id'],
            $obj['is_3d_secure'] ? 'true' : 'false',
            $obj['is_auth'] ? 'true' : 'false',
            $obj['is_capture'] ? 'true' : 'false',
            $obj['is_refunded'] ? 'true' : 'false',
            $obj['is_standalone_payment'] ? 'true' : 'false',
            $obj['is_voided'] ? 'true' : 'false',
            $obj['order']['id'],
            $obj['owner'],
            $obj['pending'] ? 'true' : 'false',
            $obj['source_data']['pan'],
            $obj['source_data']['sub_type'],
            $obj['source_data']['type'],
            $obj['success'] ? 'true' : 'false',
        ];
        $validHmac = hash_hmac('sha512', implode('', $hmacKeys), $hmacSecret);

        $this->postJson(route('api.webhooks.paymob') . '?hmac=' . $validHmac, $webhookBody)
            ->assertStatus(200)
            ->assertJson(['status' => 'STORE_ORDER_PROCESSED']);

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('confirmed', $order->status);
        $this->assertEquals('778899', $order->transaction_id);
    }

    public function test_kashier_payment_callback_validates_signature_and_confirms_order()
    {
        [$tenant] = $this->createTenantAndMerchant('cb-tenant');

        $apiKey = 'cb_tenant_api_key';
        PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'provider' => 'kashier',
            'is_active' => true,
            'display_name' => 'Kashier',
            'credentials' => [
                'merchant_id' => 'MID-CB-1',
                'api_key' => $apiKey,
                'secret_key' => 'cb_tenant_secret',
            ],
            'settings' => ['is_live' => true],
        ]);

        $order = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-CB1',
            'customer_name' => 'مريم',
            'customer_phone' => '01012340000',
            'customer_address' => 'المهندسين',
            'governorate' => 'الجيزة',
            'subtotal' => 300,
            'shipping_cost' => 50,
            'total' => 350,
            'payment_method' => 'kashier',
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'is_unlocked' => true,
            'items' => [['id' => 1, 'name' => 'شال', 'price' => 300, 'quantity' => 1]],
        ]);

        $params = [
            'paymentStatus' => 'SUCCESS',
            'cardDataToken' => 'tok_1',
            'maskedCard' => '411111******1111',
            'merchantOrderId' => "STORE_ORDER_{$tenant->id}_{$order->id}",
            'orderId' => 'KSH_900',
            'cardBrand' => 'VISA',
            'orderReference' => 'REF_900',
            'transactionId' => 'TX_CB_900',
            'amount' => '350.00',
            'currency' => 'EGP',
        ];

        // 1. Forged signature rejected
        $badQuery = http_build_query(array_merge($params, ['order_id' => $order->id, 'signature' => 'bad_sig']));
        $this->get("http://cb-tenant.fastorder.test/checkout/payment-callback/kashier?{$badQuery}");
        $this->assertEquals('unpaid', $order->fresh()->payment_status);

        // 2. Valid redirect signature accepted & sets status = confirmed
        $fields = [
            'paymentStatus', 'cardDataToken', 'maskedCard', 'merchantOrderId', 'orderId',
            'cardBrand', 'orderReference', 'transactionId', 'amount', 'currency',
        ];
        $parts = [];
        foreach ($fields as $f) {
            $parts[] = "{$f}={$params[$f]}";
        }
        $validSig = hash_hmac('sha256', implode('&', $parts), $apiKey);

        $goodQuery = http_build_query(array_merge($params, ['order_id' => $order->id, 'signature' => $validSig]));
        $resp = $this->get("http://cb-tenant.fastorder.test/checkout/payment-callback/kashier?{$goodQuery}");
        $resp->assertRedirect();

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('confirmed', $order->status);
        $this->assertEquals('TX_CB_900', $order->transaction_id);

        // 3. Unsigned redirect verifies safely via Kashier session lookup API
        $order2 = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-CB2',
            'customer_name' => 'نورا',
            'customer_phone' => '01012340001',
            'customer_address' => 'الدقي',
            'governorate' => 'الجيزة',
            'subtotal' => 200,
            'shipping_cost' => 50,
            'total' => 250,
            'payment_method' => 'kashier',
            'payment_status' => 'unpaid',
            'status' => 'processing',
            'is_unlocked' => true,
            'items' => [['id' => 1, 'name' => 'طرحة', 'price' => 200, 'quantity' => 1]],
        ]);

        Http::fake([
            'https://api.kashier.io/v3/payment/sessions*' => Http::response([
                'data' => [
                    [
                        'merchantOrderId' => "STORE_ORDER_{$tenant->id}_{$order2->id}",
                        'status' => 'PAID',
                    ],
                ],
            ], 200),
        ]);

        $this->get("http://cb-tenant.fastorder.test/checkout/payment-callback/kashier?order_id={$order2->id}&paymentStatus=SUCCESS")
            ->assertRedirect();

        $order2->refresh();
        $this->assertEquals('paid', $order2->payment_status);
        $this->assertEquals('confirmed', $order2->status);
    }

    public function test_merchant_orders_support_processing_status_payment_filter_invoices_and_csv_exports()
    {
        $this->withoutVite();
        [$tenant, $user] = $this->createTenantAndMerchant('merchant-export');

        $paidOrder = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-PAID1',
            'customer_name' => 'عميل دفع أونلاين',
            'customer_phone' => '01000000001',
            'customer_address' => 'ش التحرير',
            'governorate' => 'القاهرة',
            'subtotal' => 550,
            'shipping_cost' => 50,
            'total' => 600,
            'payment_method' => 'kashier',
            'payment_status' => 'paid',
            'status' => 'processing',
            'is_unlocked' => true,
            'items' => [['id' => 1, 'name' => 'عباية سوداء', 'price' => 550, 'quantity' => 1]],
        ]);

        $codOrder = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-COD1',
            'customer_name' => 'عميل كاش',
            'customer_phone' => '01000000002',
            'customer_address' => 'المعادي',
            'governorate' => 'القاهرة',
            'subtotal' => 400,
            'shipping_cost' => 50,
            'total' => 450,
            'payment_method' => 'cod',
            'payment_status' => 'pending_cash',
            'status' => 'confirmed',
            'is_unlocked' => true,
            'items' => [['id' => 2, 'name' => 'بلوزة', 'price' => 400, 'quantity' => 1]],
        ]);

        // Status transition from legacy 'processing' to 'confirmed'
        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->patch("http://merchant-export.fastorder.test/admin/orders/{$paidOrder->id}/status", [
                'status' => 'confirmed',
            ])
            ->assertRedirect();
        $this->assertEquals('confirmed', $paidOrder->fresh()->status);

        // Index with payment_status=paid filter includes paid order and statusCounts
        $indexRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get('http://merchant-export.fastorder.test/admin/orders?payment_status=paid');
        $indexRes->assertStatus(200);
        $indexRes->assertSee('ORD-PAID1');
        $indexRes->assertDontSee('ORD-COD1');

        // Single invoice
        $invoiceRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get("http://merchant-export.fastorder.test/admin/orders/{$paidOrder->id}/invoice");
        $invoiceRes->assertStatus(200);
        $invoiceRes->assertSee('مدفوع إلكترونياً');
        $invoiceRes->assertSee('0 ج.م');

        // Bulk print
        $bulkPrintRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->post('http://merchant-export.fastorder.test/admin/orders/bulk-print', [
                'order_ids' => [$paidOrder->id, $codOrder->id],
            ]);
        $bulkPrintRes->assertStatus(200);
        $bulkPrintRes->assertSee('0.00 ج.م (مدفوع إلكترونياً)');
        $bulkPrintRes->assertSee('450.00 ج.م');

        // Print PDF export view
        $exportPrintRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get('http://merchant-export.fastorder.test/admin/orders/export?format=pdf');
        $exportPrintRes->assertStatus(200);
        $exportPrintRes->assertSee('مدفوع (التحصيل: 0 ج.م)');

        // CSV Export contains payment method, payment status, and COD due columns
        $csvRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get('http://merchant-export.fastorder.test/admin/orders/export?format=excel');
        $csvRes->assertStatus(200);
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString('طريقة الدفع', $csvContent);
        $this->assertStringContainsString('حالة الدفع', $csvContent);
        $this->assertStringContainsString('المطلوب تحصيله', $csvContent);
        $this->assertStringContainsString('مدفوع إلكترونياً', $csvContent);

        // Bulk CSV Export contains paid = 0 COD due and COD = 450 due
        $bulkCsvRes = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->post('http://merchant-export.fastorder.test/admin/orders/bulk-export', [
                'order_ids' => [$paidOrder->id, $codOrder->id],
            ]);
        $bulkCsvRes->assertStatus(200);
        $bulkCsv = $bulkCsvRes->streamedContent();
        $this->assertStringContainsString('طريقة الدفع', $bulkCsv);
        $this->assertStringContainsString('المطلوب تحصيله', $bulkCsv);
        $this->assertStringContainsString('ORD-PAID1', $bulkCsv);
        $this->assertStringContainsString('ORD-COD1', $bulkCsv);
    }

    public function test_all_shipping_drivers_send_zero_cod_when_order_is_paid_online()
    {
        [$tenant] = $this->createTenantAndMerchant('ship-cod-tenant');

        $paidOrder = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-SHP-PAID',
            'customer_name' => 'أحمد دفع',
            'customer_phone' => '01012345678',
            'customer_address' => '15 شارع الهرم',
            'governorate' => 'الجيزة',
            'subtotal' => 550,
            'shipping_cost' => 50,
            'total' => 600,
            'payment_method' => 'kashier',
            'payment_status' => 'paid',
            'status' => 'confirmed',
            'is_unlocked' => true,
            'items' => [['id' => 1, 'name' => 'منتج مدفوع', 'price' => 550, 'quantity' => 1]],
        ]);

        $codOrder = Order::create([
            'tenant_id' => $tenant->id,
            'reference_number' => 'ORD-SHP-COD',
            'customer_name' => 'محمد كاش',
            'customer_phone' => '01012345679',
            'customer_address' => '20 شارع فيصل',
            'governorate' => 'الجيزة',
            'subtotal' => 400,
            'shipping_cost' => 50,
            'total' => 450,
            'payment_method' => 'cod',
            'payment_status' => 'pending_cash',
            'status' => 'confirmed',
            'is_unlocked' => true,
            'items' => [['id' => 2, 'name' => 'منتج كاش', 'price' => 400, 'quantity' => 1]],
        ]);

        Http::fake([
            'https://openapi.jtjms-eg.com/*' => Http::response(['code' => '1', 'data' => ['billCode' => 'JEG-MOCK-1']], 200),
            'https://api.bosta.co/*' => Http::response(['data' => ['trackingNumber' => 'BST-MOCK-1', '_id' => 'b1']], 200),
            'https://ws.aramex.net/*' => Http::response(['Shipments' => [['ID' => 'ARX-MOCK-1']]], 200),
            'https://api.egyptpost.gov.eg/*' => Http::response(['tracking_number' => 'EGP-MOCK-1'], 200),
        ]);

        $jntGw = new ShippingGateway([
            'tenant_id' => $tenant->id,
            'provider' => 'jnt',
            'is_active' => true,
            'credentials' => ['api_account' => 'acc1', 'private_key' => 'pk1', 'customer_code' => 'J123', 'is_sandbox' => false],
        ]);
        $bostaGw = new ShippingGateway([
            'tenant_id' => $tenant->id,
            'provider' => 'bosta',
            'is_active' => true,
            'credentials' => ['api_key' => 'live_bosta_key_123'],
        ]);
        $aramexGw = new ShippingGateway([
            'tenant_id' => $tenant->id,
            'provider' => 'aramex',
            'is_active' => true,
            'credentials' => ['user_name' => 'u@aramex.com', 'password' => 'p123', 'account_number' => '1001'],
        ]);
        $egyptPostGw = new ShippingGateway([
            'tenant_id' => $tenant->id,
            'provider' => 'egypt_post',
            'is_active' => true,
            'credentials' => ['client_id' => 'live_ep_client_123'],
        ]);

        // Temporarily switch env to production so Bosta and EgyptPost hit Http::fake() instead of mock shortcut
        $prevEnv = $this->app['env'];
        $prevConfigEnv = config('app.env');
        $this->app['env'] = 'production';
        config(['app.env' => 'production']);

        try {
            $jnt = new JntShippingDriver();
            $jnt->createShipment($paidOrder, $jntGw);
            $jnt->createShipment($codOrder, $jntGw);

            $bosta = new BostaShippingDriver();
            $bosta->createShipment($paidOrder, $bostaGw);
            $bosta->createShipment($codOrder, $bostaGw);

            $aramex = new AramexShippingDriver();
            $aramex->createShipment($paidOrder, $aramexGw);
            $aramex->createShipment($codOrder, $aramexGw);

            $egyptPost = new EgyptPostShippingDriver();
            $egyptPost->createShipment($paidOrder, $egyptPostGw);
            $egyptPost->createShipment($codOrder, $egyptPostGw);
        } finally {
            $this->app['env'] = $prevEnv;
            config(['app.env' => $prevConfigEnv]);
        }

        // Assert J&T paid = 0, COD = 450
        Http::assertSent(function (HttpRequest $req) {
            if (!str_contains($req->url(), 'openapi.jtjms-eg.com')) {
                return false;
            }
            $biz = json_decode($req['bizContent'] ?? '{}', true);
            return str_contains($biz['txlogisticId'] ?? '', 'ORD-SHP-PAID')
                && ($biz['payType'] ?? '') === 'PP_PM'
                && (float) ($biz['itemsValue'] ?? -1) === 0.0;
        });
        Http::assertSent(function (HttpRequest $req) {
            if (!str_contains($req->url(), 'openapi.jtjms-eg.com')) {
                return false;
            }
            $biz = json_decode($req['bizContent'] ?? '{}', true);
            return str_contains($biz['txlogisticId'] ?? '', 'ORD-SHP-COD')
                && (float) ($biz['itemsValue'] ?? -1) === 450.0;
        });

        // Assert Bosta paid = 0, COD = 450
        Http::assertSent(function (HttpRequest $req) {
            return str_contains($req->url(), 'api.bosta.co')
                && ($req['businessReference'] ?? '') === 'ORD-SHP-PAID'
                && (float) ($req['cod'] ?? -1) === 0.0;
        });
        Http::assertSent(function (HttpRequest $req) {
            return str_contains($req->url(), 'api.bosta.co')
                && ($req['businessReference'] ?? '') === 'ORD-SHP-COD'
                && (float) ($req['cod'] ?? -1) === 450.0;
        });

        // Assert Aramex paid = 0, COD = 450
        Http::assertSent(function (HttpRequest $req) {
            if (!str_contains($req->url(), 'ws.aramex.net')) {
                return false;
            }
            $ship = $req['Shipments'][0] ?? [];
            return ($ship['Reference1'] ?? '') === 'ORD-SHP-PAID'
                && (float) ($ship['Details']['CashOnDeliveryAmount']['Value'] ?? -1) === 0.0;
        });
        Http::assertSent(function (HttpRequest $req) {
            if (!str_contains($req->url(), 'ws.aramex.net')) {
                return false;
            }
            $ship = $req['Shipments'][0] ?? [];
            return ($ship['Reference1'] ?? '') === 'ORD-SHP-COD'
                && (float) ($ship['Details']['CashOnDeliveryAmount']['Value'] ?? -1) === 450.0;
        });

        // Assert EgyptPost paid = 0, COD = 450
        Http::assertSent(function (HttpRequest $req) use ($paidOrder) {
            return str_contains($req->url(), 'api.egyptpost.gov.eg')
                && ($req['order_ref'] ?? '') === "ORD-{$paidOrder->id}"
                && (float) ($req['cod_amount'] ?? -1) === 0.0;
        });
        Http::assertSent(function (HttpRequest $req) use ($codOrder) {
            return str_contains($req->url(), 'api.egyptpost.gov.eg')
                && ($req['order_ref'] ?? '') === "ORD-{$codOrder->id}"
                && (float) ($req['cod_amount'] ?? -1) === 450.0;
        });
    }
}
