<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Services\MetaWhatsAppService;
use App\Services\TamaraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TamaraWebhookController extends Controller
{
    public function handle(Request $request, TamaraService $tamaraService): JsonResponse
    {
        $payload = $request->all();
        Log::info('Tamara Webhook received', $payload);

        $tamaraOrderId = (string) ($payload['order_id'] ?? '');
        $orderRefId = (string) ($payload['order_reference_id'] ?? '');
        $eventType = strtolower((string) ($payload['event_type'] ?? $payload['status'] ?? ''));

        $orderId = 0;
        if (preg_match('/STORE_ORDER_(\d+)_(\d+)/i', $orderRefId, $m)) {
            $orderId = (int) $m[2];
        }

        $order = $orderId > 0 ? Order::withoutGlobalScopes()->find($orderId) : null;
        if (!$order && $tamaraOrderId !== '') {
            $order = Order::withoutGlobalScopes()->where('transaction_id', $tamaraOrderId)->first();
        }

        if (!$order) {
            Log::warning('Tamara Webhook: Order not found', ['tamara_order_id' => $tamaraOrderId, 'ref' => $orderRefId]);
            return response()->json(['status' => 'ORDER_NOT_FOUND'], 200);
        }

        $gateway = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('provider', 'tamara')
            ->first();

        $verifier = $gateway ? TamaraService::forGateway($gateway) : $tamaraService;
        $token = $request->query('tamaraToken') ?? $request->bearerToken() ?? $request->header('X-Tamara-Token');

        if (!$verifier->verifyWebhookSignature($token)) {
            Log::warning('Tamara Webhook: Invalid notification token', ['order_id' => $order->id]);
            return response()->json(['status' => 'INVALID_TOKEN'], 400);
        }

        $wasAlreadyPaid = $order->payment_status === 'paid';
        $isPaid = in_array($eventType, ['order_approved', 'order_authorised', 'order_captured', 'approved', 'authorised', 'fully_captured'], true);

        if ($isPaid) {
            if ($eventType === 'order_approved' || $eventType === 'approved') {
                $verifier->authoriseOrder($tamaraOrderId);
            }

            $newStatus = in_array($order->status, ['pending', 'processing'], true) ? 'confirmed' : $order->status;
            $order->update([
                'payment_status'  => 'paid',
                'transaction_id'  => $tamaraOrderId ?: $order->transaction_id,
                'status'          => $newStatus,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'         => 'tamara',
                    'tamara_order_id' => $tamaraOrderId,
                    'event'           => $eventType,
                    'paid_at'         => now()->toIso8601String(),
                ]),
            ]);

            if (!$wasAlreadyPaid) {
                try {
                    if ((bool) Setting::get('auto_confirm_enabled', false, $order->tenant_id)) {
                        (new MetaWhatsAppService())->sendOrderConfirmation($order);
                    }
                } catch (\Throwable $e) {
                    Log::warning('WhatsApp auto-confirm failed after Tamara webhook: ' . $e->getMessage());
                }
            }
        } elseif (!$wasAlreadyPaid && in_array($eventType, ['order_declined', 'order_expired', 'order_canceled', 'declined', 'canceled'], true)) {
            $order->update(['payment_status' => 'failed']);
        }

        return response()->json(['status' => 'OK'], 200);
    }
}
