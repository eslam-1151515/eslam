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

        // Conversion API tokens are never accepted in chat (safe-routing to the settings page)
        $capiRes = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'upsert_conversion_api_pixel', [
            'platform' => 'meta',
            'pixel_id' => '123456789012345',
            'access_token' => 'EAAGSECRETTOKEN99999999',
            'also_save_store_pixel' => true,
        ]);
        $this->assertArrayHasKey('error', $capiRes['result']);
        $this->assertNull($capiRes['action_log']);
        $this->assertStringNotContainsString('EAAGSECRETTOKEN99999999', json_encode($capiRes['result']));
        $this->assertDatabaseMissing('conversion_api_pixels', ['tenant_id' => $this->tenantA->id, 'pixel_id' => '123456789012345']);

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

    public function test_public_api_normalizes_colors_images_store_name_and_hides_fake_visitors(): void
    {
        $this->bindTenant($this->tenantA);
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->first();
        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'category_id' => $cat->id,
            'name' => 'هودي اختبار متغيرات',
            'price' => 700,
            'price_after' => 700,
            'price_before' => 0,
            'stock' => 28,
            'sizes' => ['M', 'L'],
            'colors' => [
                ['name' => 'أحمر', 'image' => 'ai-uploads/1/red.png'],
                ['name' => 'أسود', 'image' => 'ai-uploads/1/black.png'],
            ],
            'variants_stock' => [
                ['size' => 'M', 'color' => 'أحمر', 'qty' => 10, 'price' => 700],
            ],
            'shipping_type' => 'governorate',
        ]);

        $res = $this->getJson($this->merchantUrl($this->tenantA, "/public-api/products/{$product->id}"))
            ->assertOk();

        $this->assertSame(['أحمر', 'أسود'], array_column($res->json('data.colors'), 'name'));
        $this->assertStringContainsString('red.png', (string) $res->json('data.colors.0.image'));
        $this->assertStringContainsString('black.png', (string) $res->json('data.colors.1.image'));
        $this->assertNotNull($res->json('data.image_url'));
        $this->assertStringContainsString('red.png', (string) $res->json('data.image_url'));
        $this->assertCount(1, $res->json('data.images'));
        $this->assertNull($res->json('data.price_before'));

        $settingsRes = $this->getJson($this->merchantUrl($this->tenantA, '/public-api/settings'))
            ->assertOk();
        $this->assertSame('Store A', $settingsRes->json('data.store_name'));
        $this->assertFalse((bool) $settingsRes->json('data.show_fake_visitors'));
        $this->assertFalse((bool) $settingsRes->json('data.show_countdown_timer'));
    }

    public function test_bugs_2_to_11_single_search_guards_cover_duplicates_variants_and_version(): void
    {
        $executor = app(QolGazarToolExecutor::class);
        $service = app(QolGazarService::class);
        $conv = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->first();

        // Bug 2: Exact single product update succeeds even with sibling products sharing keywords
        $red = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'تيشيرت اختبار أحمر 1222', 'price' => 450, 'price_after' => 450, 'stock' => 20,
        ]);
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'تيشيرت اختبار أزرق 1222', 'price' => 500, 'price_after' => 500, 'stock' => 15,
        ]);

        $updExact = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_product', [
            'product_name' => 'تيشيرت اختبار أحمر 1222', 'price' => 475,
        ]);
        $this->assertTrue($updExact['result']['pending_confirmation'] ?? false);

        // Colloquial search ("التيشيرت الاحمر بتاع الاختبار 1222")
        $updColloq = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_product', [
            'product_name' => 'التيشيرت الاحمر بتاع الاختبار 1222', 'stock' => 18,
        ]);
        $this->assertTrue($updColloq['result']['pending_confirmation'] ?? false);

        // Bug 5: Duplicate product/category/main_category detection
        $dupProd = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_product', [
            'name' => 'تيشيرت اختبار أحمر 1222', 'price' => 450, 'category_id' => $cat->id,
        ]);
        $this->assertTrue($dupProd['result']['duplicate_detected'] ?? false);
        $this->assertNull($dupProd['action_log']);

        $dupCat = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_category', [
            'name' => $cat->name_ar ?: $cat->name,
        ]);
        $this->assertTrue($dupCat['result']['duplicate_detected'] ?? false);

        $dupMain = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_main_category', [
            'name' => 'ملابس',
        ]);
        $this->assertTrue($dupMain['result']['duplicate_detected'] ?? false);

        // Bug 6: Variants with 'stock' key sum to 28, color_images set main_image_path & ProductImage, unit_price tier normalized
        $hoodieStage = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_product', [
            'name' => 'هودي جديد 1222',
            'price' => 700,
            'category_id' => $cat->id,
            'sizes' => ['M', 'L'],
            'colors' => ['أحمر', 'أسود'],
            'color_images' => [
                ['color' => 'أحمر', 'image_path' => "ai-uploads/{$this->tenantA->id}/h_red.png"],
                ['color' => 'أسود', 'image_path' => "ai-uploads/{$this->tenantA->id}/h_black.png"],
            ],
            'variants_stock' => [
                ['size' => 'M', 'color' => 'أحمر', 'stock' => 10, 'price' => 700],
                ['size' => 'M', 'color' => 'أسود', 'stock' => 8, 'price' => 720],
                ['size' => 'L', 'color' => 'أحمر', 'stock' => 6, 'price' => 750],
                ['size' => 'L', 'color' => 'أسود', 'stock' => 4, 'price' => 780],
            ],
            'price_tiers' => [['min_qty' => 2, 'unit_price' => 650]],
        ]);
        $executor->executeConfirmedAction($this->tenantA, $hoodieStage['action_log']);
        $hoodie = Product::withoutGlobalScopes()->where('name', 'هودي جديد 1222')->first();
        $this->assertSame(28, (int) $hoodie->stock);
        $this->assertSame(['أحمر', 'أسود'], $hoodie->colors);
        $this->assertSame("ai-uploads/{$this->tenantA->id}/h_red.png", $hoodie->main_image_path);
        $this->assertSame(2, $hoodie->images()->count());
        $this->assertSame(1300, (int) $hoodie->price_tiers[0]['price']);

        // Bug 7: Non-existent category_name never silently falls back to wrong category
        $badCatStage = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_product', [
            'name' => 'منتج قسم غلط', 'price' => 100, 'category_name' => 'قسم غير موجود نهائياً',
        ]);
        $this->assertArrayHasKey('error', $badCatStage['result']);
        $this->assertNull($badCatStage['action_log']);

        // Bug 4: Cover updates banner ONLY without touching logo
        Setting::set('logo', "ai-uploads/{$this->tenantA->id}/mylogo.png", 'general', $this->tenantA->id);
        $this->tenantA->update(['logo' => "ai-uploads/{$this->tenantA->id}/mylogo.png"]);
        $coverStage = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_store_cover', [
            'image_path' => "ai-uploads/{$this->tenantA->id}/mycover.png",
        ]);
        $executor->executeConfirmedAction($this->tenantA, $coverStage['action_log']);
        $this->assertSame("ai-uploads/{$this->tenantA->id}/mylogo.png", Setting::get('logo', null, $this->tenantA->id));
        $firstBanner = Banner::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->orderBy('order')->orderBy('id')->first();
        $this->assertSame("ai-uploads/{$this->tenantA->id}/mycover.png", $firstBanner->image_path);

        // Bug 8: delete_store_logo removes logo only
        $delLogoStage = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'delete_store_logo', []);
        $executor->executeConfirmedAction($this->tenantA, $delLogoStage['action_log']);
        $this->assertNull($this->tenantA->fresh()->logo);

        // Bug 10: extractNavLinks strips internal IDs & upload paths
        [$cleaned] = $service->extractNavLinks('المنتج (ID: 809) وصورته ai-uploads/59/img_abc123.png');
        $this->assertStringNotContainsString('ID: 809', $cleaned);
        $this->assertStringNotContainsString('ai-uploads/', $cleaned);

        // Bug 3: Stale pending confirmation cards are auto-cancelled on new user message
        $this->assertSame('pending_confirmation', $updExact['action_log']->fresh()->status);
        $mockVertex = Mockery::mock(VertexAiService::class);
        $mockVertex->shouldReceive('generateContent')->once()->andReturn([
            'success' => true, 'text' => 'تمام!', 'function_calls' => [], 'raw_parts' => [['text' => 'تمام!']],
            'tokens_in' => 10, 'tokens_out' => 5, 'model_used' => 'gemini-2.5-flash', 'latency_ms' => 50, 'error' => null,
        ]);
        $this->app->instance(VertexAiService::class, $mockVertex);
        $this->bindTenant($this->tenantA);
        $msgRes = $this->actingAs($this->merchantA)
            ->postJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/message'), ['message' => 'مرحبا'])
            ->assertOk();
        $this->assertSame(QolGazarService::VERSION, $msgRes->json('version'));
        $this->assertContains($updExact['action_log']->id, $msgRes->json('superseded_action_ids'));
        $this->assertSame('cancelled', $updExact['action_log']->fresh()->status);
        $this->assertSame('cancelled', $updColloq['action_log']->fresh()->status);
    }

    public function test_v120_duplicates_disambiguation_validation_compound_plan_and_leak_scrubbing(): void
    {
        $executor = app(QolGazarToolExecutor::class);
        $service = app(QolGazarService::class);
        $conv = AiConversation::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->merchantA->id,
            'status' => 'active',
        ]);
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $this->tenantA->id)->first();

        // Two real duplicates: one with image + price_before, one without
        $withImg = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'تيشيرت مكرر 1222', 'price' => 460, 'price_after' => 460, 'price_before' => 600, 'stock' => 20,
            'main_image_path' => "ai-uploads/{$this->tenantA->id}/dup.png",
        ]);
        $noImg = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'تيشيرت مكرر 1222', 'price' => 460, 'price_after' => 460, 'stock' => 20,
        ]);

        // 3) Ambiguity returns a numbered list with real distinguishing features and no raw ids
        $amb = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_product', [
            'product_name' => 'تيشيرت مكرر 1222', 'price' => 999,
        ]);
        $this->assertNull($amb['action_log']);
        $cands = $amb['result']['candidates'];
        $this->assertCount(2, $cands);
        $this->assertSame([1, 2], array_column($cands, 'choice_number'));
        $this->assertArrayNotHasKey('product_id', $cands[0]);
        $this->assertSame('بصورة', $cands[0]['image']);
        $this->assertSame('من غير صورة', $cands[1]['image']);
        $this->assertSame(600, $cands[0]['price_before']);

        // Picking number 2 stages ONLY the second copy; changing the mind (999 -> 480) uses the last value
        $pick = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_product', [
            'product_name' => 'تيشيرت مكرر 1222', 'choice_number' => 2, 'price' => 480,
        ]);
        $this->assertTrue($pick['result']['pending_confirmation'] ?? false);
        $executor->executeConfirmedAction($this->tenantA, $pick['action_log']);
        $this->assertSame(480, (int) $noImg->fresh()->price);
        $this->assertSame(460, (int) $withImg->fresh()->price);

        // Distinguishing by has_image on delete
        $del = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'delete_product', [
            'product_name' => 'تيشيرت مكرر 1222', 'has_image' => true,
        ]);
        $this->assertTrue($del['result']['pending_confirmation'] ?? false);
        $this->assertSame($withImg->id, (int) $del['action_log']->entity_id);

        // 5) 150% coupon and price_before <= price are rejected (no card, no partial save)
        $coupon = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_coupon', [
            'code' => 'BIG150', 'type' => 'percentage', 'value' => 150,
        ]);
        $this->assertArrayHasKey('error', $coupon['result']);
        $this->assertNull($coupon['action_log']);

        $badBefore = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'update_product', [
            'product_name' => 'تيشيرت مكرر 1222', 'choice_number' => 1, 'price' => 250, 'price_before' => 200,
        ]);
        $this->assertArrayHasKey('error', $badBefore['result']);
        $this->assertNull($badBefore['action_log']);

        // 10) Variant product without a base price takes the lowest combination price
        $hoodie = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_product', [
            'name' => 'هودي بلا سعر أساسي', 'category_id' => $cat->id,
            'sizes' => ['M'], 'colors' => ['أحمر'],
            'variants_stock' => [['size' => 'M', 'color' => 'أحمر', 'stock' => 5, 'price' => 700]],
        ]);
        $this->assertTrue($hoodie['result']['pending_confirmation'] ?? false);
        $this->assertSame(700, (int) $hoodie['action_log']->payload['price']);

        // 8) Conversion API tokens are refused in chat with a named safe page (Arabic)
        $capi = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'upsert_conversion_api_pixel', [
            'platform' => 'facebook', 'pixel_id' => '999888777666555',
        ]);
        $this->assertStringContainsString('/admin/conversion-api', $capi['result']['error']);
        $this->assertStringNotContainsString('Access Token', $capi['result']['error']);

        // 7) Compound plan: queued steps continue automatically after the current step is confirmed
        $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'queue_next_steps', [
            'steps' => ['أضف منتج س بسعر 300 داخل قسم ص', 'غيّر اللوجو بالصورة رقم 1'],
        ]);
        $first = $executor->executeTool($this->tenantA, $this->merchantA, $conv->id, null, 'create_category', ['name' => 'قسم مركب اختبار']);
        $this->assertTrue($first['result']['pending_confirmation'] ?? false);
        $res1 = $service->confirmAction($this->tenantA, $this->merchantA, $first['action_log']);
        $this->assertStringStartsWith(QolGazarService::CONTINUE_MARKER, (string) $res1['next_step_prompt']);
        $this->assertStringContainsString('أضف منتج س', $res1['next_step_prompt']);

        // 4) Internal state notes and English Access Token never leak into the merchant-facing text
        [$cleaned] = $service->extractNavLinks("تمام\n[حالة الإجراء السابق: (إضافة منتج جديد: «س») => ملغي ومنتهي الصلاحية — ممنوع إعادة تنفيذه أو إحياءه ❌]\nجاهز لطلبك.");
        $this->assertStringNotContainsString('حالة الإجراء', $cleaned);
        $this->assertStringNotContainsString('ممنوع إعادة تنفيذه', $cleaned);
        $this->assertStringContainsString('جاهز لطلبك', $cleaned);

        [$cleanedToken] = $service->extractNavLinks('اطلب Access Token');
        $this->assertStringNotContainsString('Access Token', $cleanedToken);
        $this->assertStringContainsString('رمز الوصول', $cleanedToken);

        // 1/2) Public API: base price follows the lowest variant price and exposes color images
        $this->bindTenant($this->tenantA);
        $pv = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'هودي واجهة', 'price' => 710, 'price_after' => 710, 'stock' => 28,
            'sizes' => ['M', 'L'], 'colors' => ['أحمر', 'أسود'],
            'variants_stock' => [
                ['size' => 'M', 'color' => 'أحمر', 'qty' => 10, 'price' => 700],
                ['size' => 'L', 'color' => 'أسود', 'qty' => 4, 'price' => 780],
            ],
        ]);
        $pv->images()->create(['image_path' => 'ai-uploads/1/red.png', 'variant_label' => 'أحمر']);
        $api = $this->getJson($this->merchantUrl($this->tenantA, "/public-api/products/{$pv->id}"))->assertOk();
        $this->assertEquals(700, $api->json('data.price_after'));
        $this->assertTrue((bool) $api->json('data.price_is_from'));
        $this->assertStringContainsString('red.png', (string) $api->json('data.color_images.أحمر'));

        // Legacy object colors also populate color_images map
        $pvLegacy = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id, 'category_id' => $cat->id,
            'name' => 'هودي قديم ألوان كائنات', 'price' => 710, 'price_after' => 710, 'stock' => 10,
            'colors' => [['name' => 'أحمر', 'image' => 'ai-uploads/1/r.png']],
        ]);
        $apiLegacy = $this->getJson($this->merchantUrl($this->tenantA, "/public-api/products/{$pvLegacy->id}"))->assertOk();
        $this->assertStringContainsString('r.png', (string) $apiLegacy->json('data.color_images.أحمر'));
    }

    public function test_authorization_allows_pivot_member_and_super_admin_and_blocks_unrelated_merchant(): void
    {
        // 1) Multi-store/staff user linked to tenantA via tenant_users pivot (primary tenant_id is tenantB)
        $pivotMember = User::factory()->create([
            'tenant_id' => $this->tenantB->id,
            'user_type' => 'merchant',
            'is_active' => true,
        ]);
        $pivotMember->tenants()->attach($this->tenantA->id, ['role' => 'owner', 'permissions' => json_encode([])]);

        $this->actingAs($pivotMember)
            ->getJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/state'))
            ->assertOk()
            ->assertJsonStructure(['version', 'messages', 'pending_actions']);

        // 2) Super Admin can access without an impersonation cookie
        $this->actingAs($this->superAdmin)
            ->getJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/state'))
            ->assertOk()
            ->assertJsonStructure(['version', 'messages', 'pending_actions']);

        // 3) Unrelated merchant from tenantB still receives 403
        $this->actingAs($this->merchantB)
            ->getJson($this->merchantUrl($this->tenantA, '/admin/ai-assistant/state'))
            ->assertForbidden();
    }

    public function test_vertex_ai_service_uses_gemini_studio_config_first(): void
    {
        config([
            'services.gemini_studio.enabled' => true,
            'services.gemini_studio.api_key' => 'test-studio-key',
            'services.gemini_studio.models' => ['gemini-helium', 'gemini-3.5-flash-lite'],
            'services.gemini_studio.timeout' => 15,
            'services.vertex_ai.project_id' => 'test-project',
            'services.vertex_ai.location' => 'global',
            'services.vertex_ai.model' => 'gemini-3.5-flash-lite',
            'services.vertex_ai.fallback_model' => '',
            'services.vertex_ai.fallback_locations' => [],
        ]);

        Cache::flush();

        // Google AI Studio returns 200 on first model -> Vertex OAuth/endpoint never called
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-helium:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'أهلاً من ستديو']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
            ], 200),
            '*' => Http::response(['error' => ['message' => 'Should not be called']], 500),
        ]);

        $svc = app(VertexAiService::class);
        $res = $svc->generateContent('نظام', [['role' => 'user', 'parts' => [['text' => 'هاي']]]]);

        $this->assertTrue($res['success']);
        $this->assertSame('gemini-helium', $res['model_used']);
        $this->assertSame('أهلاً من ستديو', $res['text']);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'aiplatform.googleapis.com') || str_contains($req->url(), 'oauth2.googleapis.com'));
    }

    public function test_vertex_ai_service_falls_back_to_vertex_when_gemini_studio_returns_429(): void
    {
        config([
            'services.gemini_studio.enabled' => true,
            'services.gemini_studio.api_key' => 'test-studio-key',
            'services.gemini_studio.models' => ['gemini-helium', 'gemini-3.5-flash-lite'],
            'services.gemini_studio.timeout' => 15,
            'services.vertex_ai.project_id' => 'test-project',
            'services.vertex_ai.location' => 'global',
            'services.vertex_ai.model' => 'gemini-3.5-flash-lite',
            'services.vertex_ai.fallback_model' => '',
            'services.vertex_ai.fallback_locations' => [],
        ]);

        Cache::flush();
        Cache::put('vertex_ai_oauth_access_token', 'fake-vertex-token', 3000);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 429, 'message' => 'Quota exceeded per day'],
            ], 429),
            'https://aiplatform.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'أهلاً من فيرتكس']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 6],
            ], 200),
        ]);

        $svc = app(VertexAiService::class);
        $res = $svc->generateContent('نظام', [['role' => 'user', 'parts' => [['text' => 'هاي']]]]);

        $this->assertTrue($res['success']);
        $this->assertSame('gemini-3.5-flash-lite', $res['model_used']);
        $this->assertSame('أهلاً من فيرتكس', $res['text']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'aiplatform.googleapis.com'));
    }
}
