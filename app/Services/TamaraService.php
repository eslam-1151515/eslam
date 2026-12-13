<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TamaraService
{
    public const SUPPORTED_CURRENCIES = ['SAR'];

    protected string $apiToken;
    protected string $notificationToken;
    protected string $publicKey;
    protected string $mode;
    protected bool $isActive;
    protected bool $isConfigured;

    public function __construct(
        ?string $apiToken = null,
        ?string $notificationToken = null,
        ?string $publicKey = null,
        ?string $mode = null,
        ?bool $isActive = null
    ) {
        $this->apiToken = $apiToken ?: (string) (Setting::getGlobal('tamara_api_token', Setting::get('tamara_api_token', 'tamara_test_sandbox_token_ordersaif')) ?: 'tamara_test_sandbox_token_ordersaif');
        $this->notificationToken = $notificationToken ?: (string) (Setting::getGlobal('tamara_notification_token', Setting::get('tamara_notification_token', 'tamara_test_notif_ordersaif')) ?: 'tamara_test_notif_ordersaif');
        $this->publicKey = $publicKey ?: (string) (Setting::getGlobal('tamara_public_key', Setting::get('tamara_public_key', 'tamara_pk_test_ordersaif')) ?: 'tamara_pk_test_ordersaif');
        $this->mode = $mode ?: (string) (Setting::getGlobal('tamara_mode', Setting::get('tamara_mode', 'sandbox')) ?: 'sandbox');
        $this->isActive = $isActive ?? (bool) Setting::getGlobal('tamara_active', Setting::get('tamara_active', 1));

        $this->isConfigured = !empty($this->apiToken);
    }

    public static function forGateway(?PaymentGateway $gateway): self
    {
        if (!$gateway) {
            return new self();
        }

        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $settings = is_array($gateway->settings) ? $gateway->settings : [];

        $apiToken = (string) ($creds['api_token'] ?? $creds['secret_key'] ?? '');
        $notificationToken = (string) ($creds['notification_token'] ?? $creds['webhook_secret'] ?? '');
        $publicKey = (string) ($creds['public_key'] ?? '');
        $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'sandbox';

        return new self($apiToken, $notificationToken, $publicKey, $mode, (bool) $gateway->is_active);
    }

    public function isConfigured(): bool
    {
        return ($this->isConfigured || $this->isSandboxMode()) && $this->isActive;
    }

    public function isLiveMode(): bool
    {
        return strtolower($this->mode) === 'live';
    }

    public function isSandboxMode(): bool
    {
        return !$this->isLiveMode();
    }

    public function getBaseUrl(): string
    {
        return $this->isLiveMode()
            ? 'https://api.tamara.co'
            : 'https://api-sandbox.tamara.co';
    }

    public function getSupportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function getWebhookUrl(): string
    {
        return url('/api/webhooks/tamara');
    }

    /**
     * Create a Tamara BNPL installment checkout session in SAR.
     */
    public function createStoreOrderCheckout(Order $order, ?string $currency = null): array
    {
        $resolvedCurrency = strtoupper(trim($currency ?: ($order->currency ?? 'SAR')));
        if ($resolvedCurrency !== 'SAR') {
            $resolvedCurrency = 'SAR';
        }

        $amount = (float) ($order->customer_total ?? $order->total ?? 0);
        $callbackUrl = url("/checkout/payment-callback/tamara?order_id={$order->id}");

        if ($this->isSandboxMode() && $this->isPlaceholderToken($this->apiToken)) {
            $simId = 'tam_sim_' . $order->id . '_' . time();
            $simUrl = $callbackUrl . "&simulated=1&paymentStatus=approved&orderId={$simId}&currency=SAR";

            $order->update([
                'transaction_id'  => $simId,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'         => 'tamara',
                    'mode'            => 'sandbox',
                    'tamara_order_id' => $simId,
                    'currency'        => 'SAR',
                    'installments'    => 4,
                    'simulated'       => true,
                ]),
            ]);

            return [
                'success'      => true,
                'redirect_url' => $simUrl,
                'session_id'   => $simId,
                'currency'     => 'SAR',
                'mode'         => 'sandbox',
                'message'      => 'تم إنشاء جلسة تقسيط تمارا التجريبية (Sandbox) بنجاح.',
            ];
        }

        $names = explode(' ', trim($order->customer_name ?: 'Customer'));
        $firstName = $names[0] ?? 'Customer';
        $lastName = count($names) > 1 ? implode(' ', array_slice($names, 1)) : 'Client';

        $items = [];
        foreach ($order->items ?? [] as $idx => $item) {
            $price = (float) ($item['price'] ?? $amount);
            $qty = (int) ($item['quantity'] ?? $item['qty'] ?? 1);
            $items[] = [
                'reference_id'    => (string) ($item['product_id'] ?? $item['id'] ?? ($idx + 1)),
                'type'            => 'Physical',
                'name'            => (string) ($item['name'] ?? 'Product'),
                'sku'             => (string) ($item['sku'] ?? ('SKU-' . ($idx + 1))),
                'quantity'        => max(1, $qty),
                'unit_price'      => ['amount' => round($price, 2), 'currency' => 'SAR'],
                'total_amount'    => ['amount' => round($price * max(1, $qty), 2), 'currency' => 'SAR'],
            ];
        }

        if (empty($items)) {
            $items[] = [
                'reference_id' => (string) $order->id,
                'type'         => 'Physical',
                'name'         => "Order #{$order->reference_number}",
                'sku'          => "ORD-{$order->id}",
                'quantity'     => 1,
                'unit_price'   => ['amount' => round($amount, 2), 'currency' => 'SAR'],
                'total_amount' => ['amount' => round($amount, 2), 'currency' => 'SAR'],
            ];
        }

        return $this->createCheckoutSession([
            'order_reference_id' => "STORE_ORDER_{$order->tenant_id}_{$order->id}",
            'order_number'       => (string) $order->reference_number,
            'total_amount'       => ['amount' => round($amount, 2), 'currency' => 'SAR'],
            'shipping_amount'    => ['amount' => round((float) ($order->shipping_cost ?? 0), 2), 'currency' => 'SAR'],
            'tax_amount'         => ['amount' => round((float) ($order->tax_amount ?? 0), 2), 'currency' => 'SAR'],
            'description'        => "Order #{$order->reference_number}",
            'country_code'       => 'SA',
            'payment_type'       => 'PAY_BY_INSTALMENTS',
            'instalments'        => 4,
            'locale'             => 'ar_SA',
            'items'              => $items,
            'consumer'           => [
                'first_name'   => $firstName,
                'last_name'    => $lastName,
                'phone_number' => $this->formatSaudiPhone($order->customer_phone),
                'email'        => $order->customer_email ?: 'customer@ordersaif.com',
            ],
            'shipping_address'   => [
                'first_name'   => $firstName,
                'last_name'    => $lastName,
                'line1'        => $order->customer_address ?: 'Riyadh',
                'city'         => $order->governorate ?: 'Riyadh',
                'country_code' => 'SA',
                'phone_number' => $this->formatSaudiPhone($order->customer_phone),
            ],
            'merchant_url'       => [
                'success'      => $callbackUrl . '&status=success',
                'failure'      => $callbackUrl . '&status=failure',
                'cancel'       => $callbackUrl . '&status=cancel',
                'notification' => $this->getWebhookUrl(),
            ],
            'order'              => $order,
        ]);
    }

    public function createCheckoutSession(array $params): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'بوابة تمارا غير مفعلة أو غير مهيأة.',
            ];
        }

        $orderModel = $params['order'] ?? null;
        unset($params['order']);

        try {
            $response = Http::withToken($this->apiToken)
                ->acceptJson()
                ->timeout(20)
                ->post($this->getBaseUrl() . '/checkout', $params);

            if ($response->successful()) {
                $data = $response->json();
                $tamaraOrderId = $data['order_id'] ?? null;
                $checkoutUrl = $data['checkout_url'] ?? null;

                if ($checkoutUrl) {
                    if ($orderModel instanceof Order) {
                        $orderModel->update([
                            'transaction_id'  => $tamaraOrderId,
                            'payment_details' => array_merge($orderModel->payment_details ?? [], [
                                'gateway'         => 'tamara',
                                'mode'            => $this->mode,
                                'tamara_order_id' => $tamaraOrderId,
                                'currency'        => 'SAR',
                            ]),
                        ]);
                    }

                    return [
                        'success'      => true,
                        'redirect_url' => $checkoutUrl,
                        'session_id'   => $tamaraOrderId,
                        'currency'     => 'SAR',
                        'mode'         => $this->mode,
                        'raw'          => $data,
                    ];
                }
            }

            Log::error('Tamara createCheckoutSession failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => 'فشل إنشاء جلسة تمارا: ' . ($response->json('message') ?? 'خطأ غير متوقع'),
            ];
        } catch (\Throwable $e) {
            Log::error('Tamara exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'تعذر الاتصال ببوابة تمارا: ' . $e->getMessage(),
            ];
        }
    }

    public function authoriseOrder(string $tamaraOrderId): array
    {
        if (str_starts_with($tamaraOrderId, 'tam_sim_') && $this->isSandboxMode()) {
            return [
                'success' => true,
                'status'  => 'authorised',
                'id'      => $tamaraOrderId,
                'mode'    => 'sandbox',
            ];
        }

        try {
            $response = Http::withToken($this->apiToken)
                ->acceptJson()
                ->timeout(15)
                ->post($this->getBaseUrl() . "/orders/{$tamaraOrderId}/authorise");

            return [
                'success' => $response->successful(),
                'status'  => $response->json('status') ?? 'unknown',
                'raw'     => $response->json(),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function verifyOrder(string $tamaraOrderId): array
    {
        if (str_starts_with($tamaraOrderId, 'tam_sim_') && $this->isSandboxMode()) {
            return [
                'success' => true,
                'paid'    => true,
                'status'  => 'approved',
                'id'      => $tamaraOrderId,
                'mode'    => 'sandbox',
            ];
        }

        try {
            $response = Http::withToken($this->apiToken)
                ->acceptJson()
                ->timeout(15)
                ->get($this->getBaseUrl() . "/orders/{$tamaraOrderId}");

            if ($response->successful()) {
                $data = $response->json();
                $status = strtolower((string) ($data['status'] ?? ''));

                return [
                    'success' => true,
                    'paid'    => in_array($status, ['approved', 'authorised', 'fully_captured', 'captured'], true),
                    'status'  => $status,
                    'id'      => $data['order_id'] ?? $tamaraOrderId,
                    'raw'     => $data,
                ];
            }

            return ['success' => false, 'paid' => false, 'status' => 'error'];
        } catch (\Throwable $e) {
            return ['success' => false, 'paid' => false, 'status' => 'exception', 'message' => $e->getMessage()];
        }
    }

    public function verifyWebhookSignature(?string $token = null): bool
    {
        if ($this->isSandboxMode() && $this->isPlaceholderToken($this->notificationToken)) {
            return true;
        }

        if (empty($this->notificationToken)) {
            return true;
        }

        if (empty($token)) {
            return false;
        }

        return hash_equals($this->notificationToken, trim($token));
    }

    protected function formatSaudiPhone(?string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone);
        if (str_starts_with($digits, '966')) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '05')) {
            return '+966' . substr($digits, 1);
        }
        if (str_starts_with($digits, '5') && strlen($digits) === 9) {
            return '+966' . $digits;
        }
        return '+966500000000';
    }

    protected function isPlaceholderToken(?string $token): bool
    {
        if (empty($token)) {
            return true;
        }
        return str_contains($token, 'tamara_test_') || str_contains($token, 'sandbox_token_ordersaif');
    }
}
