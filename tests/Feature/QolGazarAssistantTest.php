<?php

namespace Tests\Feature;

use App\Models\AiActionLog;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Banner;
use App\Models\BlacklistRecord;
use App\Models\Category;
use App\Models\ConversionApiPixel;
use App\Models\Coupon;
use App\Models\LandingPage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingGovernorate;
use App\Models\StoreRating;
use App\Models\SubscriptionReceipt;
use App\Models\SupportContact;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\QolGazarKnowledgeBase;
use App\Services\Ai\QolGazarService;
use App\Services\Ai\QolGazarToolExecutor;
use App\Services\Ai\VertexAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class QolGazarAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private User $merchantA;
    private Tenant $tenantB;
    private User $merchantB;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();

        $this->tenantA = Tenant::create([
            'uuid' => 'tenant-a-qolgazar-uuid',
            'name' => 'Store A',
            'slug' => 'storea',
            'country_code' => 'EG',
            'base_currency' => 'EGP',
            'wallet_currency' => 'EGP',
            'wallet_balance' => 100,
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $this->merchantA = User::factory()->create([
            'tenant_id' => $this->tenantA->id,
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        $this->tenantB = Tenant::create([
            'uuid' => 'tenant-b-qolgazar-uuid',
            'name' => 'Store B',
            'slug' => 'storeb',
            'country_code' => 'SA',
            'base_currency' => 'SAR',
            'wallet_currency' => 'EGP',
            'wallet_balance' => 50,
            'is_active' => true,
            'trial_ends_at' => now()->addMonth(),
        ]);

        $this->merchantB = User::factory()->create([
            'tenant_id' => $this->tenantB->id,
            'user_type' => 'merchant',
            'is_active' => true,
        ]);

        $this->superAdmin = User::factory()->create([
            'tenant_id' => null,
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
    }

    private function bindTenant(Tenant $tenant): void
    {
        session(['tenant_id' => $tenant->id]);
        config(['tenant.id' => $tenant->id]);
        app()->bind(Tenant::class, fn () => $tenant);
    }

    private function merchantUrl(Tenant $tenant, string $path): string
    {
        $host = parse_url((string) config('app.url', 'http://ordersaif.test'), PHP_URL_HOST) ?: 'ordersaif.test';
        $host = str_starts_with($host, 'app.') ? substr($host, 4) : $host;

        return "http://{$tenant->slug}.{$host}{$path}";
    }

    private function superAdminUrl(string $path): string
    {
        $host = parse_url((string) config('app.url', 'http://app.ordersaif.test'), PHP_URL_HOST) ?: 'app.ordersaif.test';
        $host = str_starts_with($host, 'app.') ? $host : "app.{$host}";

        return "http://{$host}{$path}";
    }

    public function test_tenant_isolation_for_tools_and_endpoints(): void
    {
        $catB = Category::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'B Category',
            'name_ar' => 'قسم ب',
        ]);

        $prodB = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'category_id' => $catB->id,
            'name' => 'Secret B Product',
            'price' => 500,
            'price_after' => 500,
            'stock' => 10,
        ]);

        $couponB = Coupon::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'code' => 'BSECRET10',
            'type' => 'percentage',
            'value' => 10,
            'is_active' => true,
        ]);

        $orderB = Order::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'reference_number' => '99881',
            'customer_name' => 'عميل ب',
            'customer_phone' => '0551234567',
            'governorate' => 'الرياض',
            'customer_address' => 'حي العليا',
            'items' => [],
            'subtotal' => 500,
            'shipping_cost' => 25,
            'total' => 525,
            'status' => 'pending',
            'payment_method' => 'cod',
        ]);

        $convA = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);

        $convB = AiConversation::create([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $this->merchantB->id,
            'status' => 'active',
        ]);

        $msgB = AiMessage::create([
            'conversation_id' => $convB->id,
            'tenant_id' => $this->tenantB->id,
            'role' => 'assistant',
            'content' => 'رد لمتجر ب',
        ]);

        $logB = AiActionLog::create([
            'conversation_id' => $convB->id,
            'message_id' => $msgB->id,
            'tenant_id' => $this->tenantB->id,
            'user_id' => $this->merchantB->id,
            'action_type' => 'update_order_status',
            'entity_type' => 'Order',
            'entity_id' => $orderB->id,
            'summary' => 'تعديل طلب ب',
            'status' => 'pending_confirmation',
            'requires_confirmation' => true,
            'payload' => ['order_id' => $orderB->id, 'status' => 'confirmed'],
        ]);

        $executor = app(QolGazarToolExecutor::class);

        $this->assertSame(0, $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'search_products', ['query' => 'Secret B'])['result']['count']);
        $this->assertNotContains($catB->id, collect($executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'list_categories', [])['result']['categories'])->pluck('id')->all());
        $this->assertSame(0, $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'list_coupons', [])['result']['count']);
        $this->assertSame(0, $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'search_orders', ['query' => '99881'])['result']['count']);

        $this->assertArrayHasKey('error', $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'update_product', ['product_id' => $prodB->id, 'price' => 1])['result']);
        $this->assertSame(500, (int) $prodB->fresh()->price);

        $this->assertArrayHasKey('error', $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'update_coupon', ['coupon_id' => $couponB->id, 'value' => 99])['result']);
        $this->assertSame(10, (int) $couponB->fresh()->value);

        $this->assertArrayHasKey('error', $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'update_order_status', ['order_id' => $orderB->id, 'status' => 'cancelled'])['result']);
        $this->assertSame('pending', $orderB->fresh()->status);

        $this->bindTenant($this->tenantA);
        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, "/admin/ai-assistant/actions/{$logB->id}/confirm"))
            ->assertStatus(403);
        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, "/admin/ai-assistant/actions/{$logB->id}/cancel"))
            ->assertStatus(403);
        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, "/admin/ai-assistant/messages/{$msgB->id}/rate"), ['rating' => 'helpful'])
            ->assertStatus(403);

        $this->assertSame('pending_confirmation', $logB->fresh()->status);
        $this->assertNull($msgB->fresh()->rating);
    }

    public function test_bulk_delete_blocked_upload_path_isolated_and_default_banner_protected(): void
    {
        $executor = app(QolGazarToolExecutor::class);
        foreach (collect($executor->getToolDeclarations())->pluck('name') as $name) {
            $this->assertStringNotContainsString('bulk_delete', $name);
        }

        $convA = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);

        $this->assertArrayHasKey('error', $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'bulk_delete_products', ['apply_to_all' => true])['result']);

        // Reject cross-tenant / traversal image paths when creating product
        $res = $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'create_product', [
            'name' => 'منتج محمي',
            'price' => 250,
            'main_image_path' => "ai-uploads/{$this->tenantB->id}/hack.jpg",
        ]);
        $this->assertTrue($res['result']['pending_confirmation']);
        $executor->executeConfirmedAction($this->tenantA, $res['action_log']);

        $created = Product::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->where('name', 'منتج محمي')->first();
        $this->assertNotNull($created);
        $this->assertNull($created->main_image_path);

        // Protect default banner file on delete
        Storage::fake('public');
        Storage::disk('public')->put('banners/default_banner_1.jpg', 'shared-banner-data');
        $banner = Banner::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->where('image_path', 'banners/default_banner_1.jpg')->first();
        $this->assertNotNull($banner);

        $delRes = $executor->executeTool($this->tenantA, $this->merchantA, $convA->id, null, 'delete_banner', ['banner_id' => $banner->id]);
        $executor->executeConfirmedAction($this->tenantA, $delRes['action_log']);
        $this->assertNull(Banner::withoutGlobalScopes()->find($banner->id));
        Storage::disk('public')->assertExists('banners/default_banner_1.jpg');
    }

    public function test_confirmation_lifecycle_arabic_search_bulk_updates_and_reports(): void
    {
        $executor = app(QolGazarToolExecutor::class);
        $conv = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);

        // Create category & product with Arabic normalization and price tiers
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->first();
        $pRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_product', [
            'name' => 'طقم صلاة وهدايا فاخر',
            'price' => 400,
            'category_id' => $cat->id,
            'sizes' => ['L', 'XL'],
            'description' => "**خامة ممتازة**\n# توصيل سريع",
            'price_tiers' => [['min_qty' => 2, 'price' => 700], ['min_qty' => 3, 'price' => 1300]],
        ]);
        $this->assertNotEmpty($pRes['result']['warnings']);
        $this->assertSame(0, Product::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->count());

        $executor->executeConfirmedAction($this->tenantA, $pRes['action_log']);
        $product = Product::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->first();
        $this->assertNotNull($product);
        $this->assertSame(400, (int) $product->price);
        $this->assertSame(400, (int) $product->price_after);
        $this->assertStringNotContainsString('**', (string) $product->description);

        // Smart Arabic search (ه instead of ة)
        $search = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'search_products', ['query' => 'طقم صلاه']);
        $this->assertSame(1, $search['result']['count']);
        $this->assertSame($product->id, $search['result']['products'][0]['id']);

        // Bulk discount preserves price_before and updates price_after
        $bulkRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'bulk_update_products', [
            'category_id' => $cat->id,
            'discount_percentage' => 25,
        ]);
        $executor->executeConfirmedAction($this->tenantA, $bulkRes['action_log']);
        $product->refresh();
        $this->assertSame(300, (int) $product->price);
        $this->assertSame(300, (int) $product->price_after);
        $this->assertSame(400, (int) $product->price_before);

        // Coupon & order quote calculation
        $coupRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_coupon', [
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => 10,
        ]);
        $executor->executeConfirmedAction($this->tenantA, $coupRes['action_log']);

        $quote = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'calculate_order_quote', [
            'product_id' => $product->id,
            'quantity' => 2,
            'coupon_code' => 'SAVE10',
            'governorate' => 'القاهرة',
        ])['result'];
        $this->assertSame(700, $quote['subtotal']);
        $this->assertSame(70, $quote['discount']);
        $this->assertSame(65, $quote['shipping_cost']);
        $this->assertSame(695.0, (float) $quote['total']);

        // Sales & revenue report (excluding cancelled)
        Order::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'reference_number' => '10001',
            'customer_name' => 'أحمد',
            'customer_phone' => '01011112222',
            'governorate' => 'القاهرة',
            'customer_address' => 'مدينة نصر',
            'items' => [],
            'subtotal' => 500,
            'shipping_cost' => 65,
            'discount' => 50,
            'total' => 515,
            'status' => 'confirmed',
            'payment_method' => 'cod',
        ]);
        Order::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'reference_number' => '10002',
            'customer_name' => 'سامي',
            'customer_phone' => '01033334444',
            'governorate' => 'الجيزة',
            'customer_address' => 'الدقي',
            'items' => [],
            'subtotal' => 300,
            'shipping_cost' => 65,
            'total' => 365,
            'status' => 'cancelled',
            'payment_method' => 'cod',
        ]);

        $report = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'get_sales_and_revenue_report', ['period' => 'today'])['result'];
        $this->assertSame(2, $report['total_orders']);
        $this->assertSame(1, $report['cancelled_orders_count']);
        $this->assertSame(515.0, (float) $report['total_sales_excluding_cancelled']);

        // Saudi tenant currency & regions awareness
        $saGovs = $executor->executeTool($this->tenantB, $this->merchantB, $conv->id, null, 'list_shipping_governorates', [])['result'];
        $this->assertSame('SAR', $saGovs['currency']);
        $this->assertContains('الرياض', collect($saGovs['governorates'])->pluck('name')->all());
    }

    public function test_theme_capi_autoconfirm_blacklist_ratings_wallet_and_landing_page_tools(): void
    {
        $executor = app(QolGazarToolExecutor::class);
        $conv = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);

        // Conversion API hides raw access_token in logs
        $capiRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'upsert_conversion_api_pixel', [
            'platform' => 'meta',
            'pixel_id' => '123456789012345',
            'access_token' => 'EAAGSECRETTOKEN99999999',
            'also_save_store_pixel' => true,
        ]);
        $this->assertStringNotContainsString('EAAGSECRETTOKEN99999999', json_encode($capiRes['action_log']->after_data));
        $executor->executeConfirmedAction($this->tenantA, $capiRes['action_log']);
        $this->assertDatabaseHas('conversion_api_pixels', ['tenant_id' => $this->tenantA->id, 'platform' => 'facebook', 'pixel_id' => '123456789012345']);

        // Auto-confirm rejects enable if wallet balance < 3
        $this->tenantA->update(['wallet_balance' => 1]);
        $acFail = $executor->executeTool($this->tenantA->fresh(), $this->merchantA, $conv->id, null, 'update_auto_confirm_settings', ['enabled' => true]);
        $this->assertArrayHasKey('error', $acFail['result']);

        $this->tenantA->update(['wallet_balance' => 50]);
        $acOk = $executor->executeTool($this->tenantA->fresh(), $this->merchantA, $conv->id, null, 'update_auto_confirm_settings', ['enabled' => true, 'wait_hours' => 6]);
        $executor->executeConfirmedAction($this->tenantA->fresh(), $acOk['action_log']);
        $this->assertTrue((bool) Setting::get('auto_confirm_enabled', false, $this->tenantA->id));

        // Theme update & revert
        $themeRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_store_theme', ['primary_color' => '#112233']);
        $executor->executeConfirmedAction($this->tenantA, $themeRes['action_log']);
        $this->assertSame('#112233', Setting::get('primary_color', null, $this->tenantA->id));

        $revRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'revert_store_theme', []);
        $executor->executeConfirmedAction($this->tenantA, $revRes['action_log']);
        $this->assertNotSame('#112233', Setting::get('primary_color', null, $this->tenantA->id));

        // Blacklist add & remove
        $blAdd = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'add_blacklist_record', ['type' => 'phone', 'value' => '01000009999', 'reason' => 'سبام']);
        $executor->executeConfirmedAction($this->tenantA, $blAdd['action_log']);
        $this->assertDatabaseHas('blacklist_records', ['tenant_id' => $this->tenantA->id, 'value' => '01000009999']);

        // Store rating hide
        $rating = StoreRating::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'rating_products' => 5,
            'rating_shipping' => 5,
            'rating_service' => 5,
            'comment' => 'ممتاز',
            'is_visible' => true,
        ]);
        $rtRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_store_rating', ['rating_id' => $rating->id, 'is_visible' => false]);
        $executor->executeConfirmedAction($this->tenantA, $rtRes['action_log']);
        $this->assertFalse((bool) $rating->fresh()->is_visible);

        // Wallet deposit receipt requires min 300 EGP
        $wFail = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'submit_wallet_deposit', [
            'amount' => 100,
            'payment_method' => 'vodafone_cash',
            'payment_reference' => '01012345678',
            'receipt_path' => "ai-uploads/{$this->tenantA->id}/receipt.jpg",
        ]);
        $this->assertArrayHasKey('error', $wFail['result']);

        $wOk = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'submit_wallet_deposit', [
            'amount' => 500,
            'payment_method' => 'vodafone_cash',
            'payment_reference' => '01012345678',
            'receipt_path' => "ai-uploads/{$this->tenantA->id}/receipt.jpg",
        ]);
        $executor->executeConfirmedAction($this->tenantA, $wOk['action_log']);
        $this->assertSame(1, SubscriptionReceipt::where('tenant_id', $this->tenantA->id)->where('amount', 500)->count());

        // Landing page creation
        $lpRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_landing_page', ['title' => 'عرض الشتاء', 'template' => 'countdown']);
        $executor->executeConfirmedAction($this->tenantA, $lpRes['action_log']);
        $this->assertSame(1, LandingPage::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->count());

        // Domain slug change
        $domRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_store_domain', ['slug' => 'newstorea']);
        $executor->executeConfirmedAction($this->tenantA, $domRes['action_log']);
        $this->assertSame('newstorea', $this->tenantA->fresh()->slug);
    }

    public function test_voice_note_limits_rate_limit_and_ai_failure_rollback(): void
    {
        $this->bindTenant($this->tenantA);
        RateLimiter::clear("qolgazar:msg:{$this->tenantA->id}:{$this->merchantA->id}");

        SupportContact::create([
            'type' => 'whatsapp',
            'title' => 'دعم أوردر سيف',
            'phone_number' => '01000000001',
            'whatsapp_message' => 'مرحباً دعم أوردر سيف',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $stateRes = $this->actingAs($this->merchantA)
            ->getJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/state'))
            ->assertOk();
        $this->assertStringContainsString('https://wa.me/201000000001', (string) $stateRes->json('support_whatsapp_url'));
        $this->assertStringContainsString($this->tenantA->getStoreUrl(), urldecode((string) $stateRes->json('support_whatsapp_url')));

        // SecurityHeaders allows microphone=(self)
        $headerVal = (string) $stateRes->headers->get('Permissions-Policy');
        $this->assertStringContainsString('microphone=(self)', $headerVal);
        $this->assertStringContainsString("media-src 'self' blob: data:", (string) $stateRes->headers->get('Content-Security-Policy'));

        // Voice note success
        $mockVertex = Mockery::mock(VertexAiService::class);
        $mockVertex->shouldReceive('transcribeAudio')->once()->andReturn(['success' => true, 'text' => 'إيه أخبار متجري؟', 'latency_ms' => 100, 'error' => null]);
        $mockVertex->shouldReceive('generateContent')->once()->andReturn([
            'success' => true,
            'text' => 'متجرك زي الفل!',
            'function_calls' => [],
            'raw_parts' => [['text' => 'متجرك زي الفل!']],
            'tokens_in' => 20,
            'tokens_out' => 10,
            'model_used' => 'gemini-2.5-flash',
            'latency_ms' => 80,
            'error' => null,
        ]);
        $this->app->instance(VertexAiService::class, $mockVertex);

        $audio = UploadedFile::fake()->createWithContent('voice.webm', 'fake-audio');
        $this->actingAs($this->merchantA)
            ->post($this->merchantUrl($this->tenantA, '/admin/ai-assistant/message'), ['audio' => $audio], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('user_message.content', '🎤 إيه أخبار متجري؟')
            ->assertJsonPath('assistant_message.content', 'متجرك زي الفل!');

        // Conversation limit enforcement & new conversation closes old
        Setting::setGlobal('ai_max_messages_per_conversation', '1', 'ai');
        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/message'), ['message' => 'زيادة عن الحد'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'conversation_limit_reached');

        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/new'))
            ->assertOk()
            ->assertJsonPath('conversation', null);
        $this->assertSame(1, AiConversation::where('tenant_id', $this->tenantA->id)->where('status', 'closed')->count());
    }

    public function test_ai_failure_rolls_back_user_message_and_does_not_consume_quota(): void
    {
        $this->bindTenant($this->tenantA);
        RateLimiter::clear("qolgazar:msg:{$this->tenantA->id}:{$this->merchantA->id}");

        $failVertex = Mockery::mock(VertexAiService::class);
        $failVertex->shouldReceive('generateContent')->once()->andReturn([
            'success' => false,
            'text' => '',
            'function_calls' => [],
            'raw_parts' => [],
            'tokens_in' => null,
            'tokens_out' => null,
            'model_used' => 'gemini-2.5-flash',
            'latency_ms' => 100,
            'error' => 'Simulated outage',
        ]);
        $this->app->instance(VertexAiService::class, $failVertex);

        $beforeCount = AiMessage::where('tenant_id', $this->tenantA->id)->count();
        $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/message'), ['message' => 'رسالة وقت العطل'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_unavailable');

        $this->assertSame($beforeCount, AiMessage::where('tenant_id', $this->tenantA->id)->count());
        $this->assertSame(0, AiConversation::where('tenant_id', $this->tenantA->id)->count());
    }

    public function test_vertex_service_normalizes_empty_args_and_falls_back_across_regions(): void
    {
        $service = app(VertexAiService::class);
        $method = new \ReflectionMethod(VertexAiService::class, 'normalizeContentsForVertex');
        $method->setAccessible(true);

        $normalized = $method->invoke($service, [
            ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'list_coupons', 'args' => []]]]],
            ['role' => 'user', 'parts' => [['functionResponse' => ['name' => 'list_coupons', 'response' => []]]]],
        ]);
        $json = json_encode($normalized);
        $this->assertStringContainsString('"args":{}', $json);
        $this->assertStringContainsString('"response":{}', $json);

        // Multi-region fallback on 503
        Cache::put('vertex_ai_oauth_access_token', 'fake-token', 3000);
        config([
            'services.vertex_ai.location' => 'global',
            'services.vertex_ai.fallback_locations' => ['us-central1'],
            'services.vertex_ai.model' => 'gemini-2.5-flash',
            'services.vertex_ai.fallback_model' => 'gemini-2.5-flash',
        ]);

        Http::fake([
            'https://aiplatform.googleapis.com/*' => Http::response(['error' => 'overloaded'], 503),
            'https://us-central1-aiplatform.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'رد من المنطقة الاحتياطية']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
            ], 200),
        ]);

        $res = $service->generateContent('system', [['role' => 'user', 'parts' => [['text' => 'مرحبا']]]]);
        $this->assertTrue($res['success']);
        $this->assertSame('رد من المنطقة الاحتياطية', $res['text']);
    }

    public function test_nav_link_extraction_and_internal_term_sanitization(): void
    {
        $service = app(QolGazarService::class);
        [$cleaned, $links] = $service->extractNavLinks("تمام يا فندم (ai-uploads/1/a.jpg)\n[CONFIRM:12]\nprice_before\n[[NAV:/admin/products|المنتجات]]");

        $this->assertStringNotContainsString('ai-uploads/', $cleaned);
        $this->assertStringNotContainsString('[CONFIRM:12]', $cleaned);
        $this->assertStringNotContainsString('price_before', $cleaned);
        $this->assertCount(1, $links);
        $this->assertSame('/admin/products', $links[0]['url']);
        $this->assertSame('المنتجات', $links[0]['label']);

        $kb = app(QolGazarKnowledgeBase::class);
        $prompt = $kb->buildSystemInstruction($this->tenantB, $this->merchantB, '/admin/orders');
        $this->assertStringContainsString('قول جزر', $prompt);
        $this->assertStringContainsString('SAR', $prompt);
    }

    public function test_super_admin_monitor_settings_and_merchant_forbidden(): void
    {
        $conv = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'closed',
            'title' => 'محادثة قول جزر للمراقبة',
            'message_count' => 2,
        ]);

        $msg = AiMessage::create([
            'conversation_id' => $conv->id,
            'tenant_id' => $this->tenantA->id,
            'role' => 'assistant',
            'content' => 'أهلاً بك من قول جزر',
            'rating' => 'helpful',
        ]);

        AiActionLog::create([
            'conversation_id' => $conv->id,
            'message_id' => $msg->id,
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'action_type' => 'create_category',
            'entity_type' => 'Category',
            'entity_id' => 1,
            'summary' => 'إنشاء قسم',
            'status' => 'executed',
            'requires_confirmation' => true,
        ]);

        // Merchant cannot access Super Admin monitor
        $this->actingAs($this->merchantA)
            ->get($this->superAdminUrl('/ai-assistant'))
            ->assertStatus(403);

        // Super Admin can view monitor, conversation JSON, and update limits
        $this->actingAs($this->superAdmin)
            ->get($this->superAdminUrl('/ai-assistant'))
            ->assertOk();

        $this->actingAs($this->superAdmin)
            ->getJson($this->superAdminUrl("/ai-assistant/conversations/{$conv->id}"))
            ->assertOk()
            ->assertJsonPath('id', $conv->id)
            ->assertJsonCount(1, 'messages')
            ->assertJsonCount(1, 'action_logs');

        $this->actingAs($this->superAdmin)
            ->post($this->superAdminUrl('/ai-assistant/settings'), [
                'max_messages_per_conversation' => 30,
                'daily_message_limit' => 200,
            ])
            ->assertRedirect();

        $this->assertSame('30', Setting::getGlobal('ai_max_messages_per_conversation'));
        $this->assertSame('200', Setting::getGlobal('ai_daily_message_limit'));
    }
}
