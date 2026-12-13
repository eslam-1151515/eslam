<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Services\MetaWhatsAppService;
use App\Services\TabbyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TabbyWebhookController extends Controller
{
    public function handle(Request $request, TabbyService $tabbyService): JsonResponse
    {
        $payload = $request->all();
        Log::info('Tabby Webhook received', $payload);

        $paymentId = (string) ($payload['id'] ?? '');
        $status = strtoupper((string) ($payload['status'] ?? ''));
        $orderRefId = (string) ($payload['order']['reference_id'] ?? '');

        $orderId = 0;
        if (preg_match('/STORE_ORDER_(\d+)_(\d+)/i', $orderRefId, $m)) {
            $orderId = (int) $m[2];
        }

        $order = $orderId > 0 ? Order::withoutGlobalScopes()->find($orderId) : null;
        if (!$order && $paymentId !== '') {
            $order = Order::withoutGlobalScopes()->where('transaction_id', $paymentId)->first();
        }

        if (!$order) {
            Log::warning('Tabby Webhook: Order not found', ['payment_id' => $paymentId, 'ref' => $orderRefId]);
            return response()->json(['status' => 'ORDER_NOT_FOUND'], 200);
        }

        $gateway = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('provider', 'tabby')
            ->first();

        $verifier = $gateway ? TabbyService::forGateway($gateway) : $tabbyService;
        $signature = $request->header('X-Tabby-Signature') ?? $request->header('Authorization');

        if (!$verifier->verifyWebhookSignature($payload, $signature)) {
            Log::warning('Tabby Webhook: Invalid signature', ['order_id' => $order->id]);
            return response()->json(['status' => 'INVALID_SIGNATURE'], 400);
        }

        $wasAlreadyPaid = $order->payment_status === 'paid';
        $isPaid = in_array($status, ['AUTHORIZED', 'CLOSED'], true);

        if ($isPaid) {
            if ($status === 'AUTHORIZED' && $paymentId !== '') {
                $verifier->capturePayment($paymentId, (float) ($order->customer_total ?? $order->total ?? 0));
            }

            $newStatus = in_array($order->status, ['pending', 'processing'], true) ? 'confirmed' : $order->status;
            $order->update([
                'payment_status'  => 'paid',
                'transaction_id'  => $paymentId ?: $order->transaction_id,
                'status'          => $newStatus,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'          => 'tabby',
                    'tabby_payment_id' => $paymentId,
                    'status'           => $status,
                    'paid_at'          => now()->toIso8601String(),
                ]),
            ]);

            if (!$wasAlreadyPaid) {
                try {
                    if ((bool) Setting::get('auto_confirm_enabled', false, $order->tenant_id)) {
                        (new MetaWhatsAppService())->sendOrderConfirmation($order);
                    }
                } catch (\Throwable $e) {
                    Log::warning('WhatsApp auto-confirm failed after Tabby webhook: ' . $e->getMessage());
                }
            }
        } elseif (!$wasAlreadyPaid && in_array($status, ['REJECTED', 'EXPIRED', 'CANCELED'], true)) {
            $order->update(['payment_status' => 'failed']);
        }

        return response()->json(['status' => 'OK'], 200);
    }
}
