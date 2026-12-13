<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShippingGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shipping\Drivers\JntShippingDriver;
use App\Services\Shipping\ShippingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class JntTrackingAndWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $merchant;
    protected ShippingGateway $jntGateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->tenant = Tenant::create([
            'uuid'          => (string) Str::uuid(),
            'name'          => 'Deja Store',
            'slug'          => 'deja',
            'email'         => 'deja@ordersaif.test',
            'is_active'     => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $this->merchant = User::create([
            'tenant_id' => $this->tenant->id,
            'name'      => 'Deja Merchant',
            'email'     => 'merchant@deja.test',
            'password'  => bcrypt('password'),
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        $this->jntGateway = ShippingGateway::create([
            'tenant_id'   => $this->tenant->id,
            'provider'    => 'jnt',
            'is_active'   => true,
            'credentials' => [
                'customer_code' => 'J0086009084',
                'api_account'   => '123456789',
                'private_key'   => 'secret_private_key_123',
                'password'      => 'vippass',
                'is_sandbox'    => false,
            ],
        ]);
    }

    protected function makeOrderWithShipment(string $ref, string $tracking, string $orderStatus = 'shipped', string $shipmentStatus = 'created', ?int $tenantId = null): array
    {
        $tid = $tenantId ?? $this->tenant->id;

        $order = Order::create([
            'tenant_id'        => $tid,
            'reference_number' => $ref,
            'customer_name'    => 'عميل تجريبي',
            'customer_phone'   => '01012345678',
            'customer_address' => 'القاهرة',
            'governorate'      => 'القاهرة',
            'subtotal'         => 300,
            'shipping_cost'    => 50,
            'total'            => 350,
            'payment_method'   => 'cod',
            'payment_status'   => 'pending_cash',
            'status'           => $orderStatus,
            'is_unlocked'      => true,
            'items'            => [['id' => 1, 'name' => 'تيشيرت', 'price' => 300, 'quantity' => 1]],
        ]);

        $shipment = Shipment::create([
            'tenant_id'       => $tid,
            'order_id'        => $order->id,
            'provider'        => 'jnt',
            'tracking_number' => $tracking,
            'airway_bill_url' => "https://www.jtjms-eg.com/track?bills={$tracking}",
            'status'          => $shipmentStatus,
            'cost'            => 50,
        ]);

        return [$order, $shipment];
    }

    public function test_jnt_scan_status_mapping_handles_delivered_returned_and_failed_attempts(): void
    {
        $this->assertEquals('delivered', JntShippingDriver::mapScanToStatus('Sign', 'Delivered successfully'));
        $this->assertEquals('delivered', JntShippingDriver::mapScanToStatus('Signing scan', '【المعادي】【CA-AL Maadi BR】J&T courier completed the delivery.Received by【At the Bank】， If there is any problem or complaint, please dial branch‘s phone number：01033573900', 100));
        $this->assertEquals('delivered', JntShippingDriver::mapScanToStatus('快件签收', '客户已签收'));
        $this->assertEquals('delivered', JntShippingDriver::mapScanToStatus('تم التسليم', 'تم التوقيع من المستلم'));
        $this->assertEquals('returned', JntShippingDriver::mapScanToStatus('Return Sign', '退回签收', 111));
        $this->assertEquals('returned', JntShippingDriver::mapScanToStatus('Returned parcel scan', 'Return Scaned', 172));
        $this->assertEquals('returned', JntShippingDriver::mapScanToStatus('مرتجع', 'Returned to sender'));
        $this->assertEquals('cancelled', JntShippingDriver::mapScanToStatus('Cancel', 'Order cancelled'));
        $this->assertEquals('in_transit', JntShippingDriver::mapScanToStatus('Abnormal parcels scan', 'Fail to Receive，In case of doubt, please contact the J&T courier', 110));
        $this->assertEquals('in_transit', JntShippingDriver::mapScanToStatus('تعذر التسليم', 'لم يتم التسليم - لا يرد'));
        $this->assertEquals('picked_up', JntShippingDriver::mapScanToStatus('Pickup scan', 'picked up the shipment. If there is any problem or complaint', 10));
        $this->assertEquals('in_transit', JntShippingDriver::mapScanToStatus('Delivery scan', 'is delivering the shipment. If there is any problem or complaint', 94));
    }

    public function test_jnt_driver_track_batch_sorts_events_chronologically_and_detects_delivered(): void
    {
        Http::fake([
            'https://openapi.jtjms-eg.com/webopenplatformapi/api/logistics/trace' => Http::response([
                'code' => '1',
                'msg'  => 'success',
                'data' => [
                    [
                        'billCode' => 'JEG100001',
                        // Intentionally oldest-first to verify chronological sorting
                        'details'  => [
                            [
                                'scanTime' => '2026-12-12 09:00:00',
                                'scanType' => 'Pick up',
                                'desc'     => 'Picked up from merchant',
                                'scandata' => 'Talkha Hub',
                            ],
                            [
                                'scanTime' => '2026-12-13 15:30:00',
                                'scanType' => '快件签收',
                                'desc'     => 'Delivered successfully. Signed by receiver',
                                'scandata' => 'Cairo Hub',
                            ],
                        ],
                    ],
                    [
                        'billCode' => 'JEG100002',
                        'details'  => [
                            [
                                'scanTime' => '2026-12-13 11:00:00',
                                'scanType' => 'Deliver',
                                'desc'     => 'Out for delivery',
                                'scandata' => 'Giza Hub',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $driver = new JntShippingDriver();
        $results = $driver->trackBatch(['JEG100001', 'JEG100002'], $this->jntGateway);

        $this->assertEquals('delivered', $results['JEG100001']['status']);
        $this->assertEquals('in_transit', $results['JEG100002']['status']);
        $this->assertEquals('快件签收', $results['JEG100001']['events'][0]['raw_status']);

        Http::assertSent(function (HttpRequest $req) {
            $biz = json_decode($req['bizContent'] ?? '{}', true);
            return str_contains($req->url(), '/logistics/trace')
                && ($biz['billCodes'] ?? '') === 'JEG100001,JEG100002';
        });
    }

    public function test_sync_active_shipments_updates_delivered_jnt_orders_via_command_and_manager(): void
    {
        [$deliveredOrder, $deliveredShipment] = $this->makeOrderWithShipment('50001', 'JEG50001');
        [$transitOrder, $transitShipment] = $this->makeOrderWithShipment('50002', 'JEG50002');

        Http::fake([
            'https://openapi.jtjms-eg.com/webopenplatformapi/api/logistics/trace' => Http::response([
                'code' => '1',
                'data' => [
                    [
                        'billCode' => 'JEG50001',
                        'details'  => [
                            ['scanTime' => '2026-12-13 16:00:00', 'scanType' => 'Sign', 'desc' => 'Delivered'],
                        ],
                    ],
                    [
                        'billCode' => 'JEG50002',
                        'details'  => [
                            ['scanTime' => '2026-12-13 14:00:00', 'scanType' => 'Deliver', 'desc' => 'On delivery'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('shipments:sync-status')
            ->assertExitCode(0);

        $this->assertEquals('delivered', $deliveredShipment->fresh()->status);
        $this->assertEquals('delivered', $deliveredOrder->fresh()->status);

        $this->assertEquals('in_transit', $transitShipment->fresh()->status);
        $this->assertEquals('shipped', $transitOrder->fresh()->status);
    }

    public function test_signed_jnt_webhook_immediately_marks_order_delivered(): void
    {
        [$order, $shipment] = $this->makeOrderWithShipment('60001', 'JEG60001');

        $bizContent = json_encode([
            'billCode'     => 'JEG60001',
            'txlogisticId' => "ORD_{$order->id}_{$order->reference_number}",
            'details'      => [
                [
                    'scanTime' => '2026-12-13 18:00:00',
                    'scanType' => '快件签收',
                    'desc'     => 'Delivered to customer',
                    'scandata' => 'Nasr City',
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $digest = base64_encode(md5($bizContent . 'secret_private_key_123', true));

        $response = $this->withHeaders([
            'digest'     => $digest,
            'apiAccount' => '123456789',
        ])->post('/api/webhooks/jnt', [
            'bizContent' => $bizContent,
        ]);

        $response->assertStatus(200)
            ->assertJson(['code' => '1', 'succ' => true, 'processed' => 1]);

        $this->assertEquals('delivered', $shipment->fresh()->status);
        $this->assertEquals('delivered', $order->fresh()->status);
    }

    public function test_jnt_webhook_rejects_invalid_digest_signature(): void
    {
        [$order, $shipment] = $this->makeOrderWithShipment('60002', 'JEG60002');

        $bizContent = json_encode([
            'billCode' => 'JEG60002',
            'scanType' => 'Sign',
            'desc'     => 'Delivered',
        ]);

        $response = $this->withHeaders([
            'digest' => 'invalid_signature_value',
        ])->post('/api/webhooks/jnt', [
            'bizContent' => $bizContent,
        ]);

        $response->assertStatus(401)
            ->assertJson(['status' => 'INVALID_SIGNATURE']);

        $this->assertEquals('created', $shipment->fresh()->status);
        $this->assertEquals('shipped', $order->fresh()->status);
    }

    public function test_unsigned_jnt_webhook_verifies_authoritatively_via_jnt_trace_api(): void
    {
        [$order, $shipment] = $this->makeOrderWithShipment('60003', 'JEG60003');

        // Attacker sends fake unsigned "Sign" payload, but J&T live trace API says still in transit
        Http::fake([
            'https://openapi.jtjms-eg.com/webopenplatformapi/api/logistics/trace' => Http::response([
                'code' => '1',
                'data' => [
                    [
                        'billCode' => 'JEG60003',
                        'details'  => [
                            ['scanTime' => '2026-12-13 12:00:00', 'scanType' => 'Arrival', 'desc' => 'Arrived at hub'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/webhooks/jnt', [
            'billCode' => 'JEG60003',
            'scanType' => 'Sign',
        ]);

        $response->assertStatus(200);
        $this->assertEquals('in_transit', $shipment->fresh()->status);
        $this->assertEquals('shipped', $order->fresh()->status);
    }

    public function test_merchant_can_sync_single_shipment_and_bulk_sync_only_own_tenant_shipments(): void
    {
        [$order1, $shipment1] = $this->makeOrderWithShipment('70001', 'JEG70001');

        $otherTenant = Tenant::create([
            'uuid'      => (string) Str::uuid(),
            'name'      => 'Other Store',
            'slug'      => 'otherstore',
            'email'     => 'other@ordersaif.test',
            'is_active' => true,
        ]);
        ShippingGateway::create([
            'tenant_id'   => $otherTenant->id,
            'provider'    => 'jnt',
            'is_active'   => true,
            'credentials' => ['customer_code' => 'J999', 'api_account' => 'acc999', 'private_key' => 'pk999'],
        ]);
        [$otherOrder, $otherShipment] = $this->makeOrderWithShipment('70002', 'JEG70002', 'shipped', 'created', $otherTenant->id);

        Http::fake([
            'https://openapi.jtjms-eg.com/webopenplatformapi/api/logistics/trace' => Http::response([
                'code' => '1',
                'data' => [
                    [
                        'billCode' => 'JEG70001',
                        'details'  => [
                            ['scanTime' => '2026-12-13 19:00:00', 'scanType' => 'Delivered', 'desc' => 'Signed by customer'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        // Sync via merchant dashboard endpoint
        $syncResponse = $this->actingAs($this->merchant)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->postJson('http://deja.fastorder.test/admin/shipments/sync');

        $syncResponse->assertStatus(200)
            ->assertJson([
                'success'         => true,
                'checked_count'   => 1,
                'updated_count'   => 1,
                'delivered_count' => 1,
            ]);

        $this->assertEquals('delivered', $shipment1->fresh()->status);
        $this->assertEquals('delivered', $order1->fresh()->status);

        // Other tenant's shipment was untouched
        $this->assertEquals('created', $otherShipment->fresh()->status);
        $this->assertEquals('shipped', $otherOrder->fresh()->status);

        // Also test single track endpoint
        $trackResponse = $this->actingAs($this->merchant)
            ->withSession(['tenant_id' => $this->tenant->id])
            ->getJson("http://deja.fastorder.test/admin/shipments/{$shipment1->id}/track");

        $trackResponse->assertStatus(200)
            ->assertJson([
                'tracking_number' => 'JEG70001',
                'shipment_status' => 'delivered',
                'order_status'    => 'delivered',
            ]);
    }
}
