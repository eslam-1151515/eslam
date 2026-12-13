<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use App\Services\MetaWhatsAppService;
use App\Services\MoyasarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MoyasarWebhookController extends Controller
{
    public function handle(Request $request, MoyasarService $moyasarService): JsonResponse
    {
        $payload = $request->all();
        Log::info('Moyasar Webhook received', $payload);

        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;
        $paymentId = (string) ($data['id'] ?? $payload['id'] ?? '');
        $status = strtolower((string) ($data['status'] ?? $payload['type'] ?? ''));
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        $orderId = (int) ($metadata['store_order_id'] ?? $request->input('order_id') ?? 0);
        $order = $orderId > 0 ? Order::withoutGlobalScopes()->find($orderId) : null;

        if (!$order && $paymentId !== '') {
            $order = Order::withoutGlobalScopes()->where('transaction_id', $paymentId)->first();
        }

        if (!$order) {
            Log::warning('Moyasar Webhook: Order not found', ['payment_id' => $paymentId, 'metadata' => $metadata]);
            return response()->json(['status' => 'ORDER_NOT_FOUND'], 200);
        }

        $gateway = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('provider', 'moyasar')
            ->first();

        $verifier = $gateway ? MoyasarService::forGateway($gateway) : $moyasarService;
        $signature = $request->header('X-Moyasar-Signature') ?? ($payload['secret_token'] ?? null);

        if (!$verifier->verifyWebhookSignature($payload, $signature)) {
            Log::warning('Moyasar Webhook: Invalid signature', ['order_id' => $order->id]);
            return response()->json(['status' => 'INVALID_SIGNATURE'], 400);
        }

        $wasAlreadyPaid = $order->payment_status === 'paid';
        $isPaid = in_array($status, ['paid', 'captured', 'payment_paid'], true);

        if ($isPaid) {
            $newStatus = in_array($order->status, ['pending', 'processing'], true) ? 'confirmed' : $order->status;
            $order->update([
                'payment_status'  => 'paid',
                'transaction_id'  => $paymentId ?: $order->transaction_id,
                'status'          => $newStatus,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'    => 'moyasar',
                    'moyasar_id' => $paymentId,
                    'status'     => $status,
                    'paid_at'    => now()->toIso8601String(),
                ]),
            ]);

            if (!$wasAlreadyPaid) {
                try {
                    if ((bool) Setting::get('auto_confirm_enabled', false, $order->tenant_id)) {
                        (new MetaWhatsAppService())->sendOrderConfirmation($order);
                    }
                } catch (\Throwable $e) {
                    Log::warning('WhatsApp auto-confirm failed after Moyasar webhook: ' . $e->getMessage());
                }
            }
        } elseif (!$wasAlreadyPaid && in_array($status, ['failed', 'voided', 'expired', 'payment_failed'], true)) {
            $order->update(['payment_status' => 'failed']);
        }

        return response()->json(['status' => 'OK'], 200);
    }
}
