<?php

namespace Tests\Feature;

use App\Models\AbandonedCart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ShippingGovernorate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\StorefrontSalesToolExecutor;
use App\Services\ImportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductVariantImageTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $merchant;
    private Category $category;
    private ShippingGovernorate $governorate;
    private string $host;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->merchant = User::factory()->create([
            'user_type' => 'merchant',
            'email' => 'variant@test.com',
            'is_active' => true,
        ]);

        $this->tenant = Tenant::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'متجر اختبار الألوان',
            'slug' => 'variant-test',
            'owner_id' => $this->merchant->id,
            'email' => 'variant@test.com',
            'is_active' => true,
            'country_code' => 'EG',
            'base_currency' => 'EGP',
            'wallet_balance' => 500,
        ]);

        $this->merchant->update(['tenant_id' => $this->tenant->id]);

        $this->category = Category::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'ملابس',
            'name_ar' => 'ملابس',
        ]);

        $this->governorate = ShippingGovernorate::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'القاهرة',
            'price' => 50,
            'is_active' => true,
        ]);

        $this->host = 'variant-test.ordersaif.com';
    }

    private function actingAsMerchant()
    {
        app()->instance(Tenant::class, $this->tenant);
        config(['tenant.id' => $this->tenant->id]);
        session(['tenant_id' => $this->tenant->id]);
        return $this->actingAs($this->merchant);
    }

    private function fakePng(string $name, string $seed = 'a'): UploadedFile
    {
        $base = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        // إلحاق بايتات مختلفة في النهاية ليكون لكل ملف بصمة md5 فريدة أثناء الاختبار
        return UploadedFile::fake()->createWithContent($name, $base . $seed);
    }

    public function test_store_resolves_pending_main_and_gallery_refs_without_duplicates(): void
    {
        $mainFile = $this->fakePng('main.png', 'main-seed');
        $gallery0 = $this->fakePng('gal0.png', 'gal0-seed');
        $gallery1 = $this->fakePng('gal1.png', 'gal1-seed');

        $response = $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->post('/admin/products', [
                'name' => 'تيشيرت بولو',
                'category_id' => $this->category->id,
                'price_before' => 300,
                'price_after' => 250,
                'stock' => 200,
                'shipping_type' => 'governorate',
                'main_image' => $mainFile,
                'gallery' => [$gallery0, $gallery1],
                'colors_json' => json_encode([
                    ['name' => 'أسود', 'image' => '__main__'],
                    ['name' => 'نبيتي', 'image' => '__gallery_0__'],
                    ['name' => 'أبيض', 'image' => null],
                ], JSON_UNESCAPED_UNICODE),
                'custom_variants' => json_encode([
                    [
                        'name' => 'الكود',
                        'values' => [
                            ['name' => 'كود 1', 'image' => '__gallery_1__'],
                            ['name' => 'كود 2', 'image' => null],
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE),
            ]);

        $response->assertRedirect(route('merchant.products.index'));

        $product = Product::withoutGlobalScopes()->where('name', 'تيشيرت بولو')->firstOrFail();
        $product->load('images');

        $this->assertNotNull($product->main_image_path);
        $this->assertSame($product->main_image_path, $product->image_url);
        $this->assertCount(2, $product->images);

        $rawColors = json_decode($product->getRawOriginal('colors'), true);
        $this->assertSame('/storage/' . $product->main_image_path, $rawColors[0]['image']);
        $this->assertSame('/storage/' . $product->images[0]->image_path, $rawColors[1]['image']);
        $this->assertNull($rawColors[2]['image']);

        $rawCv = json_decode($product->getRawOriginal('custom_variants'), true);
        $this->assertSame('/storage/' . $product->images[1]->image_path, $rawCv[0]['values'][0]['image']);
        $this->assertNull($rawCv[0]['values'][1]['image']);

        // لا يجب وجود أي ملفات مكررة داخل products/colors/
        $colorFiles = Storage::disk('public')->files('products/colors');
        $this->assertEmpty($colorFiles);

        // التحقق من API العام لصفحة تفاصيل المنتج
        $apiRes = $this->withServerVariables(['HTTP_HOST' => $this->host])
            ->getJson("/public-api/products/{$product->id}");
        $apiRes->assertOk()
            ->assertJsonPath('data.colors.0.name', 'أسود')
            ->assertJsonPath('data.custom_variants.0.name', 'الكود')
            ->assertJsonPath('data.custom_variants.0.values.0.name', 'كود 1');
        $this->assertNotEmpty($apiRes->json('data.colors.0.image'));
        $this->assertNotEmpty($apiRes->json('data.custom_variants.0.values.0.image'));
        $this->assertNotEmpty($apiRes->json('data.variant_images.الكود::كود 1'));
    }

    public function test_deduplicates_identical_uploaded_color_image_and_handles_base64_and_blob(): void
    {
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $mainPath = 'products/main_dup.png';
        Storage::disk('public')->put($mainPath, $pngBytes);

        // رفع نسخة مطابقة داخل products/colors/
        $dupColorPath = 'products/colors/color_dup.png';
        Storage::disk('public')->put($dupColorPath, $pngBytes);

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'منتج إزالة التكرار',
            'price' => 100,
            'price_after' => 100,
            'stock' => 10,
            'shipping_type' => 'free',
            'main_image_path' => $mainPath,
            'image_url' => $mainPath,
        ]);

        $base64Data = 'data:image/png;base64,' . base64_encode($pngBytes);

        $res = $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->post("/admin/products/{$product->id}", [
                '_method' => 'PUT',
                'name' => 'منتج إزالة التكرار',
                'category_id' => $this->category->id,
                'price_after' => 100,
                'stock' => 10,
                'shipping_type' => 'free',
                'colors_json' => json_encode([
                    ['name' => 'أحمر', 'image' => '/storage/' . $dupColorPath],
                    ['name' => 'أزرق', 'image' => 'blob:http://localhost/fake-blob'],
                    ['name' => 'أخضر', 'image' => $base64Data],
                ], JSON_UNESCAPED_UNICODE),
            ]);

        $res->assertRedirect(route('merchant.products.index'));
        $product->refresh();
        $rawColors = json_decode($product->getRawOriginal('colors'), true);

        // النسخة المكررة اتوحدت على الصورة الرئيسية واتمسحت من products/colors/
        $this->assertSame('/storage/' . $mainPath, $rawColors[0]['image']);
        $this->assertFalse(Storage::disk('public')->exists($dupColorPath));

        // رابط blob اترفض وتحوّل لـ null
        $this->assertNull($rawColors[1]['image']);

        // الـ base64 اتحوّل لملف (واتوحّد على الصورة الرئيسية لأن البصمة متطابقة!)
        $this->assertSame('/storage/' . $mainPath, $rawColors[2]['image']);
    }

    public function test_safe_deletion_protects_shared_and_ordered_images(): void
    {
        $sharedPath = 'products/shared_img.jpg';
        $uniquePath = 'products/unique_img.jpg';
        $orderedPath = 'products/ordered_img.jpg';
        Storage::disk('public')->put($sharedPath, 'shared');
        Storage::disk('public')->put($uniquePath, 'unique');
        Storage::disk('public')->put($orderedPath, 'ordered');

        $productA = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'منتج أ',
            'price' => 100,
            'price_after' => 100,
            'stock' => 10,
            'shipping_type' => 'free',
            'main_image_path' => $sharedPath,
            'image_url' => $sharedPath,
        ]);

        // منتج مستنسخ يستخدم نفس الصورة
        Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'منتج ب مستنسخ',
            'price' => 100,
            'price_after' => 100,
            'stock' => 10,
            'shipping_type' => 'free',
            'main_image_path' => $sharedPath,
            'image_url' => $sharedPath,
        ]);

        // حذف منتج أ لا يمسح الصورة المشتركة
        $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->delete("/admin/products/{$productA->id}")
            ->assertRedirect(route('merchant.products.index'));
        $this->assertTrue(Storage::disk('public')->exists($sharedPath));

        // منتج بصورة غير مستخدمة في أي مكان يتم مسح صورته فعلياً
        $productUnique = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'منتج فريد',
            'price' => 100,
            'price_after' => 100,
            'stock' => 10,
            'shipping_type' => 'free',
            'main_image_path' => $uniquePath,
            'image_url' => $uniquePath,
        ]);

        $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->delete("/admin/products/{$productUnique->id}")
            ->assertRedirect(route('merchant.products.index'));
        $this->assertFalse(Storage::disk('public')->exists($uniquePath));

        // منتج صورته موجودة في طلب قديم لا تُمسح
        $productOrdered = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'منتج مطلوب',
            'price' => 100,
            'price_after' => 100,
            'stock' => 10,
            'shipping_type' => 'free',
            'main_image_path' => $orderedPath,
            'image_url' => $orderedPath,
        ]);

        Order::createWithReference([
            'tenant_id' => $this->tenant->id,
            'customer_name' => 'أحمد',
            'customer_phone' => '01012345678',
            'customer_address' => 'القاهرة',
            'governorate' => 'القاهرة',
            'items' => [['id' => $productOrdered->id, 'name' => 'منتج مطلوب', 'image' => '/storage/' . $orderedPath, 'price' => 100, 'quantity' => 1]],
            'subtotal' => 100,
            'shipping_cost' => 0,
            'total' => 100,
            'status' => 'pending',
        ]);

        $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->delete("/admin/products/{$productOrdered->id}")
            ->assertRedirect(route('merchant.products.index'));
        $this->assertTrue(Storage::disk('public')->exists($orderedPath));
    }

    public function test_upload_color_image_endpoint_and_order_persistence_in_both_flows(): void
    {
        $file = $this->fakePng('swatch.png', 'swatch-seed');
        $uploadRes = $this->actingAsMerchant()
            ->withServerVariables(['HTTP_HOST' => $this->host])
            ->postJson('/admin/products/upload-color-image', ['image' => $file]);

        $uploadRes->assertOk()->assertJsonPath('success', true);
        $colorPath = $uploadRes->json('image_path');
        $colorUrl = '/storage/' . $colorPath;
        $this->assertTrue(Storage::disk('public')->exists($colorPath));

        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'جاكيت جلد',
            'price' => 500,
            'price_after' => 500,
            'stock' => 20,
            'shipping_type' => 'governorate',
            'main_image_path' => 'products/jacket_main.jpg',
            'image_url' => 'products/jacket_main.jpg',
            'colors' => [
                ['name' => 'هافان', 'image' => $colorUrl],
            ],
        ]);

        // 1) مسار الطلب السريع /api/orders
        $apiOrderRes = $this->withServerVariables(['HTTP_HOST' => $this->host])
            ->postJson('/api/orders', [
                'customer_name' => 'محمد علي',
                'customer_phone' => '01098765432',
                'customer_address' => 'المعادي',
                'governorate_id' => $this->governorate->id,
                'payment_method' => 'cod',
                'items' => [[
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => 500,
                    'qty' => 1,
                    'selectedColor' => 'هافان',
                    'selectedColorImage' => $colorUrl,
                    'selectedVariantImage' => $colorUrl,
                    'piecesSelections' => [[
                        'size' => null,
                        'color' => 'هافان',
                        'color_image' => $colorUrl,
                        'options' => [],
                    ]],
                ]],
            ]);

        $apiOrderRes->assertOk()->assertJsonPath('success', true);
        $order1 = Order::withoutGlobalScopes()->where('customer_phone', '01098765432')->firstOrFail();
        $this->assertSame($colorUrl, $order1->items[0]['selectedColorImage']);
        $this->assertSame($colorUrl, $order1->items[0]['image']);

        // 2) مسار السلة /checkout
        $checkoutRes = $this->withServerVariables(['HTTP_HOST' => $this->host])
            ->postJson('/checkout', [
                'customer_name' => 'سالم حسن',
                'customer_phone' => '01123456789',
                'customer_address' => 'مدينة نصر',
                'governorate_id' => $this->governorate->id,
                'payment_method' => 'cod',
                'items' => [[
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => 500,
                    'qty' => 1,
                    'selectedColor' => 'هافان',
                    'selectedColorImage' => $colorUrl,
                    'selectedVariantImage' => $colorUrl,
                    'piecesSelections' => [[
                        'size' => null,
                        'color' => 'هافان',
                        'color_image' => $colorUrl,
                        'options' => [],
                    ]],
                ]],
            ]);

        $checkoutRes->assertOk()->assertJsonPath('success', true);
        $order2 = Order::withoutGlobalScopes()->where('customer_phone', '01123456789')->firstOrFail();
        $this->assertSame($colorUrl, $order2->items[0]['selectedColorImage']);
        $this->assertSame($colorUrl, $order2->items[0]['image']);
        $this->assertSame($colorUrl, $order2->items[0]['piecesSelections'][0]['color_image']);
    }

    public function test_ai_sales_tools_and_csv_export_work_with_color_and_variant_objects(): void
    {
        $product = Product::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'category_id' => $this->category->id,
            'name' => 'طرحة شيفون',
            'price' => 120,
            'price_after' => 120,
            'stock' => 50,
            'shipping_type' => 'free',
            'main_image_path' => 'products/scarf_main.jpg',
            'image_url' => 'products/scarf_main.jpg',
            'colors' => [
                ['name' => 'كشمير', 'image' => '/storage/products/colors/kashmir.jpg'],
                ['name' => 'بيج', 'image' => null],
            ],
            'custom_variants' => [
                [
                    'name' => 'الكود',
                    'values' => [
                        ['name' => 'كود 10', 'image' => '/storage/products/colors/code10.jpg'],
                        ['name' => 'كود 11', 'image' => null],
                    ],
                ],
            ],
        ]);

        // تصدير CSV لا يضرب Array to string conversion
        $csv = app(ImportExportService::class)->exportProducts();
        $this->assertStringContainsString('كشمير,بيج', $csv);

        // أدوات البائعة الذكية تقرأ الأسماء والصور المربوطة بأمان
        $executor = app(StorefrontSalesToolExecutor::class);
        $brief = $executor->buildCatalogBrief($this->tenant);
        $this->assertStringContainsString('كشمير/بيج', $brief);
        $this->assertStringContainsString('كود 10/كود 11', $brief);

        $details = $executor->execute($this->tenant, 'get_product_details', ['product_id' => $product->id]);
        $this->assertTrue($details['result']['ok'] ?? false);
        $urls = array_column($details['result']['product']['images'] ?? [], 'url');
        $this->assertTrue(collect($urls)->contains(fn($u) => str_contains($u, 'kashmir.jpg')));
        $this->assertTrue(collect($urls)->contains(fn($u) => str_contains($u, 'code10.jpg')));
    }
}
