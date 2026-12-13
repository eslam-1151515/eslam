<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TabbyService
{
    public const SUPPORTED_CURRENCIES = ['SAR'];

    protected string $secretKey;
    protected string $publicKey;
    protected string $merchantCode;
    protected string $webhookSecret;
    protected string $mode;
    protected bool $isActive;
    protected bool $isConfigured;

    public function __construct(
        ?string $secretKey = null,
        ?string $publicKey = null,
        ?string $merchantCode = null,
        ?string $webhookSecret = null,
        ?string $mode = null,
        ?bool $isActive = null
    ) {
        $this->secretKey = $secretKey ?: (string) (Setting::getGlobal('tabby_secret_key', Setting::get('tabby_secret_key', 'sk_test_sandbox_tabby_ordersaif')) ?: 'sk_test_sandbox_tabby_ordersaif');
        $this->publicKey = $publicKey ?: (string) (Setting::getGlobal('tabby_public_key', Setting::get('tabby_public_key', 'pk_test_sandbox_tabby_ordersaif')) ?: 'pk_test_sandbox_tabby_ordersaif');
        $this->merchantCode = $merchantCode ?: (string) (Setting::getGlobal('tabby_merchant_code', Setting::get('tabby_merchant_code', 'ordersaif_sa')) ?: 'ordersaif_sa');
        $this->webhookSecret = $webhookSecret ?: (string) (Setting::getGlobal('tabby_webhook_secret', Setting::get('tabby_webhook_secret', 'whsec_test_tabby_ordersaif')) ?: 'whsec_test_tabby_ordersaif');
        $this->mode = $mode ?: (string) (Setting::getGlobal('tabby_mode', Setting::get('tabby_mode', 'sandbox')) ?: 'sandbox');
        $this->isActive = $isActive ?? (bool) Setting::getGlobal('tabby_active', Setting::get('tabby_active', 1));

        $this->isConfigured = !empty($this->secretKey);
    }

    public static function forGateway(?PaymentGateway $gateway): self
    {
        if (!$gateway) {
            return new self();
        }

        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $settings = is_array($gateway->settings) ? $gateway->settings : [];

        $secretKey = (string) ($creds['secret_key'] ?? $creds['api_key'] ?? '');
        $publicKey = (string) ($creds['public_key'] ?? '');
        $merchantCode = (string) ($creds['merchant_code'] ?? 'ordersaif_sa');
        $webhookSecret = (string) ($creds['webhook_secret'] ?? '');
        $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'sandbox';

        return new self($secretKey, $publicKey, $merchantCode, $webhookSecret, $mode, (bool) $gateway->is_active);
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
        return 'https://api.tabby.ai/api/v2';
    }

    public function getSupportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function getWebhookUrl(): string
    {
        return url('/api/webhooks/tabby');
    }

    /**
     * Create a Tabby BNPL installment checkout session in SAR.
     */
    public function createStoreOrderCheckout(Order $order, ?string $currency = null): array
    {
        $resolvedCurrency = strtoupper(trim($currency ?: ($order->currency ?? 'SAR')));
        if ($resolvedCurrency !== 'SAR') {
            $resolvedCurrency = 'SAR';
        }

        $amount = (float) ($order->customer_total ?? $order->total ?? 0);
        $callbackUrl = url("/checkout/payment-callback/tabby?order_id={$order->id}");

        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->secretKey)) {
            $simId = 'tab_sim_' . $order->id . '_' . time();
            $simUrl = $callbackUrl . "&simulated=1&status=AUTHORIZED&payment_id={$simId}&currency=SAR";

            $order->update([
                'transaction_id'  => $simId,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'          => 'tabby',
                    'mode'             => 'sandbox',
                    'tabby_payment_id' => $simId,
                    'currency'         => 'SAR',
                    'installments'     => 4,
                    'simulated'        => true,
                ]),
            ]);

            return [
                'success'      => true,
                'redirect_url' => $simUrl,
                'session_id'   => $simId,
                'currency'     => 'SAR',
                'mode'         => 'sandbox',
                'message'      => 'تم إنشاء جلسة تقسيط تابي التجريبية (Sandbox) بنجاح.',
            ];
        }

        $items = [];
        foreach ($order->items ?? [] as $idx => $item) {
            $items[] = [
                'title'      => (string) ($item['name'] ?? 'Product'),
                'quantity'   => max(1, (int) ($item['quantity'] ?? $item['qty'] ?? 1)),
                'unit_price' => number_format((float) ($item['price'] ?? $amount), 2, '.', ''),
                'category'   => 'General',
            ];
        }

        return $this->createCheckoutSession([
            'payment' => [
                'amount'      => number_format($amount, 2, '.', ''),
                'currency'    => 'SAR',
                'description' => "Order #{$order->reference_number}",
                'buyer'       => [
                    'phone' => $this->formatSaudiPhone($order->customer_phone),
                    'email' => $order->customer_email ?: 'customer@ordersaif.com',
                    'name'  => $order->customer_name ?: 'Customer',
                ],
                'order' => [
                    'reference_id' => "STORE_ORDER_{$order->tenant_id}_{$order->id}",
                    'items'        => $items,
                ],
            ],
            'lang'          => 'ar',
            'merchant_code' => $this->merchantCode,
            'merchant_urls' => [
                'success' => $callbackUrl . '&status=success',
                'cancel'  => $callbackUrl . '&status=cancel',
                'failure' => $callbackUrl . '&status=failure',
            ],
            'order_model' => $order,
        ]);
    }

    public function createCheckoutSession(array $params): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'بوابة تابي غير مفعلة أو غير مهيأة.',
            ];
        }

        $orderModel = $params['order_model'] ?? null;
        unset($params['order_model']);

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(20)
                ->post($this->getBaseUrl() . '/checkout', $params);

            if ($response->successful()) {
                $data = $response->json();
                $paymentId = $data['payment']['id'] ?? null;
                $webUrl = $data['configuration']['available_products']['installments'][0]['web_url'] ?? null;

                if ($webUrl) {
                    if ($orderModel instanceof Order) {
                        $orderModel->update([
                            'transaction_id'  => $paymentId,
                            'payment_details' => array_merge($orderModel->payment_details ?? [], [
                                'gateway'          => 'tabby',
                                'mode'             => $this->mode,
                                'tabby_payment_id' => $paymentId,
                                'currency'         => 'SAR',
                            ]),
                        ]);
                    }

                    return [
                        'success'      => true,
                        'redirect_url' => $webUrl,
                        'session_id'   => $paymentId,
                        'currency'     => 'SAR',
                        'mode'         => $this->mode,
                        'raw'          => $data,
                    ];
                }
            }

            Log::error('Tabby createCheckoutSession failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => 'فشل إنشاء جلسة تابي: ' . ($response->json('error') ?? 'غير مؤهل للتقسيط أو خطأ في الاتصال'),
            ];
        } catch (\Throwable $e) {
            Log::error('Tabby exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'تعذر الاتصال ببوابة تابي: ' . $e->getMessage(),
            ];
        }
    }

    public function verifyPayment(string $paymentId): array
    {
        if (str_starts_with($paymentId, 'tab_sim_') && $this->isSandboxMode()) {
            return [
                'success' => true,
                'paid'    => true,
                'status'  => 'AUTHORIZED',
                'id'      => $paymentId,
                'mode'    => 'sandbox',
            ];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(15)
                ->get($this->getBaseUrl() . "/payments/{$paymentId}");

            if ($response->successful()) {
                $data = $response->json();
                $status = strtoupper((string) ($data['status'] ?? ''));

                return [
                    'success' => true,
                    'paid'    => in_array($status, ['AUTHORIZED', 'CLOSED'], true),
                    'status'  => $status,
                    'id'      => $data['id'] ?? $paymentId,
                    'raw'     => $data,
                ];
            }

            return ['success' => false, 'paid' => false, 'status' => 'error'];
        } catch (\Throwable $e) {
            return ['success' => false, 'paid' => false, 'status' => 'exception', 'message' => $e->getMessage()];
        }
    }

    public function capturePayment(string $paymentId, float $amount): array
    {
        if (str_starts_with($paymentId, 'tab_sim_') && $this->isSandboxMode()) {
            return ['success' => true, 'status' => 'CLOSED', 'id' => $paymentId, 'mode' => 'sandbox'];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(15)
                ->post($this->getBaseUrl() . "/payments/{$paymentId}/captures", [
                    'amount' => number_format($amount, 2, '.', ''),
                ]);

            return [
                'success' => $response->successful(),
                'raw'     => $response->json(),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function verifyWebhookSignature(array $payload, ?string $signature = null): bool
    {
        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->webhookSecret)) {
            return true;
        }

        if (empty($this->webhookSecret)) {
            return true;
        }

        if (empty($signature)) {
            return false;
        }

        $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $computed = hash_hmac('sha256', (string) $raw, $this->webhookSecret);

        return hash_equals(strtolower($computed), strtolower(trim($signature)))
            || hash_equals($this->webhookSecret, trim($signature));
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

    protected function isPlaceholderKey(?string $key): bool
    {
        if (empty($key)) {
            return true;
        }
        return str_contains($key, 'sandbox_tabby_ordersaif') || str_contains($key, 'test_tabby_ordersaif');
    }
}
