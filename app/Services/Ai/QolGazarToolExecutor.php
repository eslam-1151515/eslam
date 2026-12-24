<?php

namespace App\Services\Ai;

use App\Models\AbandonedCart;
use App\Models\AiActionLog;
use App\Models\ApiKey;
use App\Models\Banner;
use App\Models\BlacklistRecord;
use App\Models\Category;
use App\Models\ConversionApiPixel;
use App\Models\Coupon;
use App\Models\LandingPage;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\ShippingGateway;
use App\Models\ShippingGovernorate;
use App\Models\StoreRating;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionReceipt;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Webhook;
use App\Services\SettingService;
use App\Services\ThemeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class QolGazarToolExecutor
{
    private const RESERVED_SLUGS = [
        'app', 'admin', 'superadmin', 'www', 'ordersaif', 'api', 'system',
        'demo', 'test', 'shop', 'checkout', 'storefront',
    ];

    public function __construct(
        private readonly SettingService $settingService,
        private readonly ThemeService $themeService
    ) {}

    /**
     * Vertex AI function declarations for Qol Gazar (tailored to OrderSaif schema).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getToolDeclarations(): array
    {
        return [
            [
                'name' => 'get_store_overview',
                'description' => 'Get store KPIs: total/today/yesterday orders, sales totals, counts of products/categories/coupons/active abandoned carts, country and currency.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'get_sales_and_revenue_report',
                'description' => 'Get detailed sales and revenue breakdown (orders by status, subtotal, discounts, shipping, VAT, WhatsApp charges, net collected) for a date range or period.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'period' => ['type' => 'STRING', 'description' => 'One of: today, yesterday, 7d, 30d, this_month'],
                        'date_from' => ['type' => 'STRING', 'description' => 'Start date YYYY-MM-DD'],
                        'date_to' => ['type' => 'STRING', 'description' => 'End date YYYY-MM-DD'],
                    ],
                ],
            ],
            [
                'name' => 'get_low_stock_products',
                'description' => 'List products and variants that are out of stock or below a stock threshold.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'threshold' => ['type' => 'INTEGER', 'description' => 'Optional stock threshold (defaults to product low_stock_threshold or 5)'],
                        'limit' => ['type' => 'INTEGER', 'description' => 'Max products to return (default 20)'],
                    ],
                ],
            ],
            [
                'name' => 'calculate_order_quote',
                'description' => 'Accurately calculate total order price using product size/color/custom variants, quantity price tiers, coupon discount, shipping region price, and VAT.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_id' => ['type' => 'INTEGER'],
                        'product_name' => ['type' => 'STRING'],
                        'quantity' => ['type' => 'INTEGER'],
                        'size' => ['type' => 'STRING'],
                        'color' => ['type' => 'STRING'],
                        'coupon_code' => ['type' => 'STRING'],
                        'governorate' => ['type' => 'STRING'],
                    ],
                    'required' => ['quantity'],
                ],
            ],
            [
                'name' => 'search_products',
                'description' => 'Search store products with smart Arabic normalization. Call with empty args to list all products in the store.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'Product name or partial keywords. Omit to list all products.'],
                        'category_id' => ['type' => 'INTEGER'],
                        'category_name' => ['type' => 'STRING'],
                        'limit' => ['type' => 'INTEGER', 'description' => 'Default 25, max 50'],
                    ],
                ],
            ],
            [
                'name' => 'create_product',
                'description' => 'Stage creating a new single product (requires merchant confirmation button). Prices must be positive integers.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'name' => ['type' => 'STRING'],
                        'price' => ['type' => 'INTEGER', 'description' => 'Actual selling price (integer > 0). Optional if variants_stock provides prices for each combination (lowest variant price is used automatically).'],
                        'price_before' => ['type' => 'INTEGER', 'description' => 'Optional price before discount (0 or > price)'],
                        'stock' => ['type' => 'INTEGER', 'description' => 'Default 100'],
                        'low_stock_threshold' => ['type' => 'INTEGER'],
                        'description' => ['type' => 'STRING', 'description' => 'Plain Arabic text, one sentence per line, no markdown stars'],
                        'category_id' => ['type' => 'INTEGER'],
                        'category_name' => ['type' => 'STRING'],
                        'shipping_type' => ['type' => 'STRING', 'description' => 'governorate (default) or free'],
                        'main_image_path' => ['type' => 'STRING', 'description' => 'Uploaded path under ai-uploads/{tenant_id}/'],
                        'gallery_paths' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'allow_duplicate' => ['type' => 'BOOLEAN', 'description' => 'Set true ONLY if the merchant explicitly confirmed creating a duplicate product with the same name.'],
                        'sizes' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'colors' => [
                            'type' => 'ARRAY',
                            'description' => 'Color names as plain Arabic strings, e.g. ["أحمر", "أسود"].',
                            'items' => ['type' => 'STRING'],
                        ],
                        'color_images' => [
                            'type' => 'ARRAY',
                            'description' => 'Optional mapping of color name to uploaded image path under ai-uploads/{tenant_id}/.',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'color' => ['type' => 'STRING'],
                                    'image_path' => ['type' => 'STRING'],
                                ],
                            ],
                        ],
                        'custom_variants' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'name' => ['type' => 'STRING'],
                                    'values' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                                ],
                            ],
                        ],
                        'variants_stock' => [
                            'type' => 'ARRAY',
                            'description' => 'Stock and price per variant combination. Always pass qty (or stock) and price for each combination.',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'size' => ['type' => 'STRING'],
                                    'color' => ['type' => 'STRING'],
                                    'qty' => ['type' => 'INTEGER', 'description' => 'Stock quantity for this exact combination'],
                                    'price' => ['type' => 'INTEGER', 'description' => 'Selling price for this exact combination'],
                                ],
                            ],
                        ],
                        'price_tiers' => [
                            'type' => 'ARRAY',
                            'description' => 'Quantity offer tiers. Pass either unit_price (discounted price PER piece) OR total_price (total bundle price for min_qty pieces).',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'min_qty' => ['type' => 'INTEGER'],
                                    'unit_price' => ['type' => 'INTEGER', 'description' => 'Discounted price for ONE piece when buying min_qty pieces'],
                                    'total_price' => ['type' => 'INTEGER', 'description' => 'Total price for all min_qty pieces combined'],
                                    'price' => ['type' => 'INTEGER', 'description' => 'Legacy total bundle price for min_qty pieces'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'update_product',
                'description' => 'Stage updating an existing single product (requires merchant confirmation). Search by product_name; never ask the merchant for an internal ID. Use current_price/current_stock to disambiguate duplicate products with the exact same name.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_id' => ['type' => 'INTEGER'],
                        'product_name' => ['type' => 'STRING'],
                        'current_price' => ['type' => 'INTEGER', 'description' => 'Optional current price to distinguish duplicate products with same name'],
                        'current_stock' => ['type' => 'INTEGER', 'description' => 'Optional current stock to distinguish duplicate products with same name'],
                        'filter_category_name' => ['type' => 'STRING', 'description' => 'Optional category name to distinguish duplicate products'],
                        'current_price_before' => ['type' => 'INTEGER', 'description' => 'Optional current price-before-discount to distinguish duplicates'],
                        'has_image' => ['type' => 'BOOLEAN', 'description' => 'true = the copy that has an image, false = the copy without image'],
                        'description_hint' => ['type' => 'STRING', 'description' => 'Optional text from the existing description to distinguish duplicates'],
                        'pick' => ['type' => 'STRING', 'description' => 'newest or oldest, when merchant says the latest/oldest copy'],
                        'choice_number' => ['type' => 'INTEGER', 'description' => 'The number the merchant picked from the numbered duplicates list (keep product_name identical to the earlier call)'],
                        'name' => ['type' => 'STRING'],
                        'price' => ['type' => 'INTEGER'],
                        'price_before' => ['type' => 'INTEGER'],
                        'stock' => ['type' => 'INTEGER'],
                        'low_stock_threshold' => ['type' => 'INTEGER'],
                        'description' => ['type' => 'STRING'],
                        'category_id' => ['type' => 'INTEGER'],
                        'category_name' => ['type' => 'STRING'],
                        'shipping_type' => ['type' => 'STRING'],
                        'main_image_path' => ['type' => 'STRING'],
                        'gallery_paths' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'sizes' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'add_sizes' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'remove_sizes' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'colors' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                        'add_colors' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                        'remove_colors' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                        'custom_variants' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                        'variants_stock' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                        'price_tiers' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                    ],
                ],
            ],
            [
                'name' => 'bulk_update_products',
                'description' => 'Stage bulk updating product prices, discounts, or moving products to another category (requires confirmation). Never deletes products.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'apply_to_all' => ['type' => 'BOOLEAN'],
                        'category_id' => ['type' => 'INTEGER'],
                        'category_name' => ['type' => 'STRING'],
                        'product_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']],
                        'in_stock_only' => ['type' => 'BOOLEAN'],
                        'max_price' => ['type' => 'INTEGER'],
                        'discount_percentage' => ['type' => 'NUMBER'],
                        'clear_discount' => ['type' => 'BOOLEAN'],
                        'price_change_type' => ['type' => 'STRING', 'description' => 'increase_percent, decrease_percent, increase_fixed, decrease_fixed, set_fixed'],
                        'price_change_value' => ['type' => 'NUMBER'],
                        'round_to' => ['type' => 'INTEGER'],
                        'new_category_id' => ['type' => 'INTEGER'],
                        'new_category_name' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'delete_product',
                'description' => 'Stage deleting ONE single product (requires merchant confirmation). Search by product_name; never ask the merchant for an internal ID.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_id' => ['type' => 'INTEGER'],
                        'product_name' => ['type' => 'STRING'],
                        'current_price' => ['type' => 'INTEGER'],
                        'current_stock' => ['type' => 'INTEGER'],
                        'filter_category_name' => ['type' => 'STRING'],
                        'current_price_before' => ['type' => 'INTEGER'],
                        'has_image' => ['type' => 'BOOLEAN'],
                        'description_hint' => ['type' => 'STRING'],
                        'pick' => ['type' => 'STRING', 'description' => 'newest or oldest'],
                        'choice_number' => ['type' => 'INTEGER', 'description' => 'Number picked from the numbered duplicates list'],
                    ],
                ],
            ],
            [
                'name' => 'queue_next_steps',
                'description' => 'COMPOUND REQUESTS ONLY: when the merchant asks for 2+ different operations in ONE message, FIRST call this tool with the remaining steps (everything AFTER the first step), each as a complete self-contained Arabic instruction including all its data (names, prices, category, and which attached image number to use, e.g. "أضف منتج اسمه X بسعر 300 داخل قسم Y بالصورة رقم 1"). Then stage ONLY the first step. The system will automatically continue with each next step after the merchant confirms the current one.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'steps' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    ],
                    'required' => ['steps'],
                ],
            ],
            [
                'name' => 'list_categories',
                'description' => 'List all main categories and subcategories for the store.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'create_main_category',
                'description' => 'Stage adding a new main category (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'name' => ['type' => 'STRING'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'update_main_category',
                'description' => 'Stage renaming an existing main category (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'old_name' => ['type' => 'STRING'],
                        'new_name' => ['type' => 'STRING'],
                    ],
                    'required' => ['old_name', 'new_name'],
                ],
            ],
            [
                'name' => 'delete_main_category',
                'description' => 'Stage deleting a main category and its subcategories/products with exact counts (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'name' => ['type' => 'STRING'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'create_category',
                'description' => 'Stage creating a new subcategory (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'name' => ['type' => 'STRING'],
                        'main_category' => ['type' => 'STRING'],
                        'description' => ['type' => 'STRING'],
                        'image_path' => ['type' => 'STRING'],
                        'use_store_logo' => ['type' => 'BOOLEAN'],
                        'allow_duplicate' => ['type' => 'BOOLEAN', 'description' => 'Set true ONLY if merchant explicitly confirmed creating a duplicate subcategory.'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'update_category',
                'description' => 'Stage updating a subcategory (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'category_id' => ['type' => 'INTEGER'],
                        'category_name' => ['type' => 'STRING'],
                        'name' => ['type' => 'STRING'],
                        'main_category' => ['type' => 'STRING'],
                        'description' => ['type' => 'STRING'],
                        'image_path' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'delete_category',
                'description' => 'Stage deleting a single subcategory (requires confirmation). Reports exact product count.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'category_id' => ['type' => 'INTEGER'],
                        'name' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'search_orders',
                'description' => 'Search store orders by reference number, customer name, phone, status, or date range.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING'],
                        'status' => ['type' => 'STRING'],
                        'date_from' => ['type' => 'STRING'],
                        'date_to' => ['type' => 'STRING'],
                        'limit' => ['type' => 'INTEGER'],
                    ],
                ],
            ],
            [
                'name' => 'get_order_details',
                'description' => 'Get full details of a specific order. Phone is masked by default unless show_full_phone=true.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'order_id' => ['type' => 'INTEGER'],
                        'reference_number' => ['type' => 'STRING'],
                        'show_full_phone' => ['type' => 'BOOLEAN'],
                    ],
                ],
            ],
            [
                'name' => 'update_order_status',
                'description' => 'Stage updating an order status (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'order_id' => ['type' => 'INTEGER'],
                        'reference_number' => ['type' => 'STRING'],
                        'status' => ['type' => 'STRING', 'description' => 'pending, confirmed, processing, shipped, delivered, cancelled'],
                    ],
                    'required' => ['status'],
                ],
            ],
            [
                'name' => 'list_abandoned_carts',
                'description' => 'List active abandoned carts for the store.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'limit' => ['type' => 'INTEGER'],
                    ],
                ],
            ],
            [
                'name' => 'list_shipping_governorates',
                'description' => 'List all shipping governorates/regions and prices for the store.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'create_shipping_governorate',
                'description' => 'Stage creating a new shipping governorate/region (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'name' => ['type' => 'STRING'],
                        'price' => ['type' => 'INTEGER'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['name', 'price'],
                ],
            ],
            [
                'name' => 'update_shipping_governorate',
                'description' => 'Stage updating a single shipping governorate/region (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'governorate_id' => ['type' => 'INTEGER'],
                        'name' => ['type' => 'STRING'],
                        'new_name' => ['type' => 'STRING'],
                        'price' => ['type' => 'INTEGER'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                ],
            ],
            [
                'name' => 'bulk_update_shipping_governorates',
                'description' => 'Stage updating multiple or all shipping governorates/regions at once (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'apply_to_all' => ['type' => 'BOOLEAN'],
                        'default_price' => ['type' => 'INTEGER'],
                        'default_is_active' => ['type' => 'BOOLEAN'],
                        'overrides' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'name' => ['type' => 'STRING'],
                                    'price' => ['type' => 'INTEGER'],
                                    'is_active' => ['type' => 'BOOLEAN'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'delete_shipping_governorate',
                'description' => 'Stage deleting a single shipping governorate/region (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'governorate_id' => ['type' => 'INTEGER'],
                        'name' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'list_shipping_gateways',
                'description' => 'List configured shipping gateway providers and their active status (without exposing raw secret credentials).',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'list_coupons',
                'description' => 'List store discount coupons.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'create_coupon',
                'description' => 'Stage creating a new discount coupon (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'code' => ['type' => 'STRING'],
                        'type' => ['type' => 'STRING', 'description' => 'percentage or fixed'],
                        'value' => ['type' => 'INTEGER'],
                        'min_order_value' => ['type' => 'INTEGER'],
                        'max_uses' => ['type' => 'INTEGER'],
                        'starts_at' => ['type' => 'STRING'],
                        'expires_at' => ['type' => 'STRING'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['code', 'type', 'value'],
                ],
            ],
            [
                'name' => 'update_coupon',
                'description' => 'Stage updating an existing coupon (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'coupon_id' => ['type' => 'INTEGER'],
                        'code' => ['type' => 'STRING'],
                        'type' => ['type' => 'STRING'],
                        'value' => ['type' => 'INTEGER'],
                        'min_order_value' => ['type' => 'INTEGER'],
                        'max_uses' => ['type' => 'INTEGER'],
                        'starts_at' => ['type' => 'STRING'],
                        'expires_at' => ['type' => 'STRING'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                ],
            ],
            [
                'name' => 'delete_coupon',
                'description' => 'Stage deleting a single coupon immediately by code (requires merchant confirmation button). Call this directly when merchant asks to delete a coupon.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'coupon_id' => ['type' => 'INTEGER'],
                        'code' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'list_banners',
                'description' => 'List promotional store banners.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'create_banner',
                'description' => 'Stage creating a new promotional banner (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'title' => ['type' => 'STRING'],
                        'image_path' => ['type' => 'STRING'],
                        'link' => ['type' => 'STRING'],
                        'order' => ['type' => 'INTEGER'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['image_path'],
                ],
            ],
            [
                'name' => 'update_banner',
                'description' => 'Stage updating a banner (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'banner_id' => ['type' => 'INTEGER'],
                        'title' => ['type' => 'STRING'],
                        'image_path' => ['type' => 'STRING'],
                        'link' => ['type' => 'STRING'],
                        'order' => ['type' => 'INTEGER'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                ],
            ],
            [
                'name' => 'delete_banner',
                'description' => 'Stage deleting a single banner (requires confirmation). Shared default banner files are protected automatically.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'banner_id' => ['type' => 'INTEGER'],
                        'title' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'get_store_settings',
                'description' => 'Read current store general settings, contact info, logo, and tracking pixel IDs.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_store_settings',
                'description' => 'Stage updating store settings: name, logo (LOGO ONLY - NEVER for cover/banner!), phone, whatsapp, social links, address, or tracking pixel IDs (requires confirmation). For cover/banner use update_store_cover.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'store_name' => ['type' => 'STRING'],
                        'phone' => ['type' => 'STRING'],
                        'whatsapp' => ['type' => 'STRING'],
                        'address' => ['type' => 'STRING'],
                        'facebook_page' => ['type' => 'STRING'],
                        'instagram_page' => ['type' => 'STRING'],
                        'tiktok_page' => ['type' => 'STRING'],
                        'facebook_pixel_id' => ['type' => 'STRING'],
                        'tiktok_pixel_id' => ['type' => 'STRING'],
                        'snapchat_pixel_id' => ['type' => 'STRING'],
                        'google_analytics_id' => ['type' => 'STRING'],
                        'logo_path' => ['type' => 'STRING', 'description' => 'Uploaded image path for STORE LOGO ONLY. Never pass cover/banner image here.'],
                        'remove_logo' => ['type' => 'BOOLEAN', 'description' => 'Set true only when merchant explicitly asks to remove/delete the store logo.'],
                    ],
                ],
            ],
            [
                'name' => 'update_store_cover',
                'description' => 'Stage updating the main storefront COVER / HERO BANNER image ONLY (does NOT change the store logo). Use the uploaded image path directly without asking the merchant for a file path.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'image_path' => ['type' => 'STRING', 'description' => 'Uploaded image path under ai-uploads/{tenant_id}/'],
                        'title' => ['type' => 'STRING', 'description' => 'Optional banner title'],
                        'link' => ['type' => 'STRING', 'description' => 'Optional banner click link'],
                    ],
                    'required' => ['image_path'],
                ],
            ],
            [
                'name' => 'delete_store_logo',
                'description' => 'Stage deleting/removing the current store LOGO only (requires merchant confirmation button). Does NOT touch banners or products.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'list_conversion_api_pixels',
                'description' => 'List Conversion API (CAPI) pixels configured for the store with access tokens masked.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'upsert_conversion_api_pixel',
                'description' => 'Stage adding or updating a Conversion API pixel (meta/facebook, tiktok, snapchat) (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'platform' => ['type' => 'STRING', 'description' => 'facebook, meta, tiktok, or snapchat'],
                        'pixel_id' => ['type' => 'STRING'],
                        'access_token' => ['type' => 'STRING'],
                        'test_event_code' => ['type' => 'STRING'],
                        'note' => ['type' => 'STRING'],
                        'is_active' => ['type' => 'BOOLEAN'],
                        'also_save_store_pixel' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['platform', 'pixel_id'],
                ],
            ],
            [
                'name' => 'delete_conversion_api_pixel',
                'description' => 'Stage deleting a Conversion API pixel (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'pixel_record_id' => ['type' => 'INTEGER'],
                        'platform' => ['type' => 'STRING'],
                        'pixel_id' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'get_auto_confirm_settings',
                'description' => 'Get WhatsApp auto-confirmation settings and wallet balance.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_auto_confirm_settings',
                'description' => 'Stage updating WhatsApp auto-confirmation settings (requires confirmation and wallet balance >= 3 when enabling).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'enabled' => ['type' => 'BOOLEAN'],
                        'wait_hours' => ['type' => 'INTEGER'],
                        'template' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'get_store_theme',
                'description' => 'Get active store theme, available themes, colors, fonts, and homepage sections.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_store_theme',
                'description' => 'Stage updating store theme, colors, font, or homepage sections (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'theme_slug' => ['type' => 'STRING'],
                        'primary_color' => ['type' => 'STRING'],
                        'secondary_color' => ['type' => 'STRING'],
                        'background_color' => ['type' => 'STRING'],
                        'font_family' => ['type' => 'STRING'],
                        'header_layout' => ['type' => 'STRING'],
                        'banner_layout' => ['type' => 'STRING'],
                        'border_radius' => ['type' => 'STRING'],
                        'homepage_sections' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT']],
                    ],
                ],
            ],
            [
                'name' => 'revert_store_theme',
                'description' => 'Stage reverting store theme settings to the previous snapshot (requires confirmation).',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'get_store_domain',
                'description' => 'Get current store subdomain slug, custom domain, and storefront URL.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_store_domain',
                'description' => 'Stage changing the store subdomain slug (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'slug' => ['type' => 'STRING'],
                    ],
                    'required' => ['slug'],
                ],
            ],
            [
                'name' => 'list_blacklist',
                'description' => 'List blocked phone numbers, IPs, and emails for the store.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'add_blacklist_record',
                'description' => 'Stage adding a phone, IP, or email to the store blacklist (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'type' => ['type' => 'STRING', 'description' => 'phone, ip, or email'],
                        'value' => ['type' => 'STRING'],
                        'reason' => ['type' => 'STRING'],
                    ],
                    'required' => ['type', 'value'],
                ],
            ],
            [
                'name' => 'remove_blacklist_record',
                'description' => 'Stage removing a record from the store blacklist (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'record_id' => ['type' => 'INTEGER'],
                        'value' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'list_store_ratings',
                'description' => 'List customer store ratings and average score.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_store_rating',
                'description' => 'Stage hiding, showing, or deleting a store rating (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'rating_id' => ['type' => 'INTEGER'],
                        'is_visible' => ['type' => 'BOOLEAN'],
                        'delete' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['rating_id'],
                ],
            ],
            [
                'name' => 'get_subscription_and_wallet',
                'description' => 'Get store subscription status, wallet balance, recent transactions, deposit requests, and official transfer payment numbers.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'submit_wallet_deposit',
                'description' => 'Stage submitting a manual wallet deposit or subscription payment receipt (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'request_type' => ['type' => 'STRING', 'description' => 'wallet or subscription'],
                        'plan_type' => ['type' => 'STRING', 'description' => 'monthly (for subscription requests)'],
                        'amount' => ['type' => 'INTEGER'],
                        'payment_method' => ['type' => 'STRING', 'description' => 'vodafone_cash or instapay'],
                        'payment_reference' => ['type' => 'STRING', 'description' => 'Sender phone number or InstaPay address'],
                        'receipt_path' => ['type' => 'STRING', 'description' => 'Uploaded screenshot path under ai-uploads/{tenant_id}/'],
                    ],
                    'required' => ['amount', 'payment_method', 'payment_reference', 'receipt_path'],
                ],
            ],
            [
                'name' => 'list_payment_gateways',
                'description' => 'List payment gateways and their active status (no raw secrets exposed).',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'list_api_keys',
                'description' => 'List store API keys with masked values.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'revoke_api_key',
                'description' => 'Stage revoking an API key (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'api_key_id' => ['type' => 'INTEGER'],
                        'name' => ['type' => 'STRING'],
                    ],
                ],
            ],
            [
                'name' => 'list_webhooks',
                'description' => 'List outgoing webhooks without exposing raw secret.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'update_webhook',
                'description' => 'Stage enabling or disabling an outgoing webhook (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'webhook_id' => ['type' => 'INTEGER'],
                        'is_active' => ['type' => 'BOOLEAN'],
                    ],
                    'required' => ['webhook_id', 'is_active'],
                ],
            ],
            [
                'name' => 'list_landing_pages',
                'description' => 'List store landing pages with views and conversions.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
            ],
            [
                'name' => 'create_landing_page',
                'description' => 'Stage creating a new landing page (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'title' => ['type' => 'STRING'],
                        'slug' => ['type' => 'STRING'],
                        'template' => ['type' => 'STRING', 'description' => 'classic, countdown, product_showcase, product_detail'],
                        'color_theme' => ['type' => 'STRING'],
                        'is_active' => ['type' => 'BOOLEAN'],
                        'seo_title' => ['type' => 'STRING'],
                        'seo_description' => ['type' => 'STRING'],
                    ],
                    'required' => ['title'],
                ],
            ],
            [
                'name' => 'update_landing_page',
                'description' => 'Stage updating an existing landing page (requires confirmation).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'landing_page_id' => ['type' => 'INTEGER'],
                        'title' => ['type' => 'STRING'],
                        'slug' => ['type' => 'STRING'],
                        'template' => ['type' => 'STRING'],
                        'color_theme' => ['type' => 'STRING'],
                        'is_active' => ['type' => 'BOOLEAN'],
                        'seo_title' => ['type' => 'STRING'],
                        'seo_description' => ['type' => 'STRING'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Execute a read tool immediately or stage a write tool as pending_confirmation.
     *
     * @param  array<string, mixed>  $args
     * @return array{result: array<string, mixed>, action_log: AiActionLog|null}
     */
    public function executeTool(
        Tenant $tenant,
        User $user,
        int $conversationId,
        ?int $messageId,
        string $toolName,
        array $args
    ): array {
        // Explicit hard block on bulk deletion
        if (str_contains($toolName, 'bulk_delete')) {
            return [
                'result' => ['error' => 'الحذف الجماعي غير مسموح تماماً حفاظاً على بيانات متجرك. يمكنك حذف عنصر واحد فقط في كل مرة بتأكيد مباشر.'],
                'action_log' => null,
            ];
        }

        return match ($toolName) {
            // Read tools
            'get_store_overview' => ['result' => $this->getStoreOverview($tenant), 'action_log' => null],
            'get_sales_and_revenue_report' => ['result' => $this->getSalesAndRevenueReport($tenant, $args), 'action_log' => null],
            'get_low_stock_products' => ['result' => $this->getLowStockProducts($tenant, $args), 'action_log' => null],
            'calculate_order_quote' => ['result' => $this->calculateOrderQuote($tenant, $args), 'action_log' => null],
            'search_products' => ['result' => $this->searchProducts($tenant, $args), 'action_log' => null],
            'list_categories' => ['result' => $this->listCategories($tenant), 'action_log' => null],
            'search_orders' => ['result' => $this->searchOrders($tenant, $args), 'action_log' => null],
            'get_order_details' => ['result' => $this->getOrderDetails($tenant, $args), 'action_log' => null],
            'list_abandoned_carts' => ['result' => $this->listAbandonedCarts($tenant, $args), 'action_log' => null],
            'list_shipping_governorates' => ['result' => $this->listShippingGovernorates($tenant), 'action_log' => null],
            'list_shipping_gateways' => ['result' => $this->listShippingGateways($tenant), 'action_log' => null],
            'list_coupons' => ['result' => $this->listCoupons($tenant), 'action_log' => null],
            'list_banners' => ['result' => $this->listBanners($tenant), 'action_log' => null],
            'get_store_settings' => ['result' => $this->getStoreSettings($tenant), 'action_log' => null],
            'list_conversion_api_pixels' => ['result' => $this->listConversionApiPixels($tenant), 'action_log' => null],
            'get_auto_confirm_settings' => ['result' => $this->getAutoConfirmSettings($tenant), 'action_log' => null],
            'get_store_theme' => ['result' => $this->getStoreTheme($tenant), 'action_log' => null],
            'get_store_domain' => ['result' => $this->getStoreDomain($tenant), 'action_log' => null],
            'list_blacklist' => ['result' => $this->listBlacklist($tenant), 'action_log' => null],
            'list_store_ratings' => ['result' => $this->listStoreRatings($tenant), 'action_log' => null],
            'get_subscription_and_wallet' => ['result' => $this->getSubscriptionAndWallet($tenant), 'action_log' => null],
            'list_payment_gateways' => ['result' => $this->listPaymentGateways($tenant), 'action_log' => null],
            'list_api_keys' => ['result' => $this->listApiKeys($tenant), 'action_log' => null],
            'list_webhooks' => ['result' => $this->listWebhooks($tenant), 'action_log' => null],
            'list_landing_pages' => ['result' => $this->listLandingPages($tenant), 'action_log' => null],
            'queue_next_steps' => ['result' => $this->queueNextSteps($conversationId, $args), 'action_log' => null],

            // Staged write tools (all require merchant confirmation button)
            'create_product' => $this->stageCreateProduct($tenant, $user, $conversationId, $messageId, $args),
            'update_product' => $this->stageUpdateProduct($tenant, $user, $conversationId, $messageId, $args),
            'bulk_update_products' => $this->stageBulkUpdateProducts($tenant, $user, $conversationId, $messageId, $args),
            'delete_product' => $this->stageDeleteProduct($tenant, $user, $conversationId, $messageId, $args),
            'create_main_category' => $this->stageCreateMainCategory($tenant, $user, $conversationId, $messageId, $args),
            'update_main_category' => $this->stageUpdateMainCategory($tenant, $user, $conversationId, $messageId, $args),
            'delete_main_category' => $this->stageDeleteMainCategory($tenant, $user, $conversationId, $messageId, $args),
            'create_category' => $this->stageCreateCategory($tenant, $user, $conversationId, $messageId, $args),
            'update_category' => $this->stageUpdateCategory($tenant, $user, $conversationId, $messageId, $args),
            'delete_category' => $this->stageDeleteCategory($tenant, $user, $conversationId, $messageId, $args),
            'update_order_status' => $this->stageUpdateOrderStatus($tenant, $user, $conversationId, $messageId, $args),
            'create_shipping_governorate' => $this->stageCreateShippingGovernorate($tenant, $user, $conversationId, $messageId, $args),
            'update_shipping_governorate' => $this->stageUpdateShippingGovernorate($tenant, $user, $conversationId, $messageId, $args),
            'bulk_update_shipping_governorates' => $this->stageBulkUpdateShippingGovernorates($tenant, $user, $conversationId, $messageId, $args),
            'delete_shipping_governorate' => $this->stageDeleteShippingGovernorate($tenant, $user, $conversationId, $messageId, $args),
            'create_coupon' => $this->stageCreateCoupon($tenant, $user, $conversationId, $messageId, $args),
            'update_coupon' => $this->stageUpdateCoupon($tenant, $user, $conversationId, $messageId, $args),
            'delete_coupon' => $this->stageDeleteCoupon($tenant, $user, $conversationId, $messageId, $args),
            'create_banner' => $this->stageCreateBanner($tenant, $user, $conversationId, $messageId, $args),
            'update_banner' => $this->stageUpdateBanner($tenant, $user, $conversationId, $messageId, $args),
            'delete_banner' => $this->stageDeleteBanner($tenant, $user, $conversationId, $messageId, $args),
            'update_store_settings' => $this->stageUpdateStoreSettings($tenant, $user, $conversationId, $messageId, $args),
            'update_store_cover' => $this->stageUpdateStoreCover($tenant, $user, $conversationId, $messageId, $args),
            'delete_store_logo' => $this->stageDeleteStoreLogo($tenant, $user, $conversationId, $messageId),
            'upsert_conversion_api_pixel' => $this->stageUpsertConversionApiPixel($tenant, $user, $conversationId, $messageId, $args),
            'delete_conversion_api_pixel' => $this->stageDeleteConversionApiPixel($tenant, $user, $conversationId, $messageId, $args),
            'update_auto_confirm_settings' => $this->stageUpdateAutoConfirmSettings($tenant, $user, $conversationId, $messageId, $args),
            'update_store_theme' => $this->stageUpdateStoreTheme($tenant, $user, $conversationId, $messageId, $args),
            'revert_store_theme' => $this->stageRevertStoreTheme($tenant, $user, $conversationId, $messageId),
            'update_store_domain' => $this->stageUpdateStoreDomain($tenant, $user, $conversationId, $messageId, $args),
            'add_blacklist_record' => $this->stageAddBlacklistRecord($tenant, $user, $conversationId, $messageId, $args),
            'remove_blacklist_record' => $this->stageRemoveBlacklistRecord($tenant, $user, $conversationId, $messageId, $args),
            'update_store_rating' => $this->stageUpdateStoreRating($tenant, $user, $conversationId, $messageId, $args),
            'submit_wallet_deposit' => $this->stageSubmitWalletDeposit($tenant, $user, $conversationId, $messageId, $args),
            'revoke_api_key' => $this->stageRevokeApiKey($tenant, $user, $conversationId, $messageId, $args),
            'update_webhook' => $this->stageUpdateWebhook($tenant, $user, $conversationId, $messageId, $args),
            'create_landing_page' => $this->stageCreateLandingPage($tenant, $user, $conversationId, $messageId, $args),
            'update_landing_page' => $this->stageUpdateLandingPage($tenant, $user, $conversationId, $messageId, $args),

            default => [
                'result' => ['error' => "الأداة غير مدعومة حالياً: {$toolName}"],
                'action_log' => null,
            ],
        };
    }

    /**
     * Execute a staged action after the merchant clicks the Confirm button.
     */
    public function executeConfirmedAction(Tenant $tenant, AiActionLog $log): AiActionLog
    {
        if ((int) $log->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException('غير مصرح لك بتأكيد هذا الإجراء.');
        }

        if ($log->status !== 'pending_confirmation') {
            throw new RuntimeException('لا يمكن تنفيذ هذا الإجراء في حالته الحالية.');
        }

        $payload = is_array($log->payload) ? $log->payload : [];

        try {
            $result = DB::transaction(function () use ($tenant, $log, $payload): array {
                return match ($log->action_type) {
                    'create_product' => $this->applyCreateProduct($tenant, $payload),
                    'update_product' => $this->applyUpdateProduct($tenant, $payload),
                    'bulk_update_products' => $this->applyBulkUpdateProducts($tenant, $payload),
                    'delete_product' => $this->applyDeleteProduct($tenant, $payload),
                    'create_main_category' => $this->applyCreateMainCategory($tenant, $payload),
                    'update_main_category' => $this->applyUpdateMainCategory($tenant, $payload),
                    'delete_main_category' => $this->applyDeleteMainCategory($tenant, $payload),
                    'create_category' => $this->applyCreateCategory($tenant, $payload),
                    'update_category' => $this->applyUpdateCategory($tenant, $payload),
                    'delete_category' => $this->applyDeleteCategory($tenant, $payload),
                    'update_order_status' => $this->applyUpdateOrderStatus($tenant, $payload),
                    'create_shipping_governorate' => $this->applyCreateShippingGovernorate($tenant, $payload),
                    'update_shipping_governorate' => $this->applyUpdateShippingGovernorate($tenant, $payload),
                    'bulk_update_shipping_governorates' => $this->applyBulkUpdateShippingGovernorates($tenant, $payload),
                    'delete_shipping_governorate' => $this->applyDeleteShippingGovernorate($tenant, $payload),
                    'create_coupon' => $this->applyCreateCoupon($tenant, $payload),
                    'update_coupon' => $this->applyUpdateCoupon($tenant, $payload),
                    'delete_coupon' => $this->applyDeleteCoupon($tenant, $payload),
                    'create_banner' => $this->applyCreateBanner($tenant, $payload),
                    'update_banner' => $this->applyUpdateBanner($tenant, $payload),
                    'delete_banner' => $this->applyDeleteBanner($tenant, $payload),
                    'update_store_settings' => $this->applyUpdateStoreSettings($tenant, $payload),
                    'update_store_cover' => $this->applyUpdateStoreCover($tenant, $payload),
                    'delete_store_logo' => $this->applyDeleteStoreLogo($tenant),
                    'upsert_conversion_api_pixel' => $this->applyUpsertConversionApiPixel($tenant, $payload),
                    'delete_conversion_api_pixel' => $this->applyDeleteConversionApiPixel($tenant, $payload),
                    'update_auto_confirm_settings' => $this->applyUpdateAutoConfirmSettings($tenant, $payload),
                    'update_store_theme' => $this->applyUpdateStoreTheme($tenant, $payload),
                    'revert_store_theme' => $this->applyRevertStoreTheme($tenant, $payload),
                    'update_store_domain' => $this->applyUpdateStoreDomain($tenant, $payload),
                    'add_blacklist_record' => $this->applyAddBlacklistRecord($tenant, $payload),
                    'remove_blacklist_record' => $this->applyRemoveBlacklistRecord($tenant, $payload),
                    'update_store_rating' => $this->applyUpdateStoreRating($tenant, $payload),
                    'submit_wallet_deposit' => $this->applySubmitWalletDeposit($tenant, $payload),
                    'revoke_api_key' => $this->applyRevokeApiKey($tenant, $payload),
                    'update_webhook' => $this->applyUpdateWebhook($tenant, $payload),
                    'create_landing_page' => $this->applyCreateLandingPage($tenant, $payload),
                    'update_landing_page' => $this->applyUpdateLandingPage($tenant, $payload),
                    default => throw new RuntimeException('نوع الإجراء غير مدعوم للتأكيد.'),
                };
            });

            $log->update([
                'status' => 'executed',
                'entity_id' => $result['entity_id'] ?? $log->entity_id,
                'after_data' => $result['after_data'] ?? $log->after_data,
                'target_url' => $result['target_url'] ?? $log->target_url,
                'confirmed_at' => now(),
                'error_message' => null,
            ]);

            return $log->fresh();
        } catch (\Throwable $e) {
            $log->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    // =========================================================================
    // Currency & Common Helpers
    // =========================================================================

    private function getCurrencyMeta(Tenant $tenant): array
    {
        $countryCode = strtoupper((string) ($tenant->country_code ?? 'EG'));
        $code = strtoupper((string) ($tenant->base_currency ?? ($countryCode === 'SA' ? 'SAR' : 'EGP')));
        $symbol = match ($code) {
            'SAR' => 'ر.س',
            'USD' => '$',
            'AED' => 'د.إ',
            'KWD' => 'د.ك',
            default => 'ج.م',
        };
        $walletCode = strtoupper((string) ($tenant->wallet_currency ?? 'EGP'));
        $walletSymbol = $walletCode === 'USD' ? '$' : ($walletCode === 'SAR' ? 'ر.س' : 'ج.م');

        return [
            'country_code' => $countryCode,
            'code' => $code,
            'symbol' => $symbol,
            'wallet_code' => $walletCode,
            'wallet_symbol' => $walletSymbol,
            'region_word' => $countryCode === 'SA' ? 'منطقة' : 'محافظة',
        ];
    }

    private function sanitizeTenantUploadPath(Tenant $tenant, ?string $path): ?string
    {
        if (!is_string($path) || trim($path) === '') {
            return null;
        }

        $clean = ltrim(str_replace('\\', '/', trim($path)), '/');
        if (str_contains($clean, '..')) {
            return null;
        }

        $expectedPrefix = "ai-uploads/{$tenant->id}/";
        if (!str_starts_with($clean, $expectedPrefix)) {
            return null;
        }

        return $clean;
    }

    private function normalizeArabicText(string $text): string
    {
        $s = mb_strtolower(trim($text));
        $s = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $s);
        $s = str_replace('ة', 'ه', $s);
        $s = str_replace('ى', 'ي', $s);
        $s = str_replace(['ـ', 'ً', 'ٌ', 'ٍ', 'َ', 'ُ', 'ِ', 'ّ', 'ْ'], '', $s);
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return trim($s);
    }

    private function stripArabicDefiniteArticle(string $normalizedText): string
    {
        $words = array_filter(explode(' ', $normalizedText));
        $stripped = array_map(function (string $w): string {
            if (mb_strlen($w) >= 4 && str_starts_with($w, 'ال')) {
                return mb_substr($w, 2);
            }
            return $w;
        }, $words);

        return trim(implode(' ', $stripped));
    }

    /**
     * Narrow a list of same-name products using optional hints from the model/merchant.
     * Candidates are ordered oldest-first so `choice_number` is stable between calls.
     *
     * @param  array<int, Product>  $matches
     * @param  array<string, mixed>  $args
     * @return array<int, Product>
     */
    private function narrowDuplicateProducts(Tenant $tenant, array $matches, array $args): array
    {
        usort($matches, fn (Product $a, Product $b) => $a->id <=> $b->id);
        $filtered = $matches;

        if (isset($args['choice_number']) && (int) $args['choice_number'] > 0) {
            $idx = (int) $args['choice_number'] - 1;
            if (isset($matches[$idx])) {
                return [$matches[$idx]];
            }
        }

        $apply = function (callable $fn) use (&$filtered): void {
            $next = array_values(array_filter($filtered, $fn));
            if (!empty($next)) {
                $filtered = $next;
            }
        };

        if (isset($args['current_price']) && (int) $args['current_price'] > 0) {
            $cp = (int) $args['current_price'];
            $apply(fn (Product $p) => (int) round((float) $p->price) === $cp);
        }
        if (isset($args['current_price_before']) && (int) $args['current_price_before'] > 0) {
            $cpb = (int) $args['current_price_before'];
            $apply(fn (Product $p) => (int) round((float) $p->price_before) === $cpb);
        }
        if (isset($args['current_stock'])) {
            $cs = (int) $args['current_stock'];
            $apply(fn (Product $p) => (int) $p->stock === $cs);
        }
        if (array_key_exists('has_image', $args) && $args['has_image'] !== null && $args['has_image'] !== '') {
            $want = filter_var($args['has_image'], FILTER_VALIDATE_BOOLEAN);
            $apply(fn (Product $p) => $this->productHasAnyImage($p) === $want);
        }
        if (!empty($args['description_hint'])) {
            $hint = $this->normalizeArabicText((string) $args['description_hint']);
            $apply(fn (Product $p) => $hint !== '' && str_contains($this->normalizeArabicText((string) $p->description), $hint));
        }
        if (!empty($args['filter_category_name'])) {
            $fCat = $this->findMatchingCategory($tenant, null, (string) $args['filter_category_name']);
            if ($fCat) {
                $apply(fn (Product $p) => (int) $p->category_id === $fCat->id);
            }
        }
        if (!empty($args['pick'])) {
            $pick = strtolower(trim((string) $args['pick']));
            if (in_array($pick, ['newest', 'latest', 'الأحدث', 'احدث', 'الاحدث'], true)) {
                $filtered = [end($filtered)];
            } elseif (in_array($pick, ['oldest', 'first', 'الأقدم', 'اقدم', 'الاقدم'], true)) {
                $filtered = [reset($filtered)];
            }
        }
        return $filtered;
    }

    private function productHasAnyImage(Product $p): bool
    {
        if (!empty($p->main_image_path)) {
            return true;
        }

        return $p->images()->exists();
    }

    /**
     * Numbered candidate list with real distinguishing features (no raw IDs shown to the merchant).
     *
     * @param  array<int, Product>  $matches
     * @return array<int, array<string, mixed>>
     */
    private function buildProductCandidateList(Tenant $tenant, array $matches): array
    {
        usort($matches, fn (Product $a, Product $b) => $a->id <=> $b->id);
        $curr = $this->getCurrencyMeta($tenant);
        $list = [];
        foreach ($matches as $i => $p) {
            $pb = (int) round((float) $p->price_before);
            $price = (int) round((float) $p->price);
            $desc = trim(preg_replace('/\s+/u', ' ', (string) $p->description) ?? '');
            $list[] = [
                'choice_number' => $i + 1,
                'name' => $p->name,
                'price' => $price,
                'price_before' => $pb > $price ? $pb : 'غير محدد',
                'currency' => $curr['symbol'],
                'stock' => (int) $p->stock,
                'category_name' => $p->category?->name_ar ?: $p->category?->name ?: 'بدون قسم',
                'image' => $this->productHasAnyImage($p) ? 'بصورة' : 'من غير صورة',
                'description' => $desc !== '' ? mb_substr($desc, 0, 60) : 'بدون وصف',
                'added_at' => $p->created_at?->format('Y-m-d H:i'),
            ];
        }

        return $list;
    }

    private function findMatchingProducts(Tenant $tenant, ?int $productId, ?string $query, int $limit = 25): array
    {
        if ($productId) {
            $single = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->with('category')
                ->find($productId);

            return $single ? [$single] : [];
        }

        $all = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('category')
            ->orderByDesc('id')
            ->get();

        $cleanQuery = trim((string) $query);
        if ($cleanQuery === '') {
            return $all->take($limit)->values()->all();
        }

        $normQuery = $this->normalizeArabicText($cleanQuery);
        $normNoAl = $this->stripArabicDefiniteArticle($normQuery);
        $stopWords = [
            'في', 'من', 'على', 'بوكس', 'المنتج', 'منتج', 'بتاع', 'بتاعه', 'بتاعت',
            'اللي', 'ده', 'دي', 'دول', 'اسمه', 'باسم', 'سعره', 'مخزونه', 'وصفه',
        ];
        $queryTokens = array_values(array_filter(
            explode(' ', $normNoAl),
            fn (string $t) => mb_strlen($t) >= 2 && !in_array($t, $stopWords, true)
        ));
        if (empty($queryTokens)) {
            $queryTokens = array_values(array_filter(explode(' ', $normNoAl)));
        }

        // Priority 1: Exact normalized name matches (returns only exact matches so 1 exact match never collides with partial siblings)
        $exactMatches = [];
        foreach ($all as $product) {
            $normName = $this->normalizeArabicText((string) $product->name);
            $normNameNoAl = $this->stripArabicDefiniteArticle($normName);
            if ($normName === $normQuery || $normNameNoAl === $normNoAl) {
                $exactMatches[] = $product;
            }
        }
        if (!empty($exactMatches)) {
            return array_slice($exactMatches, 0, $limit);
        }

        // Priority 2: Products whose normalized name contains ALL distinctive query tokens
        if (!empty($queryTokens)) {
            $allTokenMatches = [];
            foreach ($all as $product) {
                $normName = $this->normalizeArabicText((string) $product->name);
                $normNameNoAl = $this->stripArabicDefiniteArticle($normName);
                $matchedAll = true;
                foreach ($queryTokens as $token) {
                    if (!str_contains($normNameNoAl, $token) && !str_contains($normName, $token)) {
                        $matchedAll = false;
                        break;
                    }
                }
                if ($matchedAll) {
                    $allTokenMatches[] = $product;
                }
            }
            if (!empty($allTokenMatches)) {
                return array_slice($allTokenMatches, 0, $limit);
            }
        }

        $scored = [];
        foreach ($all as $product) {
            $normName = $this->normalizeArabicText((string) $product->name);
            $normNameNoAl = $this->stripArabicDefiniteArticle($normName);
            $normDesc = $this->normalizeArabicText((string) ($product->description ?? ''));
            $haystack = $normName . ' ' . $normNameNoAl . ' ' . $normDesc;

            $score = 0;
            if (str_contains($normName, $normQuery) || str_contains($normNameNoAl, $normNoAl)) {
                $score += 60;
            }

            $matchedTokens = 0;
            foreach ($queryTokens as $token) {
                if (str_contains($normNameNoAl, $token) || str_contains($normName, $token)) {
                    $score += 20;
                    $matchedTokens++;
                } elseif (str_contains($haystack, $token)) {
                    $score += 8;
                    $matchedTokens++;
                }
            }

            if ($score > 0 && ($matchedTokens > 0 || str_contains($normName, $normQuery))) {
                $scored[] = ['product' => $product, 'score' => $score];
            }
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice(array_column($scored, 'product'), 0, $limit);
    }

    private function findMatchingCategory(Tenant $tenant, ?int $id, ?string $name): ?Category
    {
        if ($id) {
            return Category::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find($id);
        }

        $cleanName = trim((string) $name);
        if ($cleanName === '') {
            return null;
        }

        $normTarget = $this->stripArabicDefiniteArticle($this->normalizeArabicText($cleanName));
        $cats = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->get();

        foreach ($cats as $cat) {
            foreach ([$cat->name, $cat->name_ar, $cat->name_en] as $candidate) {
                if (!$candidate) {
                    continue;
                }
                if ($this->stripArabicDefiniteArticle($this->normalizeArabicText($candidate)) === $normTarget) {
                    return $cat;
                }
            }
        }

        foreach ($cats as $cat) {
            foreach ([$cat->name, $cat->name_ar, $cat->name_en] as $candidate) {
                if (!$candidate) {
                    continue;
                }
                $nc = $this->stripArabicDefiniteArticle($this->normalizeArabicText($candidate));
                if ($normTarget !== '' && (str_contains($nc, $normTarget) || str_contains($normTarget, $nc))) {
                    return $cat;
                }
            }
        }

        return null;
    }

    private function findMatchingShippingGovernorate(Tenant $tenant, ?int $id, ?string $name): ?ShippingGovernorate
    {
        if ($id) {
            return ShippingGovernorate::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find($id);
        }

        $cleanName = trim((string) $name);
        if ($cleanName === '') {
            return null;
        }

        $normTarget = $this->stripArabicDefiniteArticle($this->normalizeArabicText($cleanName));
        $govs = ShippingGovernorate::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->get();

        foreach ($govs as $gov) {
            if ($this->stripArabicDefiniteArticle($this->normalizeArabicText($gov->name)) === $normTarget) {
                return $gov;
            }
        }

        foreach ($govs as $gov) {
            $ng = $this->stripArabicDefiniteArticle($this->normalizeArabicText($gov->name));
            if ($normTarget !== '' && (str_contains($ng, $normTarget) || str_contains($normTarget, $ng))) {
                return $gov;
            }
        }

        return null;
    }

    private function resolveBannerForTenant(Tenant $tenant, array $args): ?Banner
    {
        if (!empty($args['banner_id'])) {
            return Banner::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find((int) $args['banner_id']);
        }

        $title = trim((string) ($args['title'] ?? ''));
        $banners = Banner::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('order')
            ->get();

        if ($title !== '') {
            $normTarget = $this->normalizeArabicText($title);
            foreach ($banners as $b) {
                if ($this->normalizeArabicText((string) $b->title) === $normTarget) {
                    return $b;
                }
            }
            foreach ($banners as $b) {
                if ($normTarget !== '' && str_contains($this->normalizeArabicText((string) $b->title), $normTarget)) {
                    return $b;
                }
            }
        }

        return $banners->count() === 1 ? $banners->first() : null;
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? $phone;
        if (strlen($digits) <= 6) {
            return '••••';
        }
        return substr($digits, 0, 3) . '••••' . substr($digits, -3);
    }

    private function maskSecretValue(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) <= 8) {
            return '••••••••';
        }
        return substr($trimmed, 0, 4) . '••••' . substr($trimmed, -4);
    }

    private function extractPixelId(?string $input): ?string
    {
        $raw = trim((string) $input);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/fbq\s*\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{5,})[\'"]/i', $raw, $m)) {
            return $m[1];
        }
        if (preg_match('/ttq\.load\s*\(\s*[\'"]([A-Z0-9]{6,})[\'"]/i', $raw, $m)) {
            return $m[1];
        }
        if (preg_match('/snaptr\s*\(\s*[\'"]init[\'"]\s*,\s*[\'"]([a-f0-9-]{10,})[\'"]/i', $raw, $m)) {
            return $m[1];
        }
        if (preg_match('/\b(G-[A-Z0-9]{6,}|UA-\d+-\d+)\b/i', $raw, $m)) {
            return strtoupper($m[1]);
        }

        return $raw;
    }

    private function formatDescriptionLines(?string $desc): ?string
    {
        if ($desc === null) {
            return null;
        }
        $clean = str_replace(['**', '__'], '', $desc);
        $clean = preg_replace('/^[ \t]*[#*•\-]+[ \t]*/mu', '', $clean) ?? $clean;
        $clean = preg_replace("/\r\n|\r/", "\n", $clean) ?? $clean;
        $lines = array_values(array_filter(array_map('trim', explode("\n", $clean)), fn (string $l) => $l !== ''));
        return empty($lines) ? null : implode("\n", $lines);
    }

    private function normalizePriceTiersInput(array $tiers, int $basePrice = 0): array
    {
        $normalized = [];
        foreach ($tiers as $tier) {
            if (!is_array($tier)) {
                continue;
            }
            $minQty = (int) ($tier['min_qty'] ?? 0);
            if ($minQty < 1) {
                continue;
            }

            $unitPrice = isset($tier['unit_price']) ? (int) round((float) $tier['unit_price']) : 0;
            $totalPrice = isset($tier['total_price']) ? (int) round((float) $tier['total_price']) : 0;
            $legacyPrice = isset($tier['price']) ? (int) round((float) $tier['price']) : 0;

            if ($unitPrice > 0) {
                $finalTotal = $unitPrice * $minQty;
            } elseif ($totalPrice > 0) {
                $finalTotal = $totalPrice;
            } elseif ($legacyPrice > 0) {
                // If caller passed a per-piece price (smaller than base selling price) for qty >= 2, convert to bundle total
                $finalTotal = ($basePrice > 0 && $minQty >= 2 && $legacyPrice < $basePrice)
                    ? ($legacyPrice * $minQty)
                    : $legacyPrice;
            } else {
                continue;
            }

            $normalized[] = ['min_qty' => $minQty, 'price' => $finalTotal];
        }
        usort($normalized, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);
        return $normalized;
    }

    private function collectPriceTierWarnings(int $basePrice, ?array $priceTiers, string $symbol): array
    {
        if ($basePrice <= 0 || empty($priceTiers)) {
            return [];
        }
        $warnings = [];
        foreach ($priceTiers as $tier) {
            $minQty = (int) ($tier['min_qty'] ?? 0);
            $tierPrice = (int) ($tier['price'] ?? 0);
            if ($minQty > 0 && $tierPrice > 0) {
                $perUnit = $tierPrice / $minQty;
                if ($perUnit >= $basePrice) {
                    $warnings[] = "تنبيه: سعر القطعة في شريحة {$minQty} قطع (" . round($perUnit) . " {$symbol}) أعلى من أو يساوي السعر الأساسي ({$basePrice} {$symbol}).";
                }
            }
        }
        return $warnings;
    }

    private function normalizeVariantsStockInput(array $rows, int $fallbackPrice = 0): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawQty = $row['qty'] ?? $row['stock'] ?? $row['quantity'] ?? null;
            $item = [
                'size' => isset($row['size']) && trim((string) $row['size']) !== '' ? trim((string) $row['size']) : null,
                'color' => isset($row['color']) && trim((string) $row['color']) !== '' ? trim((string) $row['color']) : null,
                'qty' => $rawQty !== null && $rawQty !== '' ? max(0, (int) $rawQty) : 100,
            ];
            if (isset($row['price']) && (int) round((float) $row['price']) > 0) {
                $item['price'] = (int) round((float) $row['price']);
            } elseif ($fallbackPrice > 0) {
                $item['price'] = $fallbackPrice;
            }
            if (!empty($row['options']) && is_array($row['options'])) {
                $item['options'] = $row['options'];
            }
            $normalized[] = $item;
        }
        return $normalized;
    }

    private function recordLog(
        Tenant $tenant,
        User $user,
        int $conversationId,
        ?int $messageId,
        string $actionType,
        ?string $entityType,
        ?int $entityId,
        string $summary,
        array $payload,
        ?array $beforeData = null,
        ?array $afterData = null,
        ?string $targetUrl = null
    ): AiActionLog {
        return AiActionLog::create([
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'action_type' => $actionType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'summary' => Str::limit($summary, 250),
            'status' => 'pending_confirmation',
            'requires_confirmation' => true,
            'payload' => $payload,
            'before_data' => $beforeData,
            'after_data' => $afterData,
            'target_url' => $targetUrl,
        ]);
    }

    private function formatProductForSearch(Product $p, array $currency): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'price' => (int) round((float) $p->price),
            'price_before' => (int) round((float) ($p->price_before ?? 0)),
            'currency' => $currency['code'],
            'currency_symbol' => $currency['symbol'],
            'stock' => (int) $p->stock,
            'low_stock_threshold' => (int) ($p->low_stock_threshold ?? 5),
            'shipping_type' => $p->shipping_type ?? 'governorate',
            'category_id' => $p->category_id,
            'category_name' => $p->category?->name_ar ?: $p->category?->name,
            'description' => $p->description,
            'sizes' => $p->sizes ?: [],
            'colors' => Product::extractColorNames($p->colors),
            'custom_variants' => $p->custom_variants ?: [],
            'variants_stock' => $p->variants_stock ?: [],
            'price_tiers' => $p->price_tiers ?: [],
            'main_image_path' => $p->main_image_path,
        ];
    }

    // =========================================================================
    // READ TOOLS
    // =========================================================================

    private function getStoreOverview(Tenant $tenant): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $orders = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $today = Carbon::today();
        $yesterday = Carbon::yesterday();

        $todayOrders = (clone $orders)->whereDate('created_at', $today)->get();
        $yesterdayOrders = (clone $orders)->whereDate('created_at', $yesterday)->get();

        return [
            'store_name' => $tenant->store_name,
            'store_url' => $tenant->getStoreUrl(),
            'country_code' => $curr['country_code'],
            'currency' => $curr['code'],
            'currency_symbol' => $curr['symbol'],
            'wallet_balance' => (float) ($tenant->wallet_balance ?? 0),
            'wallet_currency' => $curr['wallet_code'],
            'total_products' => Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count(),
            'total_categories' => Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count(),
            'total_coupons' => Coupon::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count(),
            'active_abandoned_carts' => AbandonedCart::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('status', '!=', 'converted')
                ->whereNull('recovered_at')
                ->count(),
            'total_orders' => (clone $orders)->count(),
            'today_orders_count' => $todayOrders->count(),
            'today_sales_total' => (int) round((float) $todayOrders->where('status', '!=', 'cancelled')->sum('total')),
            'yesterday_orders_count' => $yesterdayOrders->count(),
            'yesterday_sales_total' => (int) round((float) $yesterdayOrders->where('status', '!=', 'cancelled')->sum('total')),
            'pending_orders_count' => (clone $orders)->where('status', 'pending')->count(),
            'confirmed_orders_count' => (clone $orders)->where('status', 'confirmed')->count(),
            'shipped_orders_count' => (clone $orders)->where('status', 'shipped')->count(),
            'delivered_orders_count' => (clone $orders)->where('status', 'delivered')->count(),
            'cancelled_orders_count' => (clone $orders)->where('status', 'cancelled')->count(),
        ];
    }

    private function getSalesAndRevenueReport(Tenant $tenant, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $period = strtolower(trim((string) ($args['period'] ?? '')));
        $dateFrom = null;
        $dateTo = null;

        if (!empty($args['date_from'])) {
            $dateFrom = Carbon::parse($args['date_from'])->startOfDay();
        }
        if (!empty($args['date_to'])) {
            $dateTo = Carbon::parse($args['date_to'])->endOfDay();
        }

        if (!$dateFrom && !$dateTo) {
            match ($period) {
                'today' => [$dateFrom, $dateTo] = [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()],
                'yesterday' => [$dateFrom, $dateTo] = [Carbon::yesterday()->startOfDay(), Carbon::yesterday()->endOfDay()],
                '7d' => [$dateFrom, $dateTo] = [Carbon::today()->subDays(6)->startOfDay(), Carbon::today()->endOfDay()],
                'this_month' => [$dateFrom, $dateTo] = [Carbon::now()->startOfMonth(), Carbon::now()->endOfDay()],
                default => [$dateFrom, $dateTo] = [Carbon::today()->subDays(29)->startOfDay(), Carbon::today()->endOfDay()],
            };
        }

        $query = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        if ($dateFrom) {
            $query->where('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->where('created_at', '<=', $dateTo);
        }

        $orders = $query->get();
        $activeOrders = $orders->where('status', '!=', 'cancelled');

        $grossSubtotal = (float) $activeOrders->sum('subtotal');
        $totalDiscounts = (float) $activeOrders->sum('discount');
        $totalShipping = (float) $activeOrders->sum('shipping_cost');
        $totalVat = (float) $activeOrders->sum('vat_amount');
        $totalWhatsappCharges = (float) $orders->sum('whatsapp_charge_amount');
        $totalCollected = (float) $activeOrders->sum('total');
        $netRevenueAfterWhatsapp = $totalCollected - $totalWhatsappCharges;

        return [
            'period_from' => $dateFrom?->toDateString(),
            'period_to' => $dateTo?->toDateString(),
            'currency' => $curr['code'],
            'currency_symbol' => $curr['symbol'],
            'total_orders' => $orders->count(),
            'active_orders_count' => $activeOrders->count(),
            'cancelled_orders_count' => $orders->where('status', 'cancelled')->count(),
            'by_status' => [
                'pending' => $orders->where('status', 'pending')->count(),
                'confirmed' => $orders->where('status', 'confirmed')->count(),
                'processing' => $orders->where('status', 'processing')->count(),
                'shipped' => $orders->where('status', 'shipped')->count(),
                'delivered' => $orders->where('status', 'delivered')->count(),
                'cancelled' => $orders->where('status', 'cancelled')->count(),
            ],
            'gross_subtotal' => round($grossSubtotal, 2),
            'total_discounts' => round($totalDiscounts, 2),
            'total_shipping' => round($totalShipping, 2),
            'total_vat' => round($totalVat, 2),
            'whatsapp_charges' => round($totalWhatsappCharges, 2),
            'total_sales_excluding_cancelled' => round($totalCollected, 2),
            'net_after_whatsapp_charges' => round($netRevenueAfterWhatsapp, 2),
            'note' => 'الطلبات الملغاة مستبعدة من إجمالي المبيعات.',
        ];
    }

    private function getLowStockProducts(Tenant $tenant, array $args): array
    {
        $limit = max(1, min(50, (int) ($args['limit'] ?? 20)));
        $overrideThreshold = isset($args['threshold']) ? max(0, (int) $args['threshold']) : null;

        $products = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('stock', 'asc')
            ->get();

        $results = [];
        foreach ($products as $product) {
            $threshold = $overrideThreshold ?? (int) ($product->low_stock_threshold ?? 5);
            $lowVariants = [];
            if (is_array($product->variants_stock)) {
                foreach ($product->variants_stock as $row) {
                    $qty = (int) ($row['qty'] ?? 0);
                    if ($qty <= $threshold) {
                        $lowVariants[] = $row;
                    }
                }
            }

            if ((int) $product->stock <= $threshold || !empty($lowVariants)) {
                $results[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'stock' => (int) $product->stock,
                    'threshold_used' => $threshold,
                    'low_variants' => $lowVariants,
                ];
            }

            if (count($results) >= $limit) {
                break;
            }
        }

        return [
            'count' => count($results),
            'threshold_override' => $overrideThreshold,
            'products' => $results,
        ];
    }

    private function calculateOrderQuote(Tenant $tenant, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $qty = max(1, (int) ($args['quantity'] ?? 1));
        $matches = $this->findMatchingProducts(
            $tenant,
            isset($args['product_id']) ? (int) $args['product_id'] : null,
            $args['product_name'] ?? null,
            5
        );

        if (empty($matches)) {
            return ['error' => 'لم يتم العثور على المنتج المطلوب.'];
        }
        /** @var Product $product */
        $product = $matches[0];

        $unitPrice = (int) round((float) $product->price);
        $size = isset($args['size']) ? trim((string) $args['size']) : null;
        $color = isset($args['color']) ? trim((string) $args['color']) : null;

        if (($size || $color) && is_array($product->variants_stock)) {
            foreach ($product->variants_stock as $row) {
                $matchSize = !$size || (($row['size'] ?? null) === $size);
                $matchColor = !$color || (($row['color'] ?? null) === $color);
                if ($matchSize && $matchColor && isset($row['price']) && (int) $row['price'] > 0) {
                    $unitPrice = (int) round((float) $row['price']);
                    break;
                }
            }
        }

        $subtotal = $unitPrice * $qty;
        $appliedTier = null;
        if (is_array($product->price_tiers) && !empty($product->price_tiers)) {
            $sorted = $this->normalizePriceTiersInput($product->price_tiers);
            foreach ($sorted as $tier) {
                if ($qty >= $tier['min_qty']) {
                    $appliedTier = $tier;
                }
            }
            if ($appliedTier) {
                $bundleUnit = $appliedTier['price'] / $appliedTier['min_qty'];
                $subtotal = (int) round($bundleUnit * $qty);
            }
        }

        $discount = 0;
        $couponCode = trim((string) ($args['coupon_code'] ?? ''));
        $couponNote = null;
        if ($couponCode !== '') {
            $coupon = Coupon::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($couponCode)])
                ->first();
            if ($coupon && $coupon->isValidForOrder($subtotal)) {
                $discount = $coupon->calculateDiscount($subtotal);
            } else {
                $couponNote = 'الكوبون غير صالح أو لم يستوفِ الشروط.';
            }
        }

        $afterDiscount = max(0, $subtotal - $discount);
        $qualifiesFreeShipping = app(\App\Services\FreeShippingService::class)
            ->qualifiesForFreeShipping($afterDiscount, $tenant, $curr['code']);
        $shippingCost = 0;
        $govName = trim((string) ($args['governorate'] ?? ''));
        if (($product->shipping_type ?? 'governorate') === 'free' || $qualifiesFreeShipping) {
            $shippingCost = 0;
        } elseif ($govName !== '') {
            $gov = $this->findMatchingShippingGovernorate($tenant, null, $govName);
            if ($gov) {
                $shippingCost = (int) $gov->price;
            }
        }

        $vatAmount = 0;
        if ($tenant->vat_enabled && (float) ($tenant->vat_rate ?? 0) > 0) {
            $vatAmount = round($afterDiscount * ((float) $tenant->vat_rate / 100), 2);
        }

        $total = $afterDiscount + $shippingCost + $vatAmount;

        return [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'applied_tier' => $appliedTier,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'coupon_note' => $couponNote,
            'shipping_cost' => $shippingCost,
            'shipping_type' => $product->shipping_type ?? 'governorate',
            'vat_amount' => $vatAmount,
            'total' => $total,
            'currency' => $curr['code'],
            'currency_symbol' => $curr['symbol'],
        ];
    }

    private function searchProducts(Tenant $tenant, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $limit = max(1, min(50, (int) ($args['limit'] ?? 25)));
        $matches = $this->findMatchingProducts(
            $tenant,
            isset($args['product_id']) ? (int) $args['product_id'] : null,
            $args['query'] ?? null,
            $limit
        );

        $catFilterId = isset($args['category_id']) ? (int) $args['category_id'] : null;
        if (!$catFilterId && !empty($args['category_name'])) {
            $cat = $this->findMatchingCategory($tenant, null, (string) $args['category_name']);
            $catFilterId = $cat?->id;
        }
        if ($catFilterId) {
            $matches = array_values(array_filter($matches, fn (Product $p) => (int) $p->category_id === $catFilterId));
        }

        return [
            'count' => count($matches),
            'currency' => $curr['code'],
            'currency_symbol' => $curr['symbol'],
            'products' => array_map(fn (Product $p) => $this->formatProductForSearch($p, $curr), $matches),
        ];
    }

    private function listCategories(Tenant $tenant): array
    {
        $stored = Setting::get('main_categories', null, $tenant->id);
        $mainCats = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];

        $categories = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->withCount('products')
            ->orderBy('id')
            ->get()
            ->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name_ar ?: $c->name,
                'main_category' => $c->main_category,
                'products_count' => (int) $c->products_count,
                'image_path' => $c->image_path,
            ])->all();

        return [
            'main_categories' => array_values($mainCats),
            'categories' => $categories,
            'count' => count($categories),
        ];
    }

    private function searchOrders(Tenant $tenant, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $limit = max(1, min(30, (int) ($args['limit'] ?? 15)));
        $query = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id);

        if (!empty($args['status'])) {
            $query->where('status', (string) $args['status']);
        }
        if (!empty($args['date_from'])) {
            $query->whereDate('created_at', '>=', (string) $args['date_from']);
        }
        if (!empty($args['date_to'])) {
            $query->whereDate('created_at', '<=', (string) $args['date_to']);
        }
        if (!empty($args['query'])) {
            $q = trim((string) $args['query']);
            $query->where(function ($sub) use ($q) {
                $sub->where('reference_number', 'like', "%{$q}%")
                    ->orWhere('customer_name', 'like', "%{$q}%")
                    ->orWhere('customer_phone', 'like', "%{$q}%");
            });
        }

        $orders = $query->orderByDesc('id')->limit($limit)->get()->map(fn (Order $o) => [
            'id' => $o->id,
            'reference_number' => $o->reference_number,
            'customer_name' => $o->customer_name,
            'customer_phone_masked' => $this->maskPhone((string) $o->customer_phone),
            'governorate' => $o->governorate,
            'total' => (int) round((float) $o->total),
            'currency' => $o->currency ?: $curr['code'],
            'status' => $o->status,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'created_at' => $o->created_at?->toDateTimeString(),
        ])->all();

        return ['count' => count($orders), 'orders' => $orders];
    }

    private function getOrderDetails(Tenant $tenant, array $args): array
    {
        $query = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        if (!empty($args['order_id'])) {
            $order = $query->find((int) $args['order_id']);
        } elseif (!empty($args['reference_number'])) {
            $order = $query->where('reference_number', trim((string) $args['reference_number']))->first();
        } else {
            return ['error' => 'يرجى تحديد رقم الطلب أو الرقم المرجعي.'];
        }

        if (!$order) {
            return ['error' => 'لم يتم العثور على الطلب داخل متجرك.'];
        }

        $showFull = !empty($args['show_full_phone']);

        return [
            'order' => [
                'id' => $order->id,
                'reference_number' => $order->reference_number,
                'customer_name' => $order->customer_name,
                'customer_phone' => $showFull ? $order->customer_phone : $this->maskPhone((string) $order->customer_phone),
                'governorate' => $order->governorate,
                'customer_address' => $order->customer_address,
                'items' => $order->items,
                'subtotal' => (float) $order->subtotal,
                'shipping_cost' => (float) $order->shipping_cost,
                'discount' => (float) $order->discount,
                'vat_amount' => (float) ($order->vat_amount ?? 0),
                'total' => (float) $order->total,
                'status' => $order->status,
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'notes' => $order->notes,
                'whatsapp_status' => $order->whatsapp_status,
                'created_at' => $order->created_at?->toDateTimeString(),
            ],
        ];
    }

    private function listAbandonedCarts(Tenant $tenant, array $args): array
    {
        $limit = max(1, min(30, (int) ($args['limit'] ?? 15)));
        $carts = AbandonedCart::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('status', '!=', 'converted')
            ->whereNull('recovered_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AbandonedCart $c) => [
                'id' => $c->id,
                'customer_name' => $c->customer_name,
                'phone_masked' => $c->phone ? $this->maskPhone((string) $c->phone) : null,
                'governorate' => $c->governorate,
                'total' => (float) $c->total,
                'status' => $c->status,
                'items_count' => is_array($c->cart_data) ? count($c->cart_data) : 0,
                'created_at' => $c->created_at?->toDateTimeString(),
            ])->all();

        return ['count' => count($carts), 'carts' => $carts];
    }

    private function listShippingGovernorates(Tenant $tenant): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $govs = ShippingGovernorate::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get()
            ->map(fn (ShippingGovernorate $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'price' => (int) $g->price,
                'is_active' => (bool) $g->is_active,
            ])->all();

        return [
            'count' => count($govs),
            'currency' => $curr['code'],
            'currency_symbol' => $curr['symbol'],
            'governorates' => $govs,
        ];
    }

    private function listShippingGateways(Tenant $tenant): array
    {
        $gateways = ShippingGateway::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->get()
            ->map(fn (ShippingGateway $g) => [
                'id' => $g->id,
                'provider' => $g->provider,
                'is_active' => (bool) $g->is_active,
                'configured' => !empty($g->credentials),
            ])->all();

        return ['count' => count($gateways), 'gateways' => $gateways];
    }

    private function listCoupons(Tenant $tenant): array
    {
        $coupons = Coupon::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Coupon $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'type' => $c->type,
                'value' => (int) $c->value,
                'min_order_value' => $c->min_order_value,
                'max_uses' => $c->max_uses,
                'uses_count' => (int) $c->uses_count,
                'starts_at' => $c->starts_at?->toDateString(),
                'expires_at' => $c->expires_at?->toDateString(),
                'is_active' => (bool) $c->is_active,
            ])->all();

        return ['count' => count($coupons), 'coupons' => $coupons];
    }

    private function listBanners(Tenant $tenant): array
    {
        $banners = Banner::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('order')
            ->get()
            ->map(fn (Banner $b) => [
                'id' => $b->id,
                'title' => $b->title,
                'image_path' => $b->image_path,
                'image_url' => $b->resolveImageUrl(),
                'link' => $b->link,
                'order' => (int) $b->order,
                'is_active' => (bool) $b->is_active,
            ])->all();

        return ['count' => count($banners), 'banners' => $banners];
    }

    private function getStoreSettings(Tenant $tenant): array
    {
        return [
            'store_name' => $tenant->store_name,
            'phone' => Setting::get('phone', '', $tenant->id),
            'whatsapp' => Setting::get('whatsapp', '', $tenant->id),
            'address' => Setting::get('address', '', $tenant->id),
            'logo' => Setting::get('logo', '', $tenant->id),
            'facebook_page' => Setting::get('facebook_page', '', $tenant->id),
            'instagram_page' => Setting::get('instagram_page', '', $tenant->id),
            'tiktok_page' => Setting::get('tiktok_page', '', $tenant->id),
            'facebook_pixel_id' => Setting::get('facebook_pixel_id', '', $tenant->id),
            'tiktok_pixel_id' => Setting::get('tiktok_pixel_id', '', $tenant->id),
            'snapchat_pixel_id' => Setting::get('snapchat_pixel_id', '', $tenant->id),
            'google_analytics_id' => Setting::get('google_analytics_id', '', $tenant->id),
        ];
    }

    private function listConversionApiPixels(Tenant $tenant): array
    {
        $pixels = ConversionApiPixel::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (ConversionApiPixel $p) => [
                'id' => $p->id,
                'platform' => $p->platform,
                'pixel_id' => $p->pixel_id,
                'access_token_masked' => $this->maskSecretValue($p->access_token),
                'test_event_code' => $p->test_event_code,
                'note' => $p->note,
                'is_active' => (bool) $p->is_active,
            ])->all();

        return ['count' => count($pixels), 'pixels' => $pixels];
    }

    private function getAutoConfirmSettings(Tenant $tenant): array
    {
        return [
            'enabled' => (bool) Setting::get('auto_confirm_enabled', false, $tenant->id),
            'wait_hours' => (int) Setting::get('auto_confirm_wait_hours', 12, $tenant->id),
            'template' => Setting::get('auto_confirm_template', '', $tenant->id),
            'cost_per_order' => 1,
            'min_wallet_balance' => 3,
            'wallet_balance' => (float) ($tenant->wallet_balance ?? 0),
        ];
    }

    private function getStoreTheme(Tenant $tenant): array
    {
        $activeSlug = $this->themeService->getActiveTheme($tenant->id);
        $customizationJson = Setting::get('theme_customization', null, $tenant->id);
        $customization = $customizationJson ? json_decode($customizationJson, true) : [];
        $sectionsJson = Setting::get('homepage_sections', null, $tenant->id);
        $sections = $sectionsJson ? json_decode($sectionsJson, true) : [];

        return [
            'active_theme' => $activeSlug,
            'available_themes' => array_keys($this->themeService->getBuiltInThemePresets()),
            'primary_color' => $customization['primary_color'] ?? Setting::get('primary_color', '#F97316', $tenant->id),
            'secondary_color' => $customization['secondary_color'] ?? Setting::get('secondary_color', '#1F2937', $tenant->id),
            'background_color' => $customization['background_color'] ?? Setting::get('background_color', '#FFFFFF', $tenant->id),
            'font_family' => $customization['font_family'] ?? Setting::get('font_family', 'Almarai', $tenant->id),
            'header_layout' => $customization['header_layout'] ?? Setting::get('header_layout', 'Classic', $tenant->id),
            'banner_layout' => $customization['banner_layout'] ?? Setting::get('banner_layout', 'Slider', $tenant->id),
            'border_radius' => $customization['border_radius'] ?? Setting::get('border_radius', '8px', $tenant->id),
            'homepage_sections' => is_array($sections) ? $sections : [],
            'has_previous_snapshot' => !empty(Setting::get('theme_previous_snapshot', null, $tenant->id)),
        ];
    }

    private function getStoreDomain(Tenant $tenant): array
    {
        return [
            'slug' => $tenant->slug,
            'custom_domain' => $tenant->custom_domain,
            'store_url' => $tenant->getStoreUrl(),
        ];
    }

    private function listBlacklist(Tenant $tenant): array
    {
        $records = BlacklistRecord::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (BlacklistRecord $r) => [
                'id' => $r->id,
                'type' => $r->type,
                'value' => $r->value,
                'reason' => $r->reason,
                'created_at' => $r->created_at?->toDateTimeString(),
            ])->all();

        return ['count' => count($records), 'records' => $records];
    }

    private function listStoreRatings(Tenant $tenant): array
    {
        $ratings = StoreRating::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $avgProducts = $ratings->count() ? round($ratings->avg('rating_products'), 2) : 0;
        $avgShipping = $ratings->count() ? round($ratings->avg('rating_shipping'), 2) : 0;
        $avgService = $ratings->count() ? round($ratings->avg('rating_service'), 2) : 0;

        return [
            'count' => $ratings->count(),
            'averages' => [
                'products' => $avgProducts,
                'shipping' => $avgShipping,
                'service' => $avgService,
            ],
            'ratings' => $ratings->map(fn (StoreRating $r) => [
                'id' => $r->id,
                'rating_products' => $r->rating_products,
                'rating_shipping' => $r->rating_shipping,
                'rating_service' => $r->rating_service,
                'comment' => $r->comment,
                'is_visible' => (bool) $r->is_visible,
            ])->all(),
        ];
    }

    private function getSubscriptionAndWallet(Tenant $tenant): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $minDeposit = $curr['wallet_code'] === 'USD' ? 10 : 300;
        $activeSub = Subscription::where('tenant_id', $tenant->id)->with('plan')->where('status', 'active')->latest()->first();

        $plans = SubscriptionPlan::where('is_active', true)->orderBy('price_monthly')->get()->map(fn (SubscriptionPlan $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
            'price_monthly' => (int) $p->price_monthly,
            'price_yearly' => (int) $p->price_yearly,
        ])->all();

        $recentTransactions = WalletTransaction::where('tenant_id', $tenant->id)
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (WalletTransaction $t) => [
                'id' => $t->id,
                'type' => $t->type,
                'amount' => (float) $t->amount,
                'description' => $t->description,
                'created_at' => $t->created_at?->toDateTimeString(),
            ])->all();

        $recentDeposits = SubscriptionReceipt::where('tenant_id', $tenant->id)
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (SubscriptionReceipt $r) => [
                'id' => $r->id,
                'reference_code' => $r->reference_code,
                'type' => $r->type,
                'amount' => (int) $r->amount,
                'payment_method' => $r->payment_method,
                'status' => $r->status,
                'created_at' => $r->created_at?->toDateTimeString(),
            ])->all();

        return [
            'wallet_balance' => (float) ($tenant->wallet_balance ?? 0),
            'wallet_currency' => $curr['wallet_code'],
            'wallet_symbol' => $curr['wallet_symbol'],
            'min_deposit' => $minDeposit,
            'subscription_status' => $tenant->subscription_status,
            'current_plan' => $activeSub?->plan?->name,
            'available_plans' => $plans,
            'payment_info' => [
                'vodafone_cash' => Setting::getGlobal('vodafone_cash_number', ''),
                'instapay' => Setting::getGlobal('instapay_number', Setting::getGlobal('instapay_address', '')),
                'support_phone' => Setting::getGlobal('support_phone', ''),
                'work_hours' => 'من 10 صباحاً حتى 2 بعد منتصف الليل',
            ],
            'recent_transactions' => $recentTransactions,
            'recent_deposits' => $recentDeposits,
        ];
    }

    private function listPaymentGateways(Tenant $tenant): array
    {
        $gateways = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (PaymentGateway $g) => [
                'id' => $g->id,
                'provider' => $g->provider,
                'display_name' => $g->display_name,
                'is_active' => (bool) $g->is_active,
                'configured' => !empty($g->credentials),
            ])->all();

        return ['count' => count($gateways), 'gateways' => $gateways];
    }

    private function listApiKeys(Tenant $tenant): array
    {
        $keys = ApiKey::where('tenant_id', $tenant->id)->orderByDesc('id')->get()->map(fn (ApiKey $k) => [
            'id' => $k->id,
            'name' => $k->name,
            'key_masked' => $this->maskSecretValue($k->key),
            'revoked_at' => $k->revoked_at?->toDateTimeString(),
            'last_used_at' => $k->last_used_at?->toDateTimeString(),
        ])->all();

        return ['count' => count($keys), 'api_keys' => $keys];
    }

    private function listWebhooks(Tenant $tenant): array
    {
        $hooks = Webhook::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Webhook $w) => [
                'id' => $w->id,
                'url' => $w->url,
                'events' => $w->events ?: [],
                'is_active' => (bool) $w->is_active,
            ])->all();

        return ['count' => count($hooks), 'webhooks' => $hooks];
    }

    private function queueNextSteps(int $conversationId, array $args): array
    {
        $steps = [];
        foreach ((array) ($args['steps'] ?? []) as $s) {
            $s = trim((string) $s);
            if ($s !== '') {
                $steps[] = $s;
            }
        }
        $steps = array_slice($steps, 0, 5);
        if (empty($steps)) {
            return ['error' => 'لا توجد خطوات متبقية لحفظها.'];
        }
        \Illuminate\Support\Facades\Cache::put('qolgazar:plan:' . $conversationId, $steps, now()->addHour());

        return [
            'queued' => count($steps),
            'note' => 'تم حفظ الخطوات المتبقية داخلياً وستكمل تلقائياً بعد تأكيد التاجر للخطوة الحالية. اكتب للتاجر الخطة كاملة مرقمة بلغة بسيطة وجهّز بطاقة الخطوة الأولى الآن.',
        ];
    }

    private function listLandingPages(Tenant $tenant): array
    {
        $pages = LandingPage::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (LandingPage $lp) => [
                'id' => $lp->id,
                'title' => $lp->title,
                'slug' => $lp->slug,
                'template' => $lp->template,
                'is_active' => (bool) $lp->is_active,
                'views_count' => (int) $lp->views_count,
                'conversions_count' => (int) $lp->conversions_count,
            ])->all();

        return ['count' => count($pages), 'landing_pages' => $pages];
    }

    // =========================================================================
    // STAGED WRITE TOOLS & APPLY HANDLERS
    // =========================================================================

    private function stageCreateProduct(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $name = trim((string) ($args['name'] ?? ''));
        $price = (int) round((float) ($args['price'] ?? 0));
        if ($price <= 0 && is_array($args['variants_stock'] ?? null)) {
            // Base price is display-only for variant products: take the lowest combination price
            $variantPrices = [];
            foreach ($args['variants_stock'] as $vr) {
                if (is_array($vr) && isset($vr['price']) && (int) round((float) $vr['price']) > 0) {
                    $variantPrices[] = (int) round((float) $vr['price']);
                }
            }
            if (!empty($variantPrices)) {
                $price = min($variantPrices);
            }
        }
        if ($name === '' || $price <= 0) {
            return ['result' => ['error' => 'اسم المنتج وسعر البيع (رقم صحيح أكبر من صفر) مطلوبان. لو المنتج له تركيبات بأسعار مختلفة يكفي سعر كل تركيبة.'], 'action_log' => null];
        }

        $priceBefore = null;
        if (array_key_exists('price_before', $args) && $args['price_before'] !== null && $args['price_before'] !== '') {
            $pbRaw = (int) round((float) $args['price_before']);
            if ($pbRaw > 0 && $pbRaw <= $price) {
                return ['result' => ['error' => "سعر قبل الخصم ({$pbRaw} {$curr['symbol']}) لازم يكون أكبر من سعر البيع الحالي ({$price} {$curr['symbol']})."], 'action_log' => null];
            }
            if ($pbRaw > $price) {
                $priceBefore = $pbRaw;
            }
        }

        // Duplicate product detection (Bug 5)
        $normTargetName = $this->stripArabicDefiniteArticle($this->normalizeArabicText($name));
        $duplicate = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('category')
            ->get()
            ->first(fn (Product $p) => $this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $p->name)) === $normTargetName);

        if ($duplicate && empty($args['allow_duplicate'])) {
            $dupCat = $duplicate->category?->name_ar ?: $duplicate->category?->name ?: 'بدون قسم';
            return [
                'result' => [
                    'duplicate_detected' => true,
                    'existing_product' => [
                        'name' => $duplicate->name,
                        'price' => (int) round((float) $duplicate->price),
                        'stock' => (int) $duplicate->stock,
                        'category_name' => $dupCat,
                    ],
                    'message' => "تنبيه: يوجد منتج بنفس الاسم بالفعل («{$duplicate->name}» بسعر " . (int) round((float) $duplicate->price) . " {$curr['symbol']} ومخزون {$duplicate->stock} في قسم «{$dupCat}»). اسأل التاجر يختار واحدة من التلاتة: (1) إلغاء، (2) تعديل المنتج الموجود، (3) إنشاء نسخة مكررة جديدة بقرار صريح منه (وعندها فقط أعد الاستدعاء مع allow_duplicate=true).",
                ],
                'action_log' => null,
            ];
        }

        // Category resolution without silent wrong fallback (Bug 7)
        $requestedCatId = isset($args['category_id']) ? (int) $args['category_id'] : null;
        $requestedCatName = trim((string) ($args['category_name'] ?? ''));
        $cat = $this->findMatchingCategory($tenant, $requestedCatId, $requestedCatName ?: null);

        if (!$cat && ($requestedCatId || $requestedCatName !== '')) {
            $storedMain = Setting::get('main_categories', null, $tenant->id);
            $mainList = $storedMain ? (json_decode($storedMain, true) ?: ['ملابس']) : ['ملابس'];
            $normReq = $this->stripArabicDefiniteArticle($this->normalizeArabicText($requestedCatName));
            $matchedMain = null;
            foreach ($mainList as $mName) {
                if ($this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $mName)) === $normReq) {
                    $matchedMain = (string) $mName;
                    break;
                }
            }
            if ($matchedMain !== null) {
                $subs = Category::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('main_category', $matchedMain)
                    ->get();
                if ($subs->count() === 1) {
                    $cat = $subs->first();
                } else {
                    return [
                        'result' => [
                            'error' => "«{$matchedMain}» هو قسم رئيسي وليس تصنيفاً فرعياً للمنتجات. أنشئ تصنيفاً فرعياً داخله أولاً (عبر create_category) أو اطلب من التاجر تحديد تصنيف فرعي موجود، وممنوع وضع المنتج في قسم آخر لم يطلبه التاجر.",
                        ],
                        'action_log' => null,
                    ];
                }
            } else {
                $available = Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->pluck('name_ar')->filter()->values()->all();
                return [
                    'result' => [
                        'error' => "لم يتم العثور على التصنيف «{$requestedCatName}». ممنوع وضع المنتج في قسم آخر تلقائياً. التصنيفات المتاحة: " . implode('، ', $available),
                    ],
                    'action_log' => null,
                ];
            }
        }

        if (!$cat) {
            $cat = Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->first();
        }
        if (!$cat) {
            return ['result' => ['error' => 'لا يوجد قسم لإضافة المنتج فيه حالياً. أنشئ تصنيفاً أولاً ثم أضف المنتج.'], 'action_log' => null];
        }

        $mainImage = $this->sanitizeTenantUploadPath($tenant, $args['main_image_path'] ?? null);
        $gallery = [];
        if (!empty($args['gallery_paths']) && is_array($args['gallery_paths'])) {
            foreach ($args['gallery_paths'] as $gp) {
                $safe = $this->sanitizeTenantUploadPath($tenant, is_string($gp) ? $gp : null);
                if ($safe && $safe !== $mainImage) {
                    $gallery[] = $safe;
                }
            }
        }

        // Normalize colors to plain Arabic strings & extract color-image mappings (Bug 1 & 6)
        $colorNames = [];
        $colorImages = [];
        if (!empty($args['colors']) && is_array($args['colors'])) {
            foreach ($args['colors'] as $c) {
                if (is_string($c)) {
                    $cname = trim($c);
                    if ($cname !== '' && !in_array($cname, $colorNames, true)) {
                        $colorNames[] = $cname;
                    }
                } elseif (is_array($c) && !empty($c['name'])) {
                    $cname = trim((string) $c['name']);
                    if ($cname !== '' && !in_array($cname, $colorNames, true)) {
                        $colorNames[] = $cname;
                    }
                    if (!empty($c['image']) || !empty($c['image_path'])) {
                        $safeImg = $this->sanitizeTenantUploadPath($tenant, (string) ($c['image'] ?? $c['image_path']));
                        if ($safeImg) {
                            $colorImages[] = ['color' => $cname, 'image_path' => $safeImg];
                        }
                    }
                }
            }
        }
        if (!empty($args['color_images']) && is_array($args['color_images'])) {
            foreach ($args['color_images'] as $ci) {
                if (!is_array($ci) || empty($ci['image_path'])) {
                    continue;
                }
                $safeImg = $this->sanitizeTenantUploadPath($tenant, (string) $ci['image_path']);
                if ($safeImg) {
                    $colorName = trim((string) ($ci['color'] ?? $ci['name'] ?? ''));
                    $colorImages[] = ['color' => $colorName ?: null, 'image_path' => $safeImg];
                    if ($colorName !== '' && !in_array($colorName, $colorNames, true)) {
                        $colorNames[] = $colorName;
                    }
                }
            }
        }

        // Fallback main image from first color image or gallery image so product never ends up imageless
        if (!$mainImage && !empty($colorImages)) {
            $mainImage = $colorImages[0]['image_path'];
        } elseif (!$mainImage && !empty($gallery)) {
            $mainImage = array_shift($gallery);
        }

        $sizes = array_values(array_filter(array_map(fn ($s) => trim((string) $s), is_array($args['sizes'] ?? null) ? $args['sizes'] : [])));
        $customVariants = is_array($args['custom_variants'] ?? null) ? $args['custom_variants'] : [];
        $variantsStock = is_array($args['variants_stock'] ?? null) ? $this->normalizeVariantsStockInput($args['variants_stock'], $price) : [];
        $priceTiers = is_array($args['price_tiers'] ?? null) ? $this->normalizePriceTiersInput($args['price_tiers'], $price) : [];
        $description = $this->formatDescriptionLines($args['description'] ?? null);
        $shippingType = ($args['shipping_type'] ?? 'governorate') === 'free' ? 'free' : 'governorate';
        $stock = !empty($variantsStock)
            ? array_reduce($variantsStock, fn (int $sum, array $v) => $sum + (int) ($v['qty'] ?? 0), 0)
            : (isset($args['stock']) ? max(0, (int) $args['stock']) : 100);

        $catLabel = $cat->name_ar ?: $cat->name;
        $payload = [
            'category_id' => $cat->id,
            'name' => $name,
            'description' => $description,
            'price' => $price,
            'price_before' => $priceBefore,
            'price_after' => $price,
            'stock' => $stock,
            'low_stock_threshold' => isset($args['low_stock_threshold']) ? max(0, (int) $args['low_stock_threshold']) : 5,
            'shipping_type' => $shippingType,
            'main_image_path' => $mainImage,
            'gallery_paths' => $gallery,
            'color_images' => $colorImages,
            'sizes' => $sizes ?: null,
            'colors' => $colorNames ?: null,
            'custom_variants' => $customVariants ?: null,
            'variants_stock' => $variantsStock ?: null,
            'price_tiers' => $priceTiers ?: null,
        ];

        $previewPaths = array_values(array_unique(array_filter(array_merge(
            $mainImage ? [$mainImage] : [],
            $gallery,
            array_column($colorImages, 'image_path')
        ))));
        $afterPreview = array_merge($payload, [
            'category_name' => $catLabel,
            'currency_symbol' => $curr['symbol'],
            'preview_images' => array_map(fn ($p) => Product::resolveImageUrl($p), $previewPaths),
        ]);

        $warnings = $this->collectPriceTierWarnings($price, $priceTiers, $curr['symbol']);
        $summary = ($duplicate ? '⚠️ تكرار مؤكد — ' : '') . "إضافة منتج جديد: «{$name}» بسعر {$price} {$curr['symbol']} (مخزون: {$stock}) في تصنيف «{$catLabel}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_product', 'Product', null, $summary, $payload, null, $afterPreview, '/admin/products');

        return [
            'result' => [
                'pending_confirmation' => true,
                'action_id' => $log->id,
                'summary' => $summary,
                'warnings' => $warnings,
            ],
            'action_log' => $log,
        ];
    }

    private function applyCreateProduct(Tenant $tenant, array $payload): array
    {
        $gallery = $payload['gallery_paths'] ?? [];
        $colorImages = $payload['color_images'] ?? [];
        unset($payload['gallery_paths'], $payload['color_images']);

        $product = Product::withoutGlobalScopes()->create(array_merge($payload, [
            'tenant_id' => $tenant->id,
        ]));

        $savedPaths = [];
        foreach ($colorImages as $ci) {
            if (is_array($ci) && !empty($ci['image_path'])) {
                $path = (string) $ci['image_path'];
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => $path,
                    'variant_label' => !empty($ci['color']) ? mb_substr((string) $ci['color'], 0, 120) : null,
                ]);
                $savedPaths[] = $path;
            }
        }
        foreach ($gallery as $gp) {
            if (!in_array($gp, $savedPaths, true)) {
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => $gp,
                ]);
                $savedPaths[] = $gp;
            }
        }

        return [
            'entity_id' => $product->id,
            'after_data' => $product->fresh()->toArray(),
            'target_url' => "/admin/products/{$product->id}/edit",
        ];
    }

    private function stageUpdateProduct(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $matches = $this->findMatchingProducts(
            $tenant,
            isset($args['product_id']) ? (int) $args['product_id'] : null,
            $args['product_name'] ?? null,
            10
        );

        if (count($matches) > 1 && empty($args['product_id'])) {
            $matches = $this->narrowDuplicateProducts($tenant, $matches, $args);
        }

        if (empty($matches)) {
            return ['result' => ['error' => 'لم يتم العثور على المنتج داخل متجرك.'], 'action_log' => null];
        }
        if (empty($args['product_id']) && count($matches) > 1) {
            return [
                'result' => [
                    'error' => 'تم العثور على أكثر من منتج مطابق. اعرض للتاجر القائمة المرقمة دي بالظبط (رقم + الاسم + السعر + قبل الخصم + المخزون + القسم + بصورة/من غير صورة + الوصف + تاريخ الإضافة) واسأله يختار رقم. لما يرد برقم أو بأي مميز (بصورة/من غير صورة/سعر قبل الخصم/الأحدث/الأقدم) استدعي الأداة تاني فورًا ومعاك choice_number بنفس الرقم المعروض أو المميز، وممنوع تطلب توضيح تاني وممنوع تطلب ID.',
                    'candidates' => $this->buildProductCandidateList($tenant, $matches),
                ],
                'action_log' => null,
            ];
        }

        /** @var Product $product */
        $product = $matches[0];
        $updates = [];

        if (isset($args['name']) && trim((string) $args['name']) !== '') {
            $updates['name'] = trim((string) $args['name']);
        }
        if (isset($args['price'])) {
            $newPrice = (int) round((float) $args['price']);
            if ($newPrice <= 0) {
                return ['result' => ['error' => 'سعر البيع لازم يكون رقم صحيح أكبر من صفر.'], 'action_log' => null];
            }
            $updates['price'] = $newPrice;
            $updates['price_after'] = $newPrice;
        }
        if (isset($args['price_before'])) {
            $pb = (int) round((float) $args['price_before']);
            $effectivePrice = $updates['price'] ?? (int) round((float) $product->price);
            if ($pb > 0 && $pb <= $effectivePrice) {
                return ['result' => ['error' => "سعر قبل الخصم ({$pb} {$curr['symbol']}) لازم يكون أكبر من سعر البيع ({$effectivePrice} {$curr['symbol']}). ارفض الطلب للتاجر بهذا السبب الواضح واسأله عن رقم صحيح، ولا تحذف أي حقل من البطاقة صامتاً."], 'action_log' => null];
            }
            $updates['price_before'] = max(0, $pb);
        }
        if (isset($args['stock'])) {
            $updates['stock'] = max(0, (int) $args['stock']);
        }
        if (isset($args['low_stock_threshold'])) {
            $updates['low_stock_threshold'] = max(0, (int) $args['low_stock_threshold']);
        }
        if (array_key_exists('description', $args)) {
            $updates['description'] = $this->formatDescriptionLines($args['description']);
        }
        if (isset($args['shipping_type'])) {
            $updates['shipping_type'] = $args['shipping_type'] === 'free' ? 'free' : 'governorate';
        }
        if (!empty($args['category_id']) || !empty($args['category_name'])) {
            $cat = $this->findMatchingCategory(
                $tenant,
                isset($args['category_id']) ? (int) $args['category_id'] : null,
                $args['category_name'] ?? null
            );
            if ($cat) {
                $updates['category_id'] = $cat->id;
            }
        }
        if (isset($args['main_image_path'])) {
            $safeImg = $this->sanitizeTenantUploadPath($tenant, (string) $args['main_image_path']);
            if ($safeImg) {
                $updates['main_image_path'] = $safeImg;
            }
        }

        // Sizes merge/replace
        $currentSizes = is_array($product->sizes) ? $product->sizes : [];
        if (isset($args['sizes']) && is_array($args['sizes'])) {
            $updates['sizes'] = array_values(array_filter(array_map('strval', $args['sizes'])));
        } else {
            $nextSizes = $currentSizes;
            if (!empty($args['add_sizes']) && is_array($args['add_sizes'])) {
                $nextSizes = array_values(array_unique(array_merge($nextSizes, array_map('strval', $args['add_sizes']))));
            }
            if (!empty($args['remove_sizes']) && is_array($args['remove_sizes'])) {
                $rem = array_map('strval', $args['remove_sizes']);
                $nextSizes = array_values(array_filter($nextSizes, fn ($s) => !in_array((string) $s, $rem, true)));
            }
            if ($nextSizes !== $currentSizes) {
                $updates['sizes'] = $nextSizes;
            }
        }

        // Colors merge/replace while preserving any linked color images
        $rawColorsDecoded = $product->getRawOriginal('colors');
        if (is_string($rawColorsDecoded)) {
            $rawColorsDecoded = json_decode($rawColorsDecoded, true);
        }
        $existingColorImages = [];
        $hasExistingColorImages = false;
        if (is_array($rawColorsDecoded)) {
            foreach ($rawColorsDecoded as $rc) {
                if (is_array($rc) && !empty($rc['name']) && !empty($rc['image'])) {
                    $existingColorImages[trim((string) $rc['name'])] = $rc['image'];
                    $hasExistingColorImages = true;
                }
            }
        }

        $currentColors = Product::extractColorNames($product->colors);
        $extractColorStr = function ($c): ?string {
            if (is_string($c)) {
                $t = trim($c);
                return $t !== '' ? $t : null;
            }
            if (is_array($c) && !empty($c['name'])) {
                $t = trim((string) $c['name']);
                return $t !== '' ? $t : null;
            }
            return null;
        };

        $rebuildColorsWithImages = function (array $names) use ($existingColorImages, $hasExistingColorImages): array {
            if (!$hasExistingColorImages) {
                return $names;
            }
            return array_map(fn ($name) => [
                'name' => $name,
                'image' => $existingColorImages[$name] ?? null,
            ], $names);
        };

        if (isset($args['colors']) && is_array($args['colors'])) {
            $nextNames = array_values(array_unique(array_filter(array_map($extractColorStr, $args['colors']))));
            $updates['colors'] = $rebuildColorsWithImages($nextNames);
        } else {
            $nextColors = $currentColors;
            if (!empty($args['add_colors']) && is_array($args['add_colors'])) {
                foreach ($args['add_colors'] as $nc) {
                    $sc = $extractColorStr($nc);
                    if ($sc && !in_array($sc, $nextColors, true)) {
                        $nextColors[] = $sc;
                    }
                }
            }
            if (!empty($args['remove_colors']) && is_array($args['remove_colors'])) {
                $rem = array_map('strval', $args['remove_colors']);
                $nextColors = array_values(array_filter($nextColors, fn ($c) => !in_array((string) $c, $rem, true)));
            }
            if ($nextColors !== $currentColors) {
                $updates['colors'] = $rebuildColorsWithImages($nextColors);
            }
        }

        if (isset($args['custom_variants']) && is_array($args['custom_variants'])) {
            $updates['custom_variants'] = $args['custom_variants'];
        }
        $effectivePrice = $updates['price'] ?? (int) round((float) $product->price);
        if (isset($args['variants_stock']) && is_array($args['variants_stock'])) {
            $updates['variants_stock'] = $this->normalizeVariantsStockInput($args['variants_stock'], $effectivePrice);
            $updates['stock'] = array_reduce($updates['variants_stock'], fn (int $sum, array $v) => $sum + (int) ($v['qty'] ?? 0), 0);
        }
        if (isset($args['price_tiers']) && is_array($args['price_tiers'])) {
            $updates['price_tiers'] = $this->normalizePriceTiersInput($args['price_tiers'], $effectivePrice);
        }

        $gallery = [];
        if (!empty($args['gallery_paths']) && is_array($args['gallery_paths'])) {
            foreach ($args['gallery_paths'] as $gp) {
                $safe = $this->sanitizeTenantUploadPath($tenant, is_string($gp) ? $gp : null);
                if ($safe) {
                    $gallery[] = $safe;
                }
            }
        }

        if (empty($updates) && empty($gallery)) {
            return ['result' => ['error' => 'لم يتم تحديد أي تعديلات لتطبيقها على المنتج.'], 'action_log' => null];
        }

        $payload = [
            'product_id' => $product->id,
            'updates' => $updates,
            'gallery_paths' => $gallery,
        ];
        $before = $product->only(['name', 'price', 'price_before', 'stock', 'description', 'sizes', 'colors', 'custom_variants', 'price_tiers', 'main_image_path']);
        $after = array_merge($before, $updates);
        $warnings = $this->collectPriceTierWarnings($effectivePrice, $updates['price_tiers'] ?? $product->price_tiers, $curr['symbol']);

        $parts = [];
        if (isset($updates['price'])) {
            $parts[] = "السعر إلى {$updates['price']} {$curr['symbol']}";
        }
        if (isset($updates['stock'])) {
            $parts[] = "المخزون إلى {$updates['stock']}";
        }
        if (isset($updates['description'])) {
            $parts[] = 'تحسين الوصف';
        }
        if (isset($updates['name'])) {
            $parts[] = "الاسم إلى «{$updates['name']}»";
        }
        $summary = "تعديل المنتج «{$product->name}»" . (!empty($parts) ? ': ' . implode('، ', $parts) : '');

        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_product', 'Product', $product->id, $summary, $payload, $before, $after, "/admin/products/{$product->id}/edit");

        return [
            'result' => [
                'pending_confirmation' => true,
                'action_id' => $log->id,
                'summary' => $summary,
                'warnings' => $warnings,
            ],
            'action_log' => $log,
        ];
    }

    private function applyUpdateProduct(Tenant $tenant, array $payload): array
    {
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail((int) $payload['product_id']);

        if (!empty($payload['updates'])) {
            $product->update($payload['updates']);
        }
        foreach (($payload['gallery_paths'] ?? []) as $gp) {
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => $gp,
            ]);
        }

        return [
            'entity_id' => $product->id,
            'after_data' => $product->fresh()->toArray(),
            'target_url' => "/admin/products/{$product->id}/edit",
        ];
    }

    private function stageBulkUpdateProducts(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $query = Product::withoutGlobalScopes()->where('tenant_id', $tenant->id);

        if (!empty($args['product_ids']) && is_array($args['product_ids'])) {
            $query->whereIn('id', array_map('intval', $args['product_ids']));
        } elseif (!empty($args['category_id']) || !empty($args['category_name'])) {
            $cat = $this->findMatchingCategory(
                $tenant,
                isset($args['category_id']) ? (int) $args['category_id'] : null,
                $args['category_name'] ?? null
            );
            if (!$cat) {
                return ['result' => ['error' => 'لم يتم العثور على القسم المحدد.'], 'action_log' => null];
            }
            $query->where('category_id', $cat->id);
        } elseif (empty($args['apply_to_all'])) {
            return ['result' => ['error' => 'حدد القسم أو المنتجات أو apply_to_all=true للتعديل الجماعي.'], 'action_log' => null];
        }

        if (!empty($args['in_stock_only'])) {
            $query->where('stock', '>', 0);
        }
        if (isset($args['max_price'])) {
            $query->where('price', '<=', (int) $args['max_price']);
        }

        $products = $query->get();
        if ($products->isEmpty()) {
            return ['result' => ['error' => 'لا توجد منتجات مطابقة للشروط المحددة.'], 'action_log' => null];
        }

        $newCategory = null;
        if (!empty($args['new_category_id']) || !empty($args['new_category_name'])) {
            $newCategory = $this->findMatchingCategory(
                $tenant,
                isset($args['new_category_id']) ? (int) $args['new_category_id'] : null,
                $args['new_category_name'] ?? null
            );
        }

        $changes = [];
        foreach ($products as $product) {
            $oldPrice = (int) round((float) $product->price);
            $newPrice = $oldPrice;
            $newPriceBefore = (int) round((float) ($product->price_before ?? 0));

            if (!empty($args['clear_discount']) && $newPriceBefore > $oldPrice) {
                $newPrice = $newPriceBefore;
                $newPriceBefore = 0;
            } elseif (isset($args['discount_percentage']) && (float) $args['discount_percentage'] > 0 && (float) $args['discount_percentage'] < 100) {
                $pct = (float) $args['discount_percentage'];
                $newPriceBefore = max($newPriceBefore, $oldPrice);
                $newPrice = max(1, (int) round($oldPrice * (1 - $pct / 100)));
            } elseif (!empty($args['price_change_type']) && isset($args['price_change_value'])) {
                $computed = $this->computeBulkNewPrice($product, $args);
                if ($computed !== null) {
                    $newPrice = $computed;
                }
            }

            if (!empty($args['round_to']) && (int) $args['round_to'] > 1) {
                $step = (int) $args['round_to'];
                $newPrice = max(1, (int) (round($newPrice / $step) * $step));
            }

            $item = [
                'product_id' => $product->id,
                'name' => $product->name,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'new_price_before' => $newPriceBefore,
            ];
            if ($newCategory) {
                $item['new_category_id'] = $newCategory->id;
            }
            $changes[] = $item;
        }

        $count = count($changes);
        $summary = "تعديل جماعي لعدد {$count} منتج";
        if (isset($args['discount_percentage'])) {
            $summary .= " (خصم {$args['discount_percentage']}%)";
        } elseif (!empty($args['clear_discount'])) {
            $summary .= ' (إلغاء الخصم)';
        }
        if ($newCategory) {
            $summary .= " + نقل لقسم «" . ($newCategory->name_ar ?: $newCategory->name) . '»';
        }

        $payload = ['changes' => $changes];
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'bulk_update_products', 'Product', null, $summary, $payload, null, ['preview' => array_slice($changes, 0, 10), 'currency' => $curr['symbol']], '/admin/products');

        return [
            'result' => [
                'pending_confirmation' => true,
                'action_id' => $log->id,
                'count' => $count,
                'preview' => array_slice($changes, 0, 10),
                'summary' => $summary,
            ],
            'action_log' => $log,
        ];
    }

    private function applyBulkUpdateProducts(Tenant $tenant, array $payload): array
    {
        $updated = 0;
        foreach (($payload['changes'] ?? []) as $ch) {
            $product = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find((int) $ch['product_id']);
            if (!$product) {
                continue;
            }
            $data = [
                'price' => (int) $ch['new_price'],
                'price_after' => (int) $ch['new_price'],
                'price_before' => (int) $ch['new_price_before'],
            ];
            if (!empty($ch['new_category_id'])) {
                $data['category_id'] = (int) $ch['new_category_id'];
            }
            $product->update($data);
            $updated++;
        }

        return ['after_data' => ['updated_count' => $updated], 'target_url' => '/admin/products'];
    }

    private function computeBulkNewPrice(Product $product, array $params): ?int
    {
        $current = (float) $product->price;
        $val = (float) ($params['price_change_value'] ?? 0);

        return match ((string) ($params['price_change_type'] ?? '')) {
            'increase_percent' => max(1, (int) round($current * (1 + $val / 100))),
            'decrease_percent' => max(1, (int) round($current * (1 - $val / 100))),
            'increase_fixed' => max(1, (int) round($current + $val)),
            'decrease_fixed' => max(1, (int) round($current - $val)),
            'set_fixed' => $val > 0 ? (int) round($val) : null,
            default => null,
        };
    }

    private function stageDeleteProduct(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $matches = $this->findMatchingProducts(
            $tenant,
            isset($args['product_id']) ? (int) $args['product_id'] : null,
            $args['product_name'] ?? null,
            10
        );

        if (count($matches) > 1 && empty($args['product_id'])) {
            $matches = $this->narrowDuplicateProducts($tenant, $matches, $args);
        }

        if (empty($matches)) {
            return ['result' => ['error' => 'لم يتم العثور على المنتج داخل متجرك.'], 'action_log' => null];
        }
        if (empty($args['product_id']) && count($matches) > 1) {
            return [
                'result' => [
                    'error' => 'تم العثور على أكثر من منتج مطابق. اعرض للتاجر القائمة المرقمة دي بالظبط (رقم + الاسم + السعر + قبل الخصم + المخزون + القسم + بصورة/من غير صورة + الوصف + تاريخ الإضافة) واسأله أي واحد يحذف. لما يرد برقم أو بأي مميز استدعي الأداة تاني فورًا ومعاك choice_number بنفس الرقم المعروض، وممنوع تطلب توضيح تاني وممنوع تطلب ID.',
                    'candidates' => $this->buildProductCandidateList($tenant, $matches),
                ],
                'action_log' => null,
            ];
        }

        $product = $matches[0];
        $summary = "حذف المنتج «{$product->name}» نهائياً";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_product', 'Product', $product->id, $summary, ['product_id' => $product->id], ['name' => $product->name, 'price' => (int) $product->price], null, '/admin/products');

        return [
            'result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary],
            'action_log' => $log,
        ];
    }

    private function applyDeleteProduct(Tenant $tenant, array $payload): array
    {
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->findOrFail((int) $payload['product_id']);
        $product->delete();

        return ['target_url' => '/admin/products'];
    }

    // Categories & Main Categories
    private function stageCreateMainCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '') {
            return ['result' => ['error' => 'اسم القسم الرئيسي مطلوب.'], 'action_log' => null];
        }

        // Duplicate main category guard (Bug 5)
        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        $normTarget = $this->stripArabicDefiniteArticle($this->normalizeArabicText($name));
        foreach ($list as $existingName) {
            if ($this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $existingName)) === $normTarget) {
                return [
                    'result' => [
                        'duplicate_detected' => true,
                        'existing_name' => $existingName,
                        'message' => "تنبيه: القسم الرئيسي «{$existingName}» موجود بالفعل في متجرك. لا يمكن تكرار نفس القسم الرئيسي؛ اختر اسماً مختلفاً أو عدّل القسم الموجود أو ألغِ العملية.",
                    ],
                    'action_log' => null,
                ];
            }
        }

        $summary = "إضافة قسم رئيسي جديد: «{$name}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_main_category', 'MainCategory', null, $summary, ['name' => $name], null, ['name' => $name], '/admin/categories');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateMainCategory(Tenant $tenant, array $payload): array
    {
        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        if (!in_array($payload['name'], $list, true)) {
            $list[] = $payload['name'];
            Setting::set('main_categories', json_encode(array_values($list), JSON_UNESCAPED_UNICODE), 'general', $tenant->id);
        }

        return ['after_data' => ['main_categories' => array_values($list)], 'target_url' => '/admin/categories'];
    }

    private function stageUpdateMainCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $oldName = trim((string) ($args['old_name'] ?? ''));
        $newName = trim((string) ($args['new_name'] ?? ''));
        if ($oldName === '' || $newName === '') {
            return ['result' => ['error' => 'الاسم القديم والجديد للقسم الرئيسي مطلوبان.'], 'action_log' => null];
        }

        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        $normOld = $this->stripArabicDefiniteArticle($this->normalizeArabicText($oldName));
        $actualOld = null;
        foreach ($list as $item) {
            if ($this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $item)) === $normOld) {
                $actualOld = (string) $item;
                break;
            }
        }
        if ($actualOld === null) {
            return [
                'result' => [
                    'error' => "لم يتم العثور على القسم الرئيسي «{$oldName}». الأقسام الرئيسية الموجودة: " . implode('، ', $list),
                ],
                'action_log' => null,
            ];
        }

        $summary = "تعديل اسم القسم الرئيسي من «{$actualOld}» إلى «{$newName}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_main_category', 'MainCategory', null, $summary, ['old_name' => $actualOld, 'new_name' => $newName], ['name' => $actualOld], ['name' => $newName], '/admin/categories');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateMainCategory(Tenant $tenant, array $payload): array
    {
        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        $list = array_map(fn ($c) => $c === $payload['old_name'] ? $payload['new_name'] : $c, $list);
        Setting::set('main_categories', json_encode(array_values(array_unique($list)), JSON_UNESCAPED_UNICODE), 'general', $tenant->id);

        Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('main_category', $payload['old_name'])
            ->update(['main_category' => $payload['new_name']]);

        return ['after_data' => ['main_categories' => array_values(array_unique($list))], 'target_url' => '/admin/categories'];
    }

    private function stageDeleteMainCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '') {
            return ['result' => ['error' => 'اسم القسم الرئيسي مطلوب.'], 'action_log' => null];
        }

        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        $normTarget = $this->stripArabicDefiniteArticle($this->normalizeArabicText($name));
        $actualName = null;
        foreach ($list as $item) {
            if ($this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $item)) === $normTarget) {
                $actualName = (string) $item;
                break;
            }
        }
        if ($actualName === null) {
            return [
                'result' => [
                    'error' => "لم يتم العثور على القسم الرئيسي «{$name}». الأقسام الرئيسية الموجودة: " . implode('، ', $list),
                ],
                'action_log' => null,
            ];
        }

        $subCats = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('main_category', $actualName)
            ->withCount('products')
            ->get();

        $subCount = $subCats->count();
        $productsCount = (int) $subCats->sum('products_count');
        $summary = "حذف القسم الرئيسي «{$actualName}» (سيتم حذف {$subCount} قسم فرعي و{$productsCount} منتج)";

        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_main_category', 'MainCategory', null, $summary, ['name' => $actualName], ['name' => $actualName, 'subcategories_count' => $subCount, 'products_count' => $productsCount], null, '/admin/categories');

        return [
            'result' => [
                'pending_confirmation' => true,
                'action_id' => $log->id,
                'summary' => $summary,
                'subcategories_count' => $subCount,
                'products_count' => $productsCount,
            ],
            'action_log' => $log,
        ];
    }

    private function applyDeleteMainCategory(Tenant $tenant, array $payload): array
    {
        $name = $payload['name'];
        $subCats = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('main_category', $name)
            ->get();
        foreach ($subCats as $sc) {
            $sc->delete();
        }

        $stored = Setting::get('main_categories', null, $tenant->id);
        $list = $stored ? (json_decode($stored, true) ?: ['ملابس']) : ['ملابس'];
        $list = array_values(array_filter($list, fn ($c) => $c !== $name));
        Setting::set('main_categories', json_encode($list, JSON_UNESCAPED_UNICODE), 'general', $tenant->id);

        return ['target_url' => '/admin/categories'];
    }

    private function stageCreateCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $name = trim((string) ($args['name'] ?? ''));
        if ($name === '') {
            return ['result' => ['error' => 'اسم القسم مطلوب.'], 'action_log' => null];
        }

        // Duplicate subcategory detection (Bug 5)
        $normTarget = $this->stripArabicDefiniteArticle($this->normalizeArabicText($name));
        $duplicate = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->get()
            ->first(function (Category $c) use ($normTarget): bool {
                foreach ([$c->name_ar, $c->name] as $cand) {
                    if ($cand && $this->stripArabicDefiniteArticle($this->normalizeArabicText((string) $cand)) === $normTarget) {
                        return true;
                    }
                }
                return false;
            });

        if ($duplicate && empty($args['allow_duplicate'])) {
            $dupName = $duplicate->name_ar ?: $duplicate->name;
            return [
                'result' => [
                    'duplicate_detected' => true,
                    'existing_category' => [
                        'name' => $dupName,
                        'main_category' => $duplicate->main_category,
                    ],
                    'message' => "تنبيه: يوجد تصنيف فرعي بنفس الاسم بالفعل («{$dupName}» تحت «{$duplicate->main_category}»). اسأل التاجر يختار واحدة من التلاتة: (1) إلغاء، (2) تعديل التصنيف الموجود، (3) إنشاء نسخة مكررة بقرار صريح منه (وعندها فقط أعد الاستدعاء مع allow_duplicate=true).",
                ],
                'action_log' => null,
            ];
        }

        $imagePath = $this->sanitizeTenantUploadPath($tenant, $args['image_path'] ?? null);
        if (!$imagePath && !empty($args['use_store_logo'])) {
            $logo = Setting::get('logo', null, $tenant->id);
            if ($logo) {
                $imagePath = $logo;
            }
        }

        $payload = [
            'name' => $name,
            'name_ar' => $name,
            'main_category' => trim((string) ($args['main_category'] ?? 'ملابس')) ?: 'ملابس',
            'description' => isset($args['description']) ? trim((string) $args['description']) : null,
            'image_path' => $imagePath,
        ];

        $summary = ($duplicate ? '⚠️ تكرار مؤكد — ' : '') . "إنشاء تصنيف فرعي جديد: «{$name}» ضمن «{$payload['main_category']}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_category', 'Category', null, $summary, $payload, null, $payload, '/admin/categories');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateCategory(Tenant $tenant, array $payload): array
    {
        $cat = Category::withoutGlobalScopes()->create(array_merge($payload, ['tenant_id' => $tenant->id]));

        return ['entity_id' => $cat->id, 'after_data' => $cat->toArray(), 'target_url' => '/admin/categories'];
    }

    private function stageUpdateCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $cat = $this->findMatchingCategory(
            $tenant,
            isset($args['category_id']) ? (int) $args['category_id'] : null,
            $args['category_name'] ?? null
        );
        if (!$cat) {
            return ['result' => ['error' => 'لم يتم العثور على القسم داخل متجرك.'], 'action_log' => null];
        }

        $updates = [];
        if (!empty($args['name'])) {
            $updates['name'] = trim((string) $args['name']);
            $updates['name_ar'] = trim((string) $args['name']);
        }
        if (!empty($args['main_category'])) {
            $updates['main_category'] = trim((string) $args['main_category']);
        }
        if (array_key_exists('description', $args)) {
            $updates['description'] = $args['description'] ? trim((string) $args['description']) : null;
        }
        if (isset($args['image_path'])) {
            $safe = $this->sanitizeTenantUploadPath($tenant, (string) $args['image_path']);
            if ($safe) {
                $updates['image_path'] = $safe;
            }
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة للقسم.'], 'action_log' => null];
        }

        $summary = 'تعديل القسم «' . ($cat->name_ar ?: $cat->name) . '»';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_category', 'Category', $cat->id, $summary, ['category_id' => $cat->id, 'updates' => $updates], $cat->only(['name', 'name_ar', 'main_category', 'description']), $updates, '/admin/categories');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateCategory(Tenant $tenant, array $payload): array
    {
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['category_id']);
        $cat->update($payload['updates']);

        return ['entity_id' => $cat->id, 'after_data' => $cat->fresh()->toArray(), 'target_url' => '/admin/categories'];
    }

    private function stageDeleteCategory(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $cat = $this->findMatchingCategory(
            $tenant,
            isset($args['category_id']) ? (int) $args['category_id'] : null,
            $args['name'] ?? null
        );
        if (!$cat) {
            return ['result' => ['error' => 'لم يتم العثور على القسم داخل متجرك.'], 'action_log' => null];
        }

        $productsCount = Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('category_id', $cat->id)->count();
        $summary = 'حذف القسم «' . ($cat->name_ar ?: $cat->name) . "» (سيتم حذف {$productsCount} منتج بداخله)";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_category', 'Category', $cat->id, $summary, ['category_id' => $cat->id], ['name' => $cat->name_ar ?: $cat->name, 'products_count' => $productsCount], null, '/admin/categories');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary, 'products_count' => $productsCount], 'action_log' => $log];
    }

    private function applyDeleteCategory(Tenant $tenant, array $payload): array
    {
        $cat = Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['category_id']);
        $cat->delete();

        return ['target_url' => '/admin/categories'];
    }

    // Orders
    private function stageUpdateOrderStatus(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $allowed = ['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'];
        $status = strtolower(trim((string) ($args['status'] ?? '')));
        if (!in_array($status, $allowed, true)) {
            return ['result' => ['error' => 'حالة الطلب غير صالحة.'], 'action_log' => null];
        }

        $query = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $order = !empty($args['order_id'])
            ? $query->find((int) $args['order_id'])
            : (!empty($args['reference_number']) ? $query->where('reference_number', trim((string) $args['reference_number']))->first() : null);

        if (!$order) {
            return ['result' => ['error' => 'لم يتم العثور على الطلب داخل متجرك.'], 'action_log' => null];
        }

        $labels = [
            'pending' => 'في الانتظار',
            'confirmed' => 'مؤكد',
            'processing' => 'قيد التجهيز',
            'shipped' => 'قيد الشحن',
            'delivered' => 'تم التسليم',
            'cancelled' => 'ملغي',
        ];
        $summary = "تغيير حالة الطلب ({$order->reference_number}) إلى «{$labels[$status]}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_order_status', 'Order', $order->id, $summary, ['order_id' => $order->id, 'status' => $status], ['status' => $order->status], ['status' => $status], "/admin/orders/{$order->id}");

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateOrderStatus(Tenant $tenant, array $payload): array
    {
        $order = Order::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['order_id']);
        $order->update(['status' => $payload['status']]);

        return ['entity_id' => $order->id, 'after_data' => ['status' => $order->status], 'target_url' => "/admin/orders/{$order->id}"];
    }

    // Shipping Governorates / Regions
    private function stageCreateShippingGovernorate(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $name = trim((string) ($args['name'] ?? ''));
        $price = isset($args['price']) ? max(0, (int) round((float) $args['price'])) : -1;
        if ($name === '' || $price < 0) {
            return ['result' => ['error' => "اسم {$curr['region_word']} وسعر الشحن مطلوبان."], 'action_log' => null];
        }

        $payload = ['name' => $name, 'price' => $price, 'is_active' => $args['is_active'] ?? true];
        $summary = "إضافة {$curr['region_word']} شحن «{$name}» بسعر {$price} {$curr['symbol']}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_shipping_governorate', 'ShippingGovernorate', null, $summary, $payload, null, $payload, '/admin/shipping');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateShippingGovernorate(Tenant $tenant, array $payload): array
    {
        $gov = ShippingGovernorate::withoutGlobalScopes()->create(array_merge($payload, ['tenant_id' => $tenant->id]));

        return ['entity_id' => $gov->id, 'after_data' => $gov->toArray(), 'target_url' => '/admin/shipping'];
    }

    private function stageUpdateShippingGovernorate(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $gov = $this->findMatchingShippingGovernorate(
            $tenant,
            isset($args['governorate_id']) ? (int) $args['governorate_id'] : null,
            $args['name'] ?? null
        );
        if (!$gov) {
            return ['result' => ['error' => "لم يتم العثور على {$curr['region_word']} داخل متجرك."], 'action_log' => null];
        }

        $updates = [];
        if (!empty($args['new_name'])) {
            $updates['name'] = trim((string) $args['new_name']);
        }
        if (isset($args['price'])) {
            $updates['price'] = max(0, (int) round((float) $args['price']));
        }
        if (array_key_exists('is_active', $args)) {
            $updates['is_active'] = (bool) $args['is_active'];
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة.'], 'action_log' => null];
        }

        $summary = "تعديل شحن «{$gov->name}»" . (isset($updates['price']) ? " إلى {$updates['price']} {$curr['symbol']}" : '');
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_shipping_governorate', 'ShippingGovernorate', $gov->id, $summary, ['governorate_id' => $gov->id, 'updates' => $updates], $gov->only(['name', 'price', 'is_active']), $updates, '/admin/shipping');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateShippingGovernorate(Tenant $tenant, array $payload): array
    {
        $gov = ShippingGovernorate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['governorate_id']);
        $gov->update($payload['updates']);

        return ['entity_id' => $gov->id, 'after_data' => $gov->fresh()->toArray(), 'target_url' => '/admin/shipping'];
    }

    private function stageBulkUpdateShippingGovernorates(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $changes = [];

        if (!empty($args['apply_to_all'])) {
            $all = ShippingGovernorate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get();
            foreach ($all as $g) {
                $upd = [];
                if (isset($args['default_price'])) {
                    $upd['price'] = max(0, (int) round((float) $args['default_price']));
                }
                if (array_key_exists('default_is_active', $args)) {
                    $upd['is_active'] = (bool) $args['default_is_active'];
                }
                if (!empty($upd)) {
                    $changes[$g->id] = ['governorate_id' => $g->id, 'name' => $g->name, 'updates' => $upd];
                }
            }
        }

        if (!empty($args['overrides']) && is_array($args['overrides'])) {
            foreach ($args['overrides'] as $ov) {
                if (!is_array($ov) || empty($ov['name'])) {
                    continue;
                }
                $gov = $this->findMatchingShippingGovernorate($tenant, null, (string) $ov['name']);
                if (!$gov) {
                    continue;
                }
                $upd = $changes[$gov->id]['updates'] ?? [];
                if (isset($ov['price'])) {
                    $upd['price'] = max(0, (int) round((float) $ov['price']));
                }
                if (array_key_exists('is_active', $ov)) {
                    $upd['is_active'] = (bool) $ov['is_active'];
                }
                if (!empty($upd)) {
                    $changes[$gov->id] = ['governorate_id' => $gov->id, 'name' => $gov->name, 'updates' => $upd];
                }
            }
        }

        if (empty($changes)) {
            return ['result' => ['error' => 'لا توجد مناطق أو محافظات مطابقة للتعديل.'], 'action_log' => null];
        }

        $count = count($changes);
        $summary = "تعديل أسعار/حالة الشحن لعدد {$count} {$curr['region_word']}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'bulk_update_shipping_governorates', 'ShippingGovernorate', null, $summary, ['changes' => array_values($changes)], null, ['count' => $count], '/admin/shipping');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'count' => $count, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyBulkUpdateShippingGovernorates(Tenant $tenant, array $payload): array
    {
        $updated = 0;
        foreach (($payload['changes'] ?? []) as $ch) {
            $gov = ShippingGovernorate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->find((int) $ch['governorate_id']);
            if ($gov && !empty($ch['updates'])) {
                $gov->update($ch['updates']);
                $updated++;
            }
        }

        return ['after_data' => ['updated_count' => $updated], 'target_url' => '/admin/shipping'];
    }

    private function stageDeleteShippingGovernorate(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $gov = $this->findMatchingShippingGovernorate(
            $tenant,
            isset($args['governorate_id']) ? (int) $args['governorate_id'] : null,
            $args['name'] ?? null
        );
        if (!$gov) {
            return ['result' => ['error' => 'لم يتم العثور على المنطقة/المحافظة داخل متجرك.'], 'action_log' => null];
        }

        $summary = "حذف «{$gov->name}» من قائمة الشحن";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_shipping_governorate', 'ShippingGovernorate', $gov->id, $summary, ['governorate_id' => $gov->id], ['name' => $gov->name, 'price' => (int) $gov->price], null, '/admin/shipping');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyDeleteShippingGovernorate(Tenant $tenant, array $payload): array
    {
        $gov = ShippingGovernorate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['governorate_id']);
        $gov->delete();

        return ['target_url' => '/admin/shipping'];
    }

    // Coupons
    private function stageCreateCoupon(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $code = strtoupper(trim((string) ($args['code'] ?? '')));
        $type = strtolower(trim((string) ($args['type'] ?? 'percentage')));
        $value = (int) round((float) ($args['value'] ?? 0));
        if ($code === '' || !in_array($type, ['percentage', 'fixed'], true) || $value <= 0) {
            return ['result' => ['error' => 'كود الكوبون ونوع الخصم (نسبة أو ثابت) والقيمة مطلوبون.'], 'action_log' => null];
        }
        if ($type === 'percentage' && $value > 100) {
            return ['result' => ['error' => "نسبة الخصم ({$value}%) مرفوضة: الحد الأقصى للخصم النسبي 100% والمنطقي أقل من كده بكتير. ارفض الطلب للتاجر بهذا السبب واسأله عن نسبة من 1 لـ 100 ولا تجهّز بطاقة."], 'action_log' => null];
        }

        $payload = [
            'code' => $code,
            'type' => $type,
            'value' => $type === 'percentage' ? min(100, $value) : $value,
            'min_order_value' => isset($args['min_order_value']) ? max(0, (int) $args['min_order_value']) : null,
            'max_uses' => isset($args['max_uses']) ? max(1, (int) $args['max_uses']) : null,
            'starts_at' => !empty($args['starts_at']) ? Carbon::parse($args['starts_at'])->toDateTimeString() : null,
            'expires_at' => !empty($args['expires_at']) ? Carbon::parse($args['expires_at'])->endOfDay()->toDateTimeString() : null,
            'is_active' => $args['is_active'] ?? true,
        ];
        $curr = $this->getCurrencyMeta($tenant);
        $valLabel = $type === 'percentage' ? "{$payload['value']}%" : "{$payload['value']} {$curr['symbol']}";
        $summary = "إنشاء كوبون خصم «{$code}» بقيمة {$valLabel}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_coupon', 'Coupon', null, $summary, $payload, null, $payload, '/admin/coupons');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateCoupon(Tenant $tenant, array $payload): array
    {
        $coupon = Coupon::withoutGlobalScopes()->create(array_merge($payload, ['tenant_id' => $tenant->id]));

        return ['entity_id' => $coupon->id, 'after_data' => $coupon->toArray(), 'target_url' => '/admin/coupons'];
    }

    private function stageUpdateCoupon(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $query = Coupon::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $coupon = !empty($args['coupon_id'])
            ? $query->find((int) $args['coupon_id'])
            : (!empty($args['code']) ? $query->whereRaw('LOWER(code) = ?', [mb_strtolower(trim((string) $args['code']))])->first() : null);

        if (!$coupon) {
            return ['result' => ['error' => 'لم يتم العثور على الكوبون داخل متجرك.'], 'action_log' => null];
        }

        $updates = [];
        if (isset($args['type']) && in_array($args['type'], ['percentage', 'fixed'], true)) {
            $updates['type'] = $args['type'];
        }
        if (isset($args['value'])) {
            $updates['value'] = max(1, (int) round((float) $args['value']));
            $effType = $updates['type'] ?? $coupon->type;
            if ($effType === 'percentage' && $updates['value'] > 100) {
                return ['result' => ['error' => "نسبة الخصم ({$updates['value']}%) مرفوضة: الحد الأقصى 100%. ارفض الطلب للتاجر بهذا السبب ولا تجهّز بطاقة."], 'action_log' => null];
            }
        }
        if (array_key_exists('min_order_value', $args)) {
            $updates['min_order_value'] = $args['min_order_value'] !== null ? max(0, (int) $args['min_order_value']) : null;
        }
        if (array_key_exists('max_uses', $args)) {
            $updates['max_uses'] = $args['max_uses'] !== null ? max(1, (int) $args['max_uses']) : null;
        }
        if (!empty($args['starts_at'])) {
            $updates['starts_at'] = Carbon::parse($args['starts_at'])->toDateTimeString();
        }
        if (!empty($args['expires_at'])) {
            $updates['expires_at'] = Carbon::parse($args['expires_at'])->endOfDay()->toDateTimeString();
        }
        if (array_key_exists('is_active', $args)) {
            $updates['is_active'] = (bool) $args['is_active'];
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة للكوبون.'], 'action_log' => null];
        }

        $summary = "تعديل الكوبون «{$coupon->code}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_coupon', 'Coupon', $coupon->id, $summary, ['coupon_id' => $coupon->id, 'updates' => $updates], $coupon->only(['type', 'value', 'is_active', 'expires_at']), $updates, '/admin/coupons');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateCoupon(Tenant $tenant, array $payload): array
    {
        $coupon = Coupon::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['coupon_id']);
        $coupon->update($payload['updates']);

        return ['entity_id' => $coupon->id, 'after_data' => $coupon->fresh()->toArray(), 'target_url' => '/admin/coupons'];
    }

    private function stageDeleteCoupon(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $query = Coupon::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $coupon = !empty($args['coupon_id'])
            ? $query->find((int) $args['coupon_id'])
            : (!empty($args['code']) ? $query->whereRaw('LOWER(code) = ?', [mb_strtolower(trim((string) $args['code']))])->first() : null);

        if (!$coupon) {
            return ['result' => ['error' => 'لم يتم العثور على الكوبون داخل متجرك.'], 'action_log' => null];
        }

        $summary = "حذف الكوبون «{$coupon->code}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_coupon', 'Coupon', $coupon->id, $summary, ['coupon_id' => $coupon->id], ['code' => $coupon->code], null, '/admin/coupons');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyDeleteCoupon(Tenant $tenant, array $payload): array
    {
        $coupon = Coupon::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['coupon_id']);
        $coupon->delete();

        return ['target_url' => '/admin/coupons'];
    }

    // Banners
    private function stageCreateBanner(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $imagePath = $this->sanitizeTenantUploadPath($tenant, $args['image_path'] ?? null);
        if (!$imagePath) {
            return ['result' => ['error' => 'يرجى رفع صورة البانر أولاً في الشات.'], 'action_log' => null];
        }

        $payload = [
            'title' => trim((string) ($args['title'] ?? '')),
            'image_path' => $imagePath,
            'link' => isset($args['link']) ? trim((string) $args['link']) : null,
            'order' => isset($args['order']) ? (int) $args['order'] : 1,
            'is_active' => $args['is_active'] ?? true,
        ];
        $summary = 'إضافة بانر ترويجي جديد' . ($payload['title'] !== '' ? ": «{$payload['title']}»" : '');
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_banner', 'Banner', null, $summary, $payload, null, $payload, '/admin/banners');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateBanner(Tenant $tenant, array $payload): array
    {
        $banner = Banner::withoutGlobalScopes()->create(array_merge($payload, ['tenant_id' => $tenant->id]));

        return ['entity_id' => $banner->id, 'after_data' => $banner->toArray(), 'target_url' => '/admin/banners'];
    }

    private function stageUpdateBanner(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $banner = $this->resolveBannerForTenant($tenant, $args);
        if (!$banner) {
            return ['result' => ['error' => 'لم يتم العثور على البانر داخل متجرك.'], 'action_log' => null];
        }

        $updates = [];
        if (array_key_exists('title', $args)) {
            $updates['title'] = trim((string) $args['title']);
        }
        if (array_key_exists('link', $args)) {
            $updates['link'] = $args['link'] ? trim((string) $args['link']) : null;
        }
        if (isset($args['order'])) {
            $updates['order'] = (int) $args['order'];
        }
        if (array_key_exists('is_active', $args)) {
            $updates['is_active'] = (bool) $args['is_active'];
        }
        if (isset($args['image_path'])) {
            $safe = $this->sanitizeTenantUploadPath($tenant, (string) $args['image_path']);
            if ($safe) {
                $updates['image_path'] = $safe;
            }
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة للبانر.'], 'action_log' => null];
        }

        $summary = 'تعديل البانر' . ($banner->title ? " «{$banner->title}»" : '');
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_banner', 'Banner', $banner->id, $summary, ['banner_id' => $banner->id, 'updates' => $updates], $banner->only(['title', 'link', 'order', 'is_active', 'image_path']), $updates, '/admin/banners');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateBanner(Tenant $tenant, array $payload): array
    {
        $banner = Banner::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['banner_id']);
        $banner->update($payload['updates']);

        return ['entity_id' => $banner->id, 'after_data' => $banner->fresh()->toArray(), 'target_url' => '/admin/banners'];
    }

    private function stageDeleteBanner(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $banner = $this->resolveBannerForTenant($tenant, $args);
        if (!$banner) {
            return ['result' => ['error' => 'لم يتم العثور على البانر داخل متجرك.'], 'action_log' => null];
        }

        $summary = 'حذف البانر' . ($banner->title ? " «{$banner->title}»" : '');
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_banner', 'Banner', $banner->id, $summary, ['banner_id' => $banner->id], ['title' => $banner->title, 'image_path' => $banner->image_path], null, '/admin/banners');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyDeleteBanner(Tenant $tenant, array $payload): array
    {
        $banner = Banner::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['banner_id']);
        $oldPath = $banner->image_path;
        $banner->delete();
        Banner::deleteStoredFileIfNotProtected($oldPath);

        return ['target_url' => '/admin/banners'];
    }

    // Store Settings & Pixels
    private function stageUpdateStoreSettings(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $allowedKeys = ['store_name', 'phone', 'whatsapp', 'address', 'facebook_page', 'instagram_page', 'tiktok_page'];
        $pixelKeys = ['facebook_pixel_id', 'tiktok_pixel_id', 'snapchat_pixel_id', 'google_analytics_id'];
        $updates = [];

        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $args)) {
                $updates[$key] = trim((string) $args[$key]);
            }
        }
        foreach ($pixelKeys as $key) {
            if (array_key_exists($key, $args)) {
                $updates[$key] = (string) ($this->extractPixelId((string) $args[$key]) ?? '');
            }
        }
        if (!empty($args['remove_logo'])) {
            $updates['logo'] = '';
        } elseif (!empty($args['logo_path'])) {
            $safe = $this->sanitizeTenantUploadPath($tenant, (string) $args['logo_path']);
            if ($safe) {
                $updates['logo'] = $safe;
            }
        }

        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد إعدادات صالحة للتعديل.'], 'action_log' => null];
        }

        $summaryParts = [];
        if (isset($updates['store_name'])) {
            $summaryParts[] = "الاسم إلى «{$updates['store_name']}»";
        }
        if (array_key_exists('logo', $updates)) {
            $summaryParts[] = $updates['logo'] === '' ? 'حذف لوجو المتجر' : 'تغيير لوجو المتجر';
        }
        if (isset($updates['phone'])) {
            $summaryParts[] = 'رقم الهاتف';
        }
        if (isset($updates['whatsapp'])) {
            $summaryParts[] = 'رقم الواتساب';
        }
        if (isset($updates['facebook_pixel_id'])) {
            $summaryParts[] = 'بيكسل فيسبوك';
        }
        if (isset($updates['tiktok_pixel_id'])) {
            $summaryParts[] = 'بيكسل تيك توك';
        }
        if (isset($updates['snapchat_pixel_id'])) {
            $summaryParts[] = 'بيكسل سناب شات';
        }
        if (isset($updates['google_analytics_id'])) {
            $summaryParts[] = 'تحليلات جوجل';
        }
        $summary = !empty($summaryParts)
            ? 'تحديث إعدادات المتجر: ' . implode('، ', $summaryParts)
            : 'تحديث إعدادات المتجر';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_store_settings', 'Setting', null, $summary, ['updates' => $updates], null, $updates, '/admin/settings');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateStoreSettings(Tenant $tenant, array $payload): array
    {
        $updates = $payload['updates'] ?? [];
        foreach ($updates as $key => $value) {
            $this->settingService->set($key, $value, 'general', $tenant->id);
        }
        if (isset($updates['store_name']) && $updates['store_name'] !== '') {
            $tenant->update(['name' => $updates['store_name']]);
        }
        if (array_key_exists('logo', $updates)) {
            $tenant->update(['logo' => $updates['logo'] ?: null]);
        }

        return ['after_data' => $updates, 'target_url' => '/admin/settings'];
    }

    // Store Cover / Main Hero Banner (separate from Logo - Bug 4)
    private function stageUpdateStoreCover(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $imagePath = $this->sanitizeTenantUploadPath($tenant, $args['image_path'] ?? null);
        if (!$imagePath) {
            return ['result' => ['error' => 'يرجى إرفاق صورة الكفر/البانر في الشات أولاً.'], 'action_log' => null];
        }

        $firstBanner = Banner::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('order')
            ->orderBy('id')
            ->first();

        $payload = [
            'banner_id' => $firstBanner?->id,
            'image_path' => $imagePath,
            'title' => isset($args['title']) && trim((string) $args['title']) !== '' ? trim((string) $args['title']) : ($firstBanner?->title ?: 'كفر المتجر الرئيسي'),
            'link' => array_key_exists('link', $args) ? ($args['link'] ? trim((string) $args['link']) : null) : $firstBanner?->link,
        ];

        $summary = 'تحديث صورة الكفر/البانر الرئيسي للمتجر (بدون تغيير اللوجو)';
        $before = $firstBanner ? ['title' => $firstBanner->title, 'image_path' => $firstBanner->image_path] : null;
        $after = ['title' => $payload['title'], 'image_path' => $imagePath];
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_store_cover', 'Banner', $firstBanner?->id, $summary, $payload, $before, $after, '/admin/banners');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateStoreCover(Tenant $tenant, array $payload): array
    {
        $banner = null;
        if (!empty($payload['banner_id'])) {
            $banner = Banner::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find((int) $payload['banner_id']);
        }

        if ($banner) {
            $oldPath = $banner->image_path;
            $banner->update([
                'image_path' => $payload['image_path'],
                'title' => $payload['title'] ?? $banner->title,
                'link' => $payload['link'] ?? $banner->link,
                'is_active' => true,
            ]);
            if ($oldPath && $oldPath !== $payload['image_path']) {
                Banner::deleteStoredFileIfNotProtected($oldPath);
            }
        } else {
            $banner = Banner::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'title' => $payload['title'] ?? 'كفر المتجر الرئيسي',
                'image_path' => $payload['image_path'],
                'link' => $payload['link'] ?? null,
                'order' => 1,
                'is_active' => true,
            ]);
        }

        return ['entity_id' => $banner->id, 'after_data' => $banner->fresh()->toArray(), 'target_url' => '/admin/banners'];
    }

    // Delete Store Logo (explicit tool - Bug 8)
    private function stageDeleteStoreLogo(Tenant $tenant, User $user, int $conversationId, ?int $messageId): array
    {
        $currentLogo = Setting::get('logo', '', $tenant->id) ?: $tenant->logo;
        if (!$currentLogo) {
            return ['result' => ['error' => 'لا يوجد لوجو مخصص حالياً للمتجر لحذفه.'], 'action_log' => null];
        }

        $summary = 'حذف لوجو المتجر الحالي والعودة للوضع الافتراضي';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_store_logo', 'Setting', null, $summary, [], ['logo' => $currentLogo], ['logo' => ''], '/admin/settings');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyDeleteStoreLogo(Tenant $tenant): array
    {
        $this->settingService->set('logo', '', 'general', $tenant->id);
        $tenant->update(['logo' => null]);

        return ['after_data' => ['logo' => ''], 'target_url' => '/admin/settings'];
    }

    // Conversion API Pixels
    private function stageUpsertConversionApiPixel(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $platform = strtolower(trim((string) ($args['platform'] ?? '')));
        if ($platform === 'meta') {
            $platform = 'facebook';
        }
        $pixelId = $this->extractPixelId((string) ($args['pixel_id'] ?? ''));
        if (!in_array($platform, ['facebook', 'tiktok', 'snapchat'], true) || !$pixelId) {
            return ['result' => ['error' => 'المنصة (facebook/tiktok/snapchat) ورقم البيكسل مطلوبان.'], 'action_log' => null];
        }

        $existing = ConversionApiPixel::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('platform', $platform)
            ->where('pixel_id', $pixelId)
            ->first();

        $accessToken = isset($args['access_token']) ? trim((string) $args['access_token']) : null;
        if (!$existing || $accessToken) {
            return ['result' => ['error' => 'لأمان حسابك ممنوع نستقبل أو نحفظ رمز الوصول (مفتاح الربط) في الشات. اشرح للتاجر إن الرمز بيتضاف من صفحة «ربط السيرفر (Conversion API)» في لوحة التحكم، ووجّهه لها بالرابط [[NAV:/admin/conversion-api|صفحة ربط السيرفر Conversion API]] ولا تطلب منه الرمز نهائيًا. لو عايز بيكسل عادي (رقم بيكسل فقط) فهو في [[NAV:/admin/settings|إعدادات المتجر]].'], 'action_log' => null];
        }

        $payload = [
            'platform' => $platform,
            'pixel_id' => $pixelId,
            'access_token' => $accessToken ?: $existing?->access_token,
            'test_event_code' => isset($args['test_event_code']) ? trim((string) $args['test_event_code']) : $existing?->test_event_code,
            'note' => isset($args['note']) ? trim((string) $args['note']) : $existing?->note,
            'is_active' => $args['is_active'] ?? ($existing ? $existing->is_active : true),
            'also_save_store_pixel' => !empty($args['also_save_store_pixel']),
        ];

        $maskedAfter = [
            'platform' => $platform,
            'pixel_id' => $pixelId,
            'access_token_masked' => $this->maskSecretValue($payload['access_token']),
            'is_active' => (bool) $payload['is_active'],
        ];
        $summary = ($existing ? 'تحديث' : 'إضافة') . " بيكسل Conversion API لمنصة {$platform}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'upsert_conversion_api_pixel', 'ConversionApiPixel', $existing?->id, $summary, $payload, null, $maskedAfter, '/admin/conversion-api');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpsertConversionApiPixel(Tenant $tenant, array $payload): array
    {
        $alsoSave = !empty($payload['also_save_store_pixel']);
        unset($payload['also_save_store_pixel']);

        $pixel = ConversionApiPixel::withoutGlobalScopes()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'platform' => $payload['platform'],
                'pixel_id' => $payload['pixel_id'],
            ],
            [
                'access_token' => $payload['access_token'],
                'test_event_code' => $payload['test_event_code'],
                'note' => $payload['note'],
                'is_active' => (bool) $payload['is_active'],
            ]
        );

        if ($alsoSave) {
            $settingKey = match ($payload['platform']) {
                'facebook' => 'facebook_pixel_id',
                'tiktok' => 'tiktok_pixel_id',
                'snapchat' => 'snapchat_pixel_id',
                default => null,
            };
            if ($settingKey) {
                $this->settingService->set($settingKey, $payload['pixel_id'], 'general', $tenant->id);
            }
        }

        return [
            'entity_id' => $pixel->id,
            'after_data' => [
                'platform' => $pixel->platform,
                'pixel_id' => $pixel->pixel_id,
                'access_token_masked' => $this->maskSecretValue($pixel->access_token),
                'is_active' => (bool) $pixel->is_active,
            ],
            'target_url' => '/admin/conversion-api',
        ];
    }

    private function stageDeleteConversionApiPixel(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $q = ConversionApiPixel::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        if (!empty($args['pixel_record_id'])) {
            $pixel = $q->find((int) $args['pixel_record_id']);
        } else {
            if (!empty($args['platform'])) {
                $p = strtolower(trim((string) $args['platform']));
                $q->where('platform', $p === 'meta' ? 'facebook' : $p);
            }
            if (!empty($args['pixel_id'])) {
                $q->where('pixel_id', trim((string) $args['pixel_id']));
            }
            $pixel = $q->first();
        }
        if (!$pixel) {
            return ['result' => ['error' => 'لم يتم العثور على بيكسل Conversion API داخل متجرك.'], 'action_log' => null];
        }

        $summary = "حذف بيكسل Conversion API لمنصة {$pixel->platform}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'delete_conversion_api_pixel', 'ConversionApiPixel', $pixel->id, $summary, ['pixel_record_id' => $pixel->id], ['platform' => $pixel->platform, 'pixel_id' => $pixel->pixel_id], null, '/admin/conversion-api');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyDeleteConversionApiPixel(Tenant $tenant, array $payload): array
    {
        $pixel = ConversionApiPixel::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['pixel_record_id']);
        $pixel->delete();

        return ['target_url' => '/admin/conversion-api'];
    }

    // Auto Confirm
    private function stageUpdateAutoConfirmSettings(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $updates = [];
        if (array_key_exists('enabled', $args)) {
            $enabled = (bool) $args['enabled'];
            if ($enabled && (float) ($tenant->wallet_balance ?? 0) < 3) {
                return ['result' => ['error' => 'لا يمكن تفعيل التأكيد التلقائي لأن رصيد المحفظة أقل من 3 ج.م. يرجى شحن المحفظة أولاً.'], 'action_log' => null];
            }
            $updates['enabled'] = $enabled;
        }
        if (isset($args['wait_hours'])) {
            $updates['wait_hours'] = max(1, min(72, (int) $args['wait_hours']));
        }
        if (array_key_exists('template', $args)) {
            $updates['template'] = trim((string) $args['template']);
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة للتأكيد التلقائي.'], 'action_log' => null];
        }

        $summary = 'تحديث إعدادات التأكيد التلقائي عبر واتساب';
        if (array_key_exists('enabled', $updates)) {
            $summary .= $updates['enabled'] ? ' (تفعيل)' : ' (إيقاف)';
        }
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_auto_confirm_settings', 'Setting', null, $summary, $updates, null, $updates, '/admin/auto-confirm');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateAutoConfirmSettings(Tenant $tenant, array $payload): array
    {
        if (array_key_exists('enabled', $payload)) {
            $freshTenant = Tenant::findOrFail($tenant->id);
            if ($payload['enabled'] && (float) ($freshTenant->wallet_balance ?? 0) < 3) {
                throw new RuntimeException('لا يمكن تفعيل التأكيد التلقائي لأن رصيد المحفظة أقل من 3 ج.م.');
            }
            $this->settingService->set('auto_confirm_enabled', (bool) $payload['enabled'], 'auto_confirm', $tenant->id);
        }
        if (isset($payload['wait_hours'])) {
            $this->settingService->set('auto_confirm_wait_hours', (int) $payload['wait_hours'], 'auto_confirm', $tenant->id);
        }
        if (array_key_exists('template', $payload)) {
            $this->settingService->set('auto_confirm_template', $payload['template'], 'auto_confirm', $tenant->id);
        }

        return ['after_data' => $payload, 'target_url' => '/admin/auto-confirm'];
    }

    // Store Theme
    private function stageUpdateStoreTheme(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $updates = [];
        if (!empty($args['theme_slug'])) {
            $slug = trim((string) $args['theme_slug']);
            if (!$this->themeService->isThemeAvailable($slug)) {
                return ['result' => ['error' => 'الثيم المطلوب غير متاح.'], 'action_log' => null];
            }
            $updates['theme_slug'] = $slug;
        }
        foreach (['primary_color', 'secondary_color', 'background_color'] as $ck) {
            if (!empty($args[$ck]) && preg_match('/^#[a-fA-F0-9]{6}$/', trim((string) $args[$ck]))) {
                $updates[$ck] = strtoupper(trim((string) $args[$ck]));
            }
        }
        if (!empty($args['font_family']) && in_array($args['font_family'], ['Almarai', 'Cairo', 'Tajawal', 'Inter', 'Roboto'], true)) {
            $updates['font_family'] = $args['font_family'];
        }
        if (!empty($args['header_layout']) && in_array($args['header_layout'], ['Classic', 'Centered'], true)) {
            $updates['header_layout'] = $args['header_layout'];
        }
        if (!empty($args['banner_layout']) && in_array($args['banner_layout'], ['Slider', 'Grid', 'Single Banner'], true)) {
            $updates['banner_layout'] = $args['banner_layout'];
        }
        if (!empty($args['border_radius']) && in_array($args['border_radius'], ['0px', '4px', '8px', '12px', '16px', '20px'], true)) {
            $updates['border_radius'] = $args['border_radius'];
        }
        if (isset($args['homepage_sections']) && is_array($args['homepage_sections'])) {
            $updates['homepage_sections'] = $args['homepage_sections'];
        }

        if (empty($updates)) {
            return ['result' => ['error' => 'لم يتم تحديد أي تعديلات صالحة على مظهر المتجر.'], 'action_log' => null];
        }

        $summary = 'تحديث مظهر وألوان المتجر';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_store_theme', 'Theme', null, $summary, $updates, null, $updates, '/admin/theme');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateStoreTheme(Tenant $tenant, array $payload): array
    {
        // Save previous snapshot for revert_store_theme
        $prev = [
            'active_theme' => $this->themeService->getActiveTheme($tenant->id),
            'primary_color' => Setting::get('primary_color', '#F97316', $tenant->id),
            'secondary_color' => Setting::get('secondary_color', '#1F2937', $tenant->id),
            'background_color' => Setting::get('background_color', '#FFFFFF', $tenant->id),
            'font_family' => Setting::get('font_family', 'Almarai', $tenant->id),
            'header_layout' => Setting::get('header_layout', 'Classic', $tenant->id),
            'banner_layout' => Setting::get('banner_layout', 'Slider', $tenant->id),
            'border_radius' => Setting::get('border_radius', '8px', $tenant->id),
            'homepage_sections' => Setting::get('homepage_sections', null, $tenant->id),
        ];
        $this->settingService->set('theme_previous_snapshot', json_encode($prev, JSON_UNESCAPED_UNICODE), 'theme', $tenant->id);

        if (!empty($payload['theme_slug'])) {
            $this->themeService->setActiveTheme($payload['theme_slug'], $tenant->id);
        }

        $currentJson = Setting::get('theme_customization', null, $tenant->id);
        $current = $currentJson ? (json_decode($currentJson, true) ?: []) : [];
        foreach (['primary_color', 'secondary_color', 'background_color', 'font_family', 'header_layout', 'banner_layout', 'border_radius'] as $k) {
            if (isset($payload[$k])) {
                $current[$k] = $payload[$k];
                $this->settingService->set($k, $payload[$k], 'general', $tenant->id);
            }
        }
        $this->settingService->set('theme_customization', json_encode($current, JSON_UNESCAPED_UNICODE), 'general', $tenant->id);

        if (isset($payload['homepage_sections'])) {
            $this->settingService->set('homepage_sections', json_encode($payload['homepage_sections'], JSON_UNESCAPED_UNICODE), 'general', $tenant->id);
        }

        return ['after_data' => $payload, 'target_url' => '/admin/theme'];
    }

    private function stageRevertStoreTheme(Tenant $tenant, User $user, int $conversationId, ?int $messageId): array
    {
        $snapJson = Setting::get('theme_previous_snapshot', null, $tenant->id);
        $snap = $snapJson ? json_decode($snapJson, true) : null;
        if (!is_array($snap) || empty($snap)) {
            return ['result' => ['error' => 'لا توجد نسخة سابقة محفوظة للتراجع إليها.'], 'action_log' => null];
        }

        $summary = 'التراجع عن آخر تعديل في مظهر المتجر واسترجاع الشكل السابق';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'revert_store_theme', 'Theme', null, $summary, ['snapshot' => $snap], null, $snap, '/admin/theme');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyRevertStoreTheme(Tenant $tenant, array $payload): array
    {
        $snap = $payload['snapshot'] ?? [];
        if (!empty($snap['active_theme'])) {
            $this->themeService->setActiveTheme($snap['active_theme'], $tenant->id);
        }
        $current = [];
        foreach (['primary_color', 'secondary_color', 'background_color', 'font_family', 'header_layout', 'banner_layout', 'border_radius'] as $k) {
            if (isset($snap[$k])) {
                $current[$k] = $snap[$k];
                $this->settingService->set($k, $snap[$k], 'general', $tenant->id);
            }
        }
        $this->settingService->set('theme_customization', json_encode($current, JSON_UNESCAPED_UNICODE), 'general', $tenant->id);
        if (array_key_exists('homepage_sections', $snap) && $snap['homepage_sections'] !== null) {
            $this->settingService->set('homepage_sections', $snap['homepage_sections'], 'general', $tenant->id);
        }

        return ['after_data' => $snap, 'target_url' => '/admin/theme'];
    }

    // Domain
    private function stageUpdateStoreDomain(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $slug = Str::slug(trim((string) ($args['slug'] ?? '')));
        if (strlen($slug) < 3 || strlen($slug) > 40) {
            return ['result' => ['error' => 'الرابط لازم يكون حروف إنجليزية/أرقام بين 3 و40 حرفاً.'], 'action_log' => null];
        }
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            return ['result' => ['error' => 'هذا الاسم محجوز للنظام، اختر اسماً آخر.'], 'action_log' => null];
        }
        if (Tenant::where('slug', $slug)->where('id', '!=', $tenant->id)->exists()) {
            return ['result' => ['error' => 'هذا الرابط مستخدم بالفعل لمتجر آخر، اختر اسماً مختلفاً.'], 'action_log' => null];
        }

        $summary = "تغيير رابط المتجر الفرعي من «{$tenant->slug}» إلى «{$slug}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_store_domain', 'Tenant', $tenant->id, $summary, ['slug' => $slug], ['slug' => $tenant->slug], ['slug' => $slug], '/admin/domain');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateStoreDomain(Tenant $tenant, array $payload): array
    {
        $slug = $payload['slug'];
        if (Tenant::where('slug', $slug)->where('id', '!=', $tenant->id)->exists()) {
            throw new RuntimeException('هذا الرابط مستخدم بالفعل.');
        }
        $tenant->update(['slug' => $slug]);

        return ['entity_id' => $tenant->id, 'after_data' => ['slug' => $slug], 'target_url' => '/admin/domain'];
    }

    // Blacklist
    private function stageAddBlacklistRecord(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $type = strtolower(trim((string) ($args['type'] ?? '')));
        $value = trim((string) ($args['value'] ?? ''));
        if (!in_array($type, ['phone', 'ip', 'email'], true) || $value === '') {
            return ['result' => ['error' => 'النوع (phone/ip/email) والقيمة مطلوبان.'], 'action_log' => null];
        }

        $payload = ['type' => $type, 'value' => $value, 'reason' => isset($args['reason']) ? trim((string) $args['reason']) : null];
        $summary = "إضافة {$value} إلى القائمة السوداء";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'add_blacklist_record', 'BlacklistRecord', null, $summary, $payload, null, $payload, '/admin/blacklist');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyAddBlacklistRecord(Tenant $tenant, array $payload): array
    {
        $record = BlacklistRecord::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'type' => $payload['type'], 'value' => $payload['value']],
            ['reason' => $payload['reason'] ?? null]
        );

        return ['entity_id' => $record->id, 'after_data' => $record->toArray(), 'target_url' => '/admin/blacklist'];
    }

    private function stageRemoveBlacklistRecord(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $q = BlacklistRecord::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $record = !empty($args['record_id'])
            ? $q->find((int) $args['record_id'])
            : (!empty($args['value']) ? $q->where('value', trim((string) $args['value']))->first() : null);

        if (!$record) {
            return ['result' => ['error' => 'لم يتم العثور على السجل داخل القائمة السوداء لمتجرك.'], 'action_log' => null];
        }

        $summary = "رفع الحظر عن {$record->value}";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'remove_blacklist_record', 'BlacklistRecord', $record->id, $summary, ['record_id' => $record->id], ['value' => $record->value], null, '/admin/blacklist');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyRemoveBlacklistRecord(Tenant $tenant, array $payload): array
    {
        $record = BlacklistRecord::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['record_id']);
        $record->delete();

        return ['target_url' => '/admin/blacklist'];
    }

    // Store Ratings
    private function stageUpdateStoreRating(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $rating = StoreRating::withoutGlobalScopes()->where('tenant_id', $tenant->id)->find((int) ($args['rating_id'] ?? 0));
        if (!$rating) {
            return ['result' => ['error' => 'لم يتم العثور على التقييم داخل متجرك.'], 'action_log' => null];
        }

        $delete = !empty($args['delete']);
        $summary = $delete ? 'حذف تقييم عميل' : ((bool) ($args['is_visible'] ?? true) ? 'إظهار تقييم عميل' : 'إخفاء تقييم عميل');
        $payload = ['rating_id' => $rating->id, 'delete' => $delete, 'is_visible' => isset($args['is_visible']) ? (bool) $args['is_visible'] : $rating->is_visible];
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_store_rating', 'StoreRating', $rating->id, $summary, $payload, ['is_visible' => $rating->is_visible], $payload, '/admin/store-ratings');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateStoreRating(Tenant $tenant, array $payload): array
    {
        $rating = StoreRating::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['rating_id']);
        if (!empty($payload['delete'])) {
            $rating->delete();
        } else {
            $rating->update(['is_visible' => (bool) $payload['is_visible']]);
        }

        return ['target_url' => '/admin/store-ratings'];
    }

    // Wallet Deposit / Subscription Receipt
    private function stageSubmitWalletDeposit(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $curr = $this->getCurrencyMeta($tenant);
        $minDeposit = $curr['wallet_code'] === 'USD' ? 10 : 300;
        $requestType = ($args['request_type'] ?? 'wallet') === 'subscription' ? 'subscription' : 'wallet';
        $amount = (int) round((float) ($args['amount'] ?? 0));
        $method = strtolower(trim((string) ($args['payment_method'] ?? '')));
        $reference = trim((string) ($args['payment_reference'] ?? ''));
        $receiptPath = $this->sanitizeTenantUploadPath($tenant, $args['receipt_path'] ?? null);

        if (!in_array($method, ['vodafone_cash', 'instapay'], true)) {
            return ['result' => ['error' => 'طريقة التحويل يجب أن تكون vodafone_cash أو instapay.'], 'action_log' => null];
        }
        if ($reference === '' || !$receiptPath) {
            return ['result' => ['error' => 'رقم/حساب التحويل وصورة الإيصال المرفوعة مطلوبان.'], 'action_log' => null];
        }
        if ($requestType === 'wallet' && $amount < $minDeposit) {
            return ['result' => ['error' => "الحد الأدنى لشحن المحفظة هو {$minDeposit} {$curr['wallet_symbol']}."], 'action_log' => null];
        }

        $planId = null;
        if ($requestType === 'subscription') {
            $plan = SubscriptionPlan::where('slug', 'monthly')->first() ?? SubscriptionPlan::where('is_active', true)->orderByDesc('price_monthly')->first();
            $planId = $plan?->id;
        }

        $payload = [
            'type' => $requestType,
            'plan_id' => $planId,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_reference' => $reference,
            'receipt_path' => $receiptPath,
        ];
        $methodLabel = $method === 'instapay' ? 'إنستاباي' : 'فودافون كاش';
        $typeLabel = $requestType === 'subscription' ? 'طلب اشتراك' : 'شحن محفظة';
        $summary = "تقديم {$typeLabel} بمبلغ {$amount} {$curr['wallet_symbol']} عبر {$methodLabel} (من: {$reference})";
        $target = $requestType === 'subscription' ? '/admin/subscription' : '/admin/wallet';

        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'submit_wallet_deposit', 'SubscriptionReceipt', null, $summary, $payload, null, $payload, $target);

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applySubmitWalletDeposit(Tenant $tenant, array $payload): array
    {
        $receipt = SubscriptionReceipt::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $payload['plan_id'] ?? null,
            'type' => $payload['type'],
            'amount' => (int) $payload['amount'],
            'payment_method' => $payload['payment_method'],
            'payment_reference' => $payload['payment_reference'],
            'receipt_path' => $payload['receipt_path'],
            'status' => 'pending',
        ]);

        return [
            'entity_id' => $receipt->id,
            'after_data' => $receipt->toArray(),
            'target_url' => $payload['type'] === 'subscription' ? '/admin/subscription' : '/admin/wallet',
        ];
    }

    // API Keys & Webhooks
    private function stageRevokeApiKey(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $q = ApiKey::where('tenant_id', $tenant->id);
        $key = !empty($args['api_key_id'])
            ? $q->find((int) $args['api_key_id'])
            : (!empty($args['name']) ? $q->where('name', trim((string) $args['name']))->first() : null);

        if (!$key) {
            return ['result' => ['error' => 'لم يتم العثور على مفتاح الربط داخل متجرك.'], 'action_log' => null];
        }

        $summary = "إلغاء مفتاح الربط «{$key->name}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'revoke_api_key', 'ApiKey', $key->id, $summary, ['api_key_id' => $key->id], ['name' => $key->name], null, '/admin/api-keys');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyRevokeApiKey(Tenant $tenant, array $payload): array
    {
        $key = ApiKey::where('tenant_id', $tenant->id)->findOrFail((int) $payload['api_key_id']);
        $key->update(['revoked_at' => now()]);

        return ['entity_id' => $key->id, 'target_url' => '/admin/api-keys'];
    }

    private function stageUpdateWebhook(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $hook = Webhook::withoutGlobalScopes()->where('tenant_id', $tenant->id)->find((int) ($args['webhook_id'] ?? 0));
        if (!$hook) {
            return ['result' => ['error' => 'لم يتم العثور على التنبيه اللحظي داخل متجرك.'], 'action_log' => null];
        }

        $isActive = (bool) $args['is_active'];
        $summary = ($isActive ? 'تفعيل' : 'إيقاف') . ' التنبيه اللحظي (Webhook)';
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_webhook', 'Webhook', $hook->id, $summary, ['webhook_id' => $hook->id, 'is_active' => $isActive], ['is_active' => (bool) $hook->is_active], ['is_active' => $isActive], '/admin/webhooks');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateWebhook(Tenant $tenant, array $payload): array
    {
        $hook = Webhook::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['webhook_id']);
        $hook->update(['is_active' => (bool) $payload['is_active']]);

        return ['entity_id' => $hook->id, 'after_data' => ['is_active' => (bool) $hook->is_active], 'target_url' => '/admin/webhooks'];
    }

    // Landing Pages
    private function stageCreateLandingPage(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['result' => ['error' => 'عنوان صفحة الهبوط مطلوب.'], 'action_log' => null];
        }

        $slug = Str::slug(trim((string) ($args['slug'] ?? $title))) ?: ('lp-' . strtolower(Str::random(6)));
        if (LandingPage::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('slug', $slug)->exists()) {
            $slug .= '-' . random_int(10, 99);
        }

        $template = in_array($args['template'] ?? '', ['classic', 'countdown', 'product_showcase', 'product_detail'], true)
            ? $args['template']
            : 'classic';

        $payload = [
            'title' => $title,
            'slug' => $slug,
            'template' => $template,
            'color_theme' => isset($args['color_theme']) ? trim((string) $args['color_theme']) : 'indigo',
            'is_active' => $args['is_active'] ?? true,
            'seo_title' => $args['seo_title'] ?? $title,
            'seo_description' => $args['seo_description'] ?? null,
            'sections' => LandingPage::getDefaultSections(),
        ];

        $summary = "إنشاء صفحة هبوط جديدة: «{$title}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'create_landing_page', 'LandingPage', null, $summary, $payload, null, ['title' => $title, 'slug' => $slug, 'template' => $template], '/admin/landing-pages');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyCreateLandingPage(Tenant $tenant, array $payload): array
    {
        $lp = LandingPage::withoutGlobalScopes()->create(array_merge($payload, ['tenant_id' => $tenant->id]));

        return ['entity_id' => $lp->id, 'after_data' => $lp->only(['id', 'title', 'slug', 'template', 'is_active']), 'target_url' => '/admin/landing-pages'];
    }

    private function stageUpdateLandingPage(Tenant $tenant, User $user, int $conversationId, ?int $messageId, array $args): array
    {
        $q = LandingPage::withoutGlobalScopes()->where('tenant_id', $tenant->id);
        $lp = !empty($args['landing_page_id'])
            ? $q->find((int) $args['landing_page_id'])
            : (!empty($args['slug']) ? $q->where('slug', trim((string) $args['slug']))->first() : null);

        if (!$lp) {
            return ['result' => ['error' => 'لم يتم العثور على صفحة الهبوط داخل متجرك.'], 'action_log' => null];
        }

        $updates = [];
        foreach (['title', 'color_theme', 'seo_title', 'seo_description'] as $field) {
            if (array_key_exists($field, $args) && $args[$field] !== null) {
                $updates[$field] = trim((string) $args[$field]);
            }
        }
        if (!empty($args['template']) && in_array($args['template'], ['classic', 'countdown', 'product_showcase', 'product_detail'], true)) {
            $updates['template'] = $args['template'];
        }
        if (array_key_exists('is_active', $args)) {
            $updates['is_active'] = (bool) $args['is_active'];
        }
        if (empty($updates)) {
            return ['result' => ['error' => 'لا توجد تعديلات محددة لصفحة الهبوط.'], 'action_log' => null];
        }

        $summary = "تعديل صفحة الهبوط «{$lp->title}»";
        $log = $this->recordLog($tenant, $user, $conversationId, $messageId, 'update_landing_page', 'LandingPage', $lp->id, $summary, ['landing_page_id' => $lp->id, 'updates' => $updates], $lp->only(['title', 'template', 'is_active']), $updates, '/admin/landing-pages');

        return ['result' => ['pending_confirmation' => true, 'action_id' => $log->id, 'summary' => $summary], 'action_log' => $log];
    }

    private function applyUpdateLandingPage(Tenant $tenant, array $payload): array
    {
        $lp = LandingPage::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail((int) $payload['landing_page_id']);
        $lp->update($payload['updates']);

        return ['entity_id' => $lp->id, 'after_data' => $lp->only(['id', 'title', 'slug', 'template', 'is_active']), 'target_url' => '/admin/landing-pages'];
    }
}
