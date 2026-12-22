<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\Ai\StorefrontSalesAiService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StorefrontSalesChatController extends Controller
{
    public function __construct(
        private readonly StorefrontSalesAiService $salesAiService
    ) {}

    public function init(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (!$tenant) {
            return response()->json(['enabled' => false]);
        }

        $visitorToken = (string) ($request->query('visitor_token') ?: Str::random(32));
        $ip = $this->resolveClientIp($request);

        $state = $this->salesAiService->getInitState($tenant, $visitorToken, $ip);

        return response()->json($state)->header('Access-Control-Allow-Origin', '*');
    }

    public function message(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (!$tenant) {
            return response()->json(['ok' => false, 'error' => 'المتجر غير موجود.'], 404);
        }

        $validated = $request->validate([
            'visitor_token' => 'required|string|max:80',
            'message' => 'required|string|max:600',
            'cart_items' => 'nullable|array|max:30',
            'current_product_id' => 'nullable|integer',
        ]);

        $ip = $this->resolveClientIp($request);

        $result = $this->salesAiService->handleMessage(
            tenant: $tenant,
            visitorToken: $validated['visitor_token'],
            userText: $validated['message'],
            ip: $ip,
            cartItems: is_array($validated['cart_items'] ?? null) ? $validated['cart_items'] : [],
            currentProductId: isset($validated['current_product_id']) ? (int) $validated['current_product_id'] : null,
        );

        $status = (int) ($result['status'] ?? ($result['ok'] ? 200 : 400));
        unset($result['status']);

        return response()->json($result, $status)->header('Access-Control-Allow-Origin', '*');
    }

    public function voice(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (!$tenant) {
            return response()->json(['ok' => false, 'error' => 'المتجر غير موجود.'], 404);
        }

        $validated = $request->validate([
            'visitor_token' => 'required|string|max:80',
            'audio' => 'required|file|max:3072',
            'cart_items' => 'nullable',
            'current_product_id' => 'nullable|integer',
        ]);

        $rawCart = $validated['cart_items'] ?? [];
        if (is_string($rawCart)) {
            $decoded = json_decode($rawCart, true);
            $cartItems = is_array($decoded) ? array_slice($decoded, 0, 30) : [];
        } elseif (is_array($rawCart)) {
            $cartItems = array_slice($rawCart, 0, 30);
        } else {
            $cartItems = [];
        }

        $file = $request->file('audio');
        $audioBytes = $file ? (string) file_get_contents($file->getRealPath()) : '';
        $mimeType = $file ? (string) ($file->getClientMimeType() ?: $file->getMimeType() ?: 'audio/webm') : 'audio/webm';
        $ip = $this->resolveClientIp($request);

        $result = $this->salesAiService->handleVoiceMessage(
            tenant: $tenant,
            visitorToken: $validated['visitor_token'],
            audioBytes: $audioBytes,
            mimeType: $mimeType,
            ip: $ip,
            cartItems: $cartItems,
            currentProductId: isset($validated['current_product_id']) ? (int) $validated['current_product_id'] : null,
        );

        $status = (int) ($result['status'] ?? ($result['ok'] ? 200 : 400));
        unset($result['status']);

        return response()->json($result, $status)->header('Access-Control-Allow-Origin', '*');
    }

    public function reset(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (!$tenant) {
            return response()->json(['ok' => false], 404);
        }

        $visitorToken = (string) ($request->input('visitor_token') ?: Str::random(32));
        $ip = $this->resolveClientIp($request);

        $state = $this->salesAiService->startNewConversation($tenant, $visitorToken, $ip);

        return response()->json($state)->header('Access-Control-Allow-Origin', '*');
    }

    private function resolveTenant(Request $request): ?Tenant
    {
        $tenant = $request->attributes->get('tenant')
            ?? (app()->bound(Tenant::class) ? app(Tenant::class) : null);

        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        $tenantId = session()->get('tenant_id') ?? config('tenant.id');

        return $tenantId ? Tenant::find($tenantId) : null;
    }

    private function resolveClientIp(Request $request): ?string
    {
        return $request->header('CF-Connecting-IP')
            ?: ($request->header('X-Forwarded-For') ? trim(explode(',', $request->header('X-Forwarded-For'))[0]) : null)
            ?: $request->ip();
    }
}
