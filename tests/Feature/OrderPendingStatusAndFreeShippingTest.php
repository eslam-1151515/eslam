<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingGovernorate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FreeShippingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPendingStatusAndFreeShippingTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $merchant;
    protected Product $product;
    protected ShippingGovernorate $governorate;
    protected string $baseUrl;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://ordersaif.test']);

        $this->tenant = Tenant::create([
            'uuid'                => (string) \Illuminate\Support\Str::uuid(),
            'name'                => 'Test Store',
            'slug'                => 'teststore',
            'status'              => 'active',
            'subscription_status' => 'active',
            'wallet_balance'      => 500,
            'base_currency'       => 'EGP',
            'country_code'        => 'EG',
            'enabled_currencies'  => ['EGP', 'SAR', 'USD'],
            'exchange_rates'      => ['USD' => 1, 'SAR' => 3.75, 'EGP' => 50],
        ]);

        $this->merchant = User::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $this->baseUrl = 'http://teststore.ordersaif.test';

        $category = \App\Models\Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name'      => 'ملابس',
            'name_ar'   => 'ملابس',
            'slug'      => 'clothes',
        ]);

        $this->product = Product::withoutGlobalScopes()->create([
            'tenant_id'     => $this->tenant->id,
            'category_id'   => $category->id,
            'name'          => 'تيشيرت قطن',
            'price'         => 600,
            'price_after'   => 600,
            'stock'         => 100,
            'shipping_type' => 'governorate',
        ]);

        $this->governorate = ShippingGovernorate::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name'      => 'القاهرة',
            'price'     => 50,
            'is_active' => true,
        ]);
    }

    private function createOrder(string $status = 'cancelled', int $qty = 2): Order
    {
        return Order::withoutGlobalScopes()->create([
            'tenant_id'        => $this->tenant->id,
            'reference_number' => 'ORD-' . uniqid(),
            'customer_name'    => 'أحمد محمد',
            'customer_phone'   => '01012345678',
            'customer_address' => 'القاهرة - مدينة نصر',
            'governorate'      => $this->governorate->name,
            'payment_method'   => 'cod',
            'payment_status'   => 'pending_cash',
            'shipping_cost'    => 50,
            'subtotal'         => 600 * $qty,
            'total'            => (600 * $qty) + 50,
            'status'           => $status,
            'is_unlocked'      => true,
            'items'            => [
                [
                    'id'       => $this->product->id,
                    'name'     => $this->product->name,
                    'price'    => 600,
                    'quantity' => $qty,
                    'total'    => 600 * $qty,
                ],
            ],
        ]);
    }

    public function test_single_order_can_revert_from_cancelled_and_fake_to_pending_with_stock_sync(): void
    {
        $order = $this->createOrder('cancelled', 3);

        // Reactivate cancelled -> pending (should deduct 3 from stock: 100 -> 97)
        $response = $this->actingAs($this->merchant)
            ->patch("{$this->baseUrl}/admin/orders/{$order->id}/status", [
                'status' => 'pending',
            ]);

        $response->assertRedirect();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(97, $this->product->fresh()->stock);

        // Move pending -> fake (should restore 3: 97 -> 100)
        $this->actingAs($this->merchant)
            ->patch("{$this->baseUrl}/admin/orders/{$order->id}/status", [
                'status' => 'fake',
            ])->assertRedirect();

        $this->assertSame('fake', $order->fresh()->status);
        $this->assertSame(100, $this->product->fresh()->stock);

        // Reactivate fake -> pending (should deduct 3 again: 100 -> 97)
        $this->actingAs($this->merchant)
            ->patch("{$this->baseUrl}/admin/orders/{$order->id}/status", [
                'status' => 'pending',
            ])->assertRedirect();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(97, $this->product->fresh()->stock);

        // No-op pending -> pending should NOT deduct stock again
        $this->actingAs($this->merchant)
            ->patch("{$this->baseUrl}/admin/orders/{$order->id}/status", [
                'status' => 'pending',
            ])->assertRedirect();

        $this->assertSame(97, $this->product->fresh()->stock);
    }

    public function test_bulk_status_can_revert_multiple_orders_to_pending_with_stock_sync(): void
    {
        $cancelledOrder = $this->createOrder('cancelled', 2);
        $fakeOrder = $this->createOrder('fake', 3);
        $deliveredOrder = $this->createOrder('delivered', 1);

        $response = $this->actingAs($this->merchant)
            ->post("{$this->baseUrl}/admin/orders/bulk-status", [
                'order_ids' => [$cancelledOrder->id, $fakeOrder->id, $deliveredOrder->id],
                'status'    => 'pending',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertSame('pending', $cancelledOrder->fresh()->status);
        $this->assertSame('pending', $fakeOrder->fresh()->status);
        $this->assertSame('pending', $deliveredOrder->fresh()->status);

        // Only cancelled (2) and fake (3) should deduct stock; delivered (1) already deducted -> 100 - 5 = 95
        $this->assertSame(95, $this->product->fresh()->stock);
    }

    public function test_merchant_can_save_free_shipping_threshold_settings_with_validation(): void
    {
        // Reject enabled with 0 threshold
        $badResp = $this->actingAs($this->merchant)
            ->from("{$this->baseUrl}/admin/shipping")
            ->put("{$this->baseUrl}/admin/shipping/free-shipping-settings", [
                'enabled'   => true,
                'threshold' => 0,
            ]);

        $badResp->assertSessionHasErrors(['threshold']);

        // Save valid setting
        $okResp = $this->actingAs($this->merchant)
            ->put("{$this->baseUrl}/admin/shipping/free-shipping-settings", [
                'enabled'   => true,
                'threshold' => 1000,
            ]);

        $okResp->assertRedirect("{$this->baseUrl}/admin/shipping");
        $this->assertSame('1', Setting::get('free_shipping_enabled', '0', $this->tenant->id));
        $this->assertSame('1000', Setting::get('free_shipping_threshold', '0', $this->tenant->id));

        // Ensure another tenant is isolated
        $otherTenant = Tenant::create([
            'uuid'                => (string) \Illuminate\Support\Str::uuid(),
            'name'                => 'Other Store',
            'slug'                => 'otherstore',
            'status'              => 'active',
            'subscription_status' => 'active',
            'base_currency'       => 'EGP',
            'country_code'        => 'EG',
        ]);

        $svc = app(FreeShippingService::class);
        $this->assertTrue($svc->isEnabled($this->tenant));
        $this->assertFalse($svc->isEnabled($otherTenant));
    }

    public function test_public_settings_api_exposes_free_shipping_config(): void
    {
        Setting::set('free_shipping_enabled', '1', 'shipping', $this->tenant->id);
        Setting::set('free_shipping_threshold', '1000', 'shipping', $this->tenant->id);

        $response = $this->getJson("{$this->baseUrl}/public-api/settings");

        $response->assertOk()
            ->assertJsonPath('data.free_shipping_enabled', true)
            ->assertJsonPath('data.free_shipping_threshold', 1000);
    }

    public function test_checkout_and_api_orders_apply_free_shipping_threshold_and_respect_coupons(): void
    {
        Setting::set('free_shipping_enabled', '1', 'shipping', $this->tenant->id);
        Setting::set('free_shipping_threshold', '1000', 'shipping', $this->tenant->id);

        // 1) Below threshold (600 < 1000) -> charges 50 shipping
        $belowRes = $this->postJson("{$this->baseUrl}/api/orders", [
            'customer_name'    => 'عميل 1',
            'customer_phone'   => '01011111111',
            'customer_address' => 'عنوان تجريبي 1',
            'governorate_id'   => $this->governorate->id,
            'payment_method'   => 'cod',
            'items'            => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 600, 'qty' => 1],
            ],
        ]);

        $belowRes->assertOk();
        $belowOrder = Order::withoutGlobalScopes()->where('customer_phone', '01011111111')->firstOrFail();
        $this->assertSame(50.0, (float) $belowOrder->shipping_cost);
        $this->assertSame(650.0, (float) $belowOrder->total);

        // 2) Above threshold (1200 >= 1000) -> free shipping (0)
        $aboveRes = $this->postJson("{$this->baseUrl}/api/orders", [
            'customer_name'    => 'عميل 2',
            'customer_phone'   => '01022222222',
            'customer_address' => 'عنوان تجريبي 2',
            'governorate_id'   => $this->governorate->id,
            'payment_method'   => 'cod',
            'items'            => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 600, 'qty' => 2],
            ],
        ]);

        $aboveRes->assertOk();
        $aboveOrder = Order::withoutGlobalScopes()->where('customer_phone', '01022222222')->firstOrFail();
        $this->assertSame(0.0, (float) $aboveOrder->shipping_cost);
        $this->assertSame(1200.0, (float) $aboveOrder->total);

        // 3) Coupon reduces 1200 by 300 -> net 900 < 1000 -> charges shipping (50)
        Coupon::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'code'      => 'SAVE300',
            'type'      => 'fixed',
            'value'     => 300,
            'is_active' => true,
        ]);

        $couponRes = $this->postJson("{$this->baseUrl}/api/orders", [
            'customer_name'    => 'عميل 3',
            'customer_phone'   => '01033333333',
            'customer_address' => 'عنوان تجريبي 3',
            'governorate_id'   => $this->governorate->id,
            'payment_method'   => 'cod',
            'coupon_code'      => 'SAVE300',
            'items'            => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 600, 'qty' => 2],
            ],
        ]);

        $couponRes->assertOk();
        $couponOrder = Order::withoutGlobalScopes()->where('customer_phone', '01033333333')->firstOrFail();
        $this->assertSame(50.0, (float) $couponOrder->shipping_cost);
        $this->assertSame(950.0, (float) $couponOrder->total);

        // 4) Also test POST /checkout endpoint reaches free shipping at >= 1000
        $checkoutRes = $this->postJson("{$this->baseUrl}/checkout", [
            'customer_name'    => 'عميل 4',
            'customer_phone'   => '01044444444',
            'customer_address' => 'عنوان تجريبي 4',
            'governorate_id'   => $this->governorate->id,
            'payment_method'   => 'cod',
            'terms'            => true,
            'items'            => [
                ['id' => $this->product->id, 'name' => $this->product->name, 'price' => 600, 'qty' => 2],
            ],
        ]);

        $checkoutRes->assertOk();
        $checkoutOrder = Order::withoutGlobalScopes()->where('customer_phone', '01044444444')->firstOrFail();
        $this->assertSame(0.0, (float) $checkoutOrder->shipping_cost);
        $this->assertSame(1200.0, (float) $checkoutOrder->total);
    }

    public function test_free_shipping_service_converts_threshold_across_currencies(): void
    {
        $saTenant = Tenant::create([
            'uuid'                => (string) \Illuminate\Support\Str::uuid(),
            'name'                => 'Saudi Store',
            'slug'                => 'saudistore',
            'status'              => 'active',
            'subscription_status' => 'active',
            'base_currency'       => 'SAR',
            'country_code'        => 'SA',
            'enabled_currencies'  => ['SAR', 'USD'],
            'exchange_rates'      => ['USD' => 1, 'SAR' => 3.75, 'EGP' => 50],
        ]);

        Setting::set('free_shipping_enabled', '1', 'shipping', $saTenant->id);
        Setting::set('free_shipping_threshold', '375', 'shipping', $saTenant->id);

        $svc = app(FreeShippingService::class);
        $this->assertSame(375.0, $svc->getThresholdInCurrency($saTenant, 'SAR'));
        $this->assertSame(100.0, $svc->getThresholdInCurrency($saTenant, 'USD'));
        $this->assertTrue($svc->qualifiesForFreeShipping(100.0, $saTenant, 'USD'));
        $this->assertFalse($svc->qualifiesForFreeShipping(99.0, $saTenant, 'USD'));
        $this->assertSame(25.0, $svc->getAmountRemaining(75.0, $saTenant, 'USD'));
    }
}
