<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken()
            ?: $request->header('X-API-Key')
            ?: $request->header('X-Webhook-Key')
            ?: $request->input('api_key');

        if (!is_string($token) || trim($token) === '') {
            return response()->json([
                'success' => false,
                'message' => 'مفتاح الربط (API Key) مطلوب. أرسله في الترويسة Authorization: Bearer <api_key> أو X-API-Key.',
            ], 401);
        }

        $token = trim($token);

        $apiKey = ApiKey::where('key', $token)
            ->whereNull('revoked_at')
            ->with('tenant')
            ->first();

        if (!$apiKey) {
            return response()->json([
                'success' => false,
                'message' => 'مفتاح الربط (API Key) غير صحيح أو تم إلغاؤه.',
            ], 401);
        }

        $tenant = $apiKey->tenant;
        if (!$tenant || !$tenant->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'المتجر المرتبط بهذا المفتاح غير موجود أو غير مفعل حالياً.',
            ], 403);
        }

        // تحديث وقت آخر استخدام
        $apiKey->update(['last_used_at' => now()]);

        // ربط المتجر بالكونتينر والكونفيج لضمان عمل TenantScope و BelongsToTenant و Setting::get بدقة
        app()->instance(Tenant::class, $tenant);
        config([
            'app.tenant'     => $tenant,
            'tenant.id'      => $tenant->id,
            'tenant.current' => $tenant,
        ]);

        $request->attributes->set('tenant', $tenant);
        $request->attributes->set('api_key', $apiKey);

        return $next($request);
    }
}
