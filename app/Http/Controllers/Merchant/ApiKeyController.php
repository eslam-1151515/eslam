<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\InboundWebhookLog;
use App\Models\Product;
use App\Models\ShippingGovernorate;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ApiKeyController extends Controller
{
    /**
     * عرض صفحة مفاتيح API و Webhook استقبال الطلبات وتكامل المنتجات
     */
    public function index(Request $request)
    {
        $tenant = app(\App\Models\Tenant::class);
        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');

        $apiKeys = ApiKey::where('tenant_id', $tenant->id)
            ->latest()
            ->get()
            ->map(fn ($key) => [
                'id'           => $key->id,
                'name'         => $key->name,
                'key_preview'  => substr($key->key, 0, 12) . '...' . substr($key->key, -4),
                'is_active'    => $key->isActive(),
                'last_used_at' => $key->last_used_at?->diffForHumans(),
                'created_at'   => $key->created_at->format('Y-m-d'),
            ]);

        $governorates = ShippingGovernorate::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'price']);

        $sampleProducts = Product::where('tenant_id', $tenant->id)
            ->latest()
            ->take(15)
            ->get(['id', 'name', 'price', 'price_after', 'stock', 'shipping_type', 'sizes', 'colors', 'custom_variants'])
            ->map(fn ($p) => [
                'id'              => $p->id,
                'name'            => $p->name,
                'price'           => (int) ($p->price_after ?? $p->price ?? 0),
                'stock'           => (int) $p->stock,
                'shipping_type'   => $p->shipping_type ?? 'free',
                'sizes'           => is_array($p->sizes) ? $p->sizes : (json_decode($p->sizes ?? '[]', true) ?: []),
                'colors'          => is_array($p->colors) ? $p->colors : (json_decode($p->colors ?? '[]', true) ?: []),
                'custom_variants' => is_array($p->custom_variants) ? $p->custom_variants : (json_decode($p->custom_variants ?? '[]', true) ?: []),
            ]);

        $inboundLogs = InboundWebhookLog::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->take(25)
            ->get()
            ->map(fn ($log) => [
                'id'                => $log->id,
                'endpoint'          => $log->endpoint,
                'method'            => $log->method,
                'ip_address'        => $log->ip_address,
                'payload'           => $log->payload,
                'response_status'   => $log->response_status,
                'response_body'     => $log->response_body,
                'order_reference'   => $log->order_reference,
                'external_order_id' => $log->external_order_id,
                'duration_ms'       => $log->duration_ms,
                'created_at'        => $log->created_at?->format('Y-m-d H:i:s'),
            ]);

        return Inertia::render('Merchant/ApiKeys/Index', [
            'apiKeys'        => $apiKeys,
            'governorates'   => $governorates,
            'sampleProducts' => $sampleProducts,
            'inboundLogs'    => $inboundLogs,
            'integrationInfo' => [
                'store_name'          => $tenant->name,
                'store_slug'          => $tenant->slug,
                'base_url'            => $baseUrl,
                'inbound_webhook_url' => $baseUrl . '/api/v1/webhooks/orders',
                'orders_api_url'      => $baseUrl . '/api/v1/orders',
                'products_api_url'    => $baseUrl . '/api/v1/products',
                'governorates_url'    => $baseUrl . '/api/v1/governorates',
                'store_info_url'      => $baseUrl . '/api/v1/store-info',
            ],
        ]);
    }

    /**
     * إنشاء مفتاح API جديد
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
        ], [
            'name.required' => 'يرجى كتابة اسم تعريفي لمفتاح الربط.',
        ]);

        $tenant = app(\App\Models\Tenant::class);

        $apiKey = ApiKey::generate($tenant->id, $request->name);

        return back()->with([
            'success' => 'تم إنشاء مفتاح API بنجاح.',
            'new_key' => $apiKey->key, // نعرضه مرة واحدة فقط
        ]);
    }

    /**
     * إلغاء مفتاح API
     */
    public function destroy(ApiKey $apiKey)
    {
        // التأكد إن المفتاح يخص المتجر الحالي
        $tenant = app(\App\Models\Tenant::class);
        abort_unless($apiKey->tenant_id === $tenant->id, 403);

        $apiKey->revoke();

        return back()->with('success', 'تم إلغاء مفتاح API.');
    }
}
