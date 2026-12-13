<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Services\MetaWhatsAppService;
use App\Services\TapPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TapWebhookController extends Controller
{
    public function handle(Request $request, TapPaymentService $tapService): JsonResponse
    {
        $payload = $request->all();
        Log::info('Tap Webhook received', $payload);

        $chargeId = (string) ($payload['id'] ?? '');
        $status = strtoupper((string) ($payload['status'] ?? ''));
        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $reference = (string) ($payload['reference']['transaction'] ?? '');

        $orderId = (int) ($metadata['store_order_id'] ?? 0);
        if ($orderId === 0 && preg_match('/STORE_ORDER_(\d+)_(\d+)/i', $reference, $m)) {
            $orderId = (int) $m[2];
        }

        $order = $orderId > 0 ? Order::withoutGlobalScopes()->find($orderId) : null;
        if (!$order && $chargeId !== '') {
            $order = Order::withoutGlobalScopes()->where('transaction_id', $chargeId)->first();
        }

        if (!$order) {
            Log::warning('Tap Webhook: Order not found', ['charge_id' => $chargeId]);
            return response()->json(['status' => 'ORDER_NOT_FOUND'], 200);
        }

        $gateway = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('provider', 'tap')
            ->first();

        $verifier = $gateway ? TapPaymentService::forGateway($gateway) : $tapService;
        $hashString = $request->header('Hashstring') ?? $request->header('hashstring') ?? ($payload['hashstring'] ?? null);

        if (!$verifier->verifyWebhookSignature($payload, $hashString)) {
            Log::warning('Tap Webhook: Invalid hashstring signature', ['order_id' => $order->id]);
            return response()->json(['status' => 'INVALID_SIGNATURE'], 400);
        }

        $wasAlreadyPaid = $order->payment_status === 'paid';
        $isPaid = in_array($status, ['CAPTURED', 'AUTHORIZED'], true);

        if ($isPaid) {
            $newStatus = in_array($order->status, ['pending', 'processing'], true) ? 'confirmed' : $order->status;
            $order->update([
                'payment_status'  => 'paid',
                'transaction_id'  => $chargeId ?: $order->transaction_id,
                'status'          => $newStatus,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway' => 'tap',
                    'tap_id'  => $chargeId,
                    'status'  => $status,
                    'paid_at' => now()->toIso8601String(),
                ]),
            ]);

            if (!$wasAlreadyPaid) {
                try {
                    if ((bool) Setting::get('auto_confirm_enabled', false, $order->tenant_id)) {
                        (new MetaWhatsAppService())->sendOrderConfirmation($order);
                    }
                } catch (\Throwable $e) {
                    Log::warning('WhatsApp auto-confirm failed after Tap webhook: ' . $e->getMessage());
                }
            }
        } elseif (!$wasAlreadyPaid && in_array($status, ['FAILED', 'CANCELLED', 'DECLINED', 'ABANDONED'], true)) {
            $order->update(['payment_status' => 'failed']);
        }

        return response()->json(['status' => 'OK'], 200);
    }
}
