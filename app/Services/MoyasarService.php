<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MoyasarService
{
    public const SUPPORTED_CURRENCIES = ['SAR', 'USD'];
    public const SUPPORTED_METHODS = ['mada', 'applepay', 'creditcard'];

    protected string $publishableKey;
    protected string $secretKey;
    protected string $webhookSecret;
    protected string $mode;
    protected bool $isActive;
    protected bool $isConfigured;

    public function __construct(
        ?string $publishableKey = null,
        ?string $secretKey = null,
        ?string $webhookSecret = null,
        ?string $mode = null,
        ?bool $isActive = null
    ) {
        $this->publishableKey = $publishableKey ?: (string) (Setting::getGlobal('moyasar_publishable_key', Setting::get('moyasar_publishable_key', 'pk_test_sandbox_moyasar_ordersaif')) ?: 'pk_test_sandbox_moyasar_ordersaif');
        $this->secretKey = $secretKey ?: (string) (Setting::getGlobal('moyasar_secret_key', Setting::get('moyasar_secret_key', 'sk_test_sandbox_moyasar_ordersaif')) ?: 'sk_test_sandbox_moyasar_ordersaif');
        $this->webhookSecret = $webhookSecret ?: (string) (Setting::getGlobal('moyasar_webhook_secret', Setting::get('moyasar_webhook_secret', 'whsec_test_moyasar_ordersaif')) ?: 'whsec_test_moyasar_ordersaif');
        $this->mode = $mode ?: (string) (Setting::getGlobal('moyasar_mode', Setting::get('moyasar_mode', 'sandbox')) ?: 'sandbox');
        $this->isActive = $isActive ?? (bool) Setting::getGlobal('moyasar_active', Setting::get('moyasar_active', 1));

        $this->isConfigured = !empty($this->secretKey);
    }

    public static function forGateway(?PaymentGateway $gateway): self
    {
        if (!$gateway) {
            return new self();
        }

        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $settings = is_array($gateway->settings) ? $gateway->settings : [];

        $publishableKey = (string) ($creds['publishable_key'] ?? $creds['public_key'] ?? '');
        $secretKey = (string) ($creds['secret_key'] ?? $creds['api_key'] ?? '');
        $webhookSecret = (string) ($creds['webhook_secret'] ?? '');
        $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'sandbox';

        return new self($publishableKey, $secretKey, $webhookSecret, $mode, (bool) $gateway->is_active);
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
        return 'https://api.moyasar.com/v1';
    }

    public function getSupportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function getSupportedMethods(): array
    {
        return self::SUPPORTED_METHODS;
    }

    public function getPublishableKey(): string
    {
        return $this->publishableKey;
    }

    public function getWebhookUrl(): string
    {
        return url('/api/webhooks/moyasar');
    }

    /**
     * Create a Moyasar payment session (Invoice) for a store order.
     */
    public function createStoreOrderCheckout(Order $order, ?string $currency = null, ?string $paymentMethod = null): array
    {
        $resolvedCurrency = strtoupper(trim($currency ?: ($order->currency ?? 'SAR')));
        if (!in_array($resolvedCurrency, self::SUPPORTED_CURRENCIES, true)) {
            $resolvedCurrency = 'SAR';
        }

        $amount = (float) ($order->customer_total ?? $order->total ?? 0);
        $amountHalalas = (int) round($amount * 100);
        $callbackUrl = url("/checkout/payment-callback/moyasar?order_id={$order->id}");

        $method = $paymentMethod && in_array(strtolower($paymentMethod), self::SUPPORTED_METHODS, true)
            ? strtolower($paymentMethod)
            : 'mada';

        // Sandbox simulation when using default/placeholder test keys or empty real keys
        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->secretKey)) {
            $simId = 'moy_sim_' . $order->id . '_' . time();
            $simUrl = $callbackUrl . "&simulated=1&status=paid&id={$simId}&method={$method}&currency={$resolvedCurrency}";

            $order->update([
                'transaction_id'  => $simId,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'          => 'moyasar',
                    'mode'             => 'sandbox',
                    'moyasar_id'       => $simId,
                    'currency'         => $resolvedCurrency,
                    'payment_method'   => $method,
                    'simulated'        => true,
                ]),
            ]);

            return [
                'success'      => true,
                'redirect_url' => $simUrl,
                'session_id'   => $simId,
                'currency'     => $resolvedCurrency,
                'mode'         => 'sandbox',
                'message'      => 'تم إنشاء جلسة دفع تجريبية عبر ميسر (Sandbox) بنجاح.',
            ];
        }

        return $this->createSession([
            'amount'       => $amountHalalas,
            'currency'     => $resolvedCurrency,
            'description'  => "Order #{$order->reference_number} (Tenant #{$order->tenant_id})",
            'callback_url' => $callbackUrl,
            'metadata'     => [
                'store_order_id' => $order->id,
                'tenant_id'      => $order->tenant_id,
                'reference'      => $order->reference_number,
                'method'         => $method,
            ],
            'order'        => $order,
        ]);
    }

    /**
     * Create a generic Moyasar invoice/session.
     */
    public function createSession(array $params): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'بوابة ميسر غير مفعلة أو غير مهيأة.',
            ];
        }

        $currency = strtoupper((string) ($params['currency'] ?? 'SAR'));
        if (!in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            $currency = 'SAR';
        }

        $amountSmallest = (int) ($params['amount'] ?? 0);
        if ($amountSmallest <= 0 && isset($params['amount_decimal'])) {
            $amountSmallest = (int) round(((float) $params['amount_decimal']) * 100);
        }

        $payload = [
            'amount'       => max(100, $amountSmallest),
            'currency'     => $currency,
            'description'  => (string) ($params['description'] ?? 'OrderSaif Payment'),
            'callback_url' => (string) ($params['callback_url'] ?? url('/')),
            'metadata'     => $params['metadata'] ?? [],
        ];

        try {
            $response = Http::withBasicAuth($this->secretKey, '')
                ->acceptJson()
                ->timeout(20)
                ->post($this->getBaseUrl() . '/invoices', $payload);

            if ($response->successful()) {
                $data = $response->json();
                $invoiceId = $data['id'] ?? null;
                $invoiceUrl = $data['url'] ?? null;

                if ($invoiceUrl) {
                    if (isset($params['order']) && $params['order'] instanceof Order) {
                        $params['order']->update([
                            'transaction_id'  => $invoiceId,
                            'payment_details' => array_merge($params['order']->payment_details ?? [], [
                                'gateway'            => 'moyasar',
                                'mode'               => $this->mode,
                                'moyasar_invoice_id' => $invoiceId,
                                'currency'           => $currency,
                            ]),
                        ]);
                    }

                    return [
                        'success'      => true,
                        'redirect_url' => $invoiceUrl,
                        'session_id'   => $invoiceId,
                        'currency'     => $currency,
                        'mode'         => $this->mode,
                        'raw'          => $data,
                    ];
                }
            }

            Log::error('Moyasar createSession failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => 'فشل إنشاء جلسة ميسر: ' . ($response->json('message') ?? 'خطأ غير متوقع'),
            ];
        } catch (\Throwable $e) {
            Log::error('Moyasar exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'تعذر الاتصال ببوابة ميسر: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Verify a Moyasar payment by ID.
     */
    public function verifyPayment(string $paymentId): array
    {
        if (str_starts_with($paymentId, 'moy_sim_') && $this->isSandboxMode()) {
            return [
                'success' => true,
                'paid'    => true,
                'status'  => 'paid',
                'id'      => $paymentId,
                'mode'    => 'sandbox',
            ];
        }

        if ($this->isPlaceholderKey($this->secretKey)) {
            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'unconfigured',
                'message' => 'مفاتيح ميسر الحقيقية غير مضبوطة.',
            ];
        }

        try {
            $response = Http::withBasicAuth($this->secretKey, '')
                ->acceptJson()
                ->timeout(15)
                ->get($this->getBaseUrl() . "/payments/{$paymentId}");

            if ($response->successful()) {
                $data = $response->json();
                $status = strtolower((string) ($data['status'] ?? ''));

                return [
                    'success'  => true,
                    'paid'     => in_array($status, ['paid', 'captured'], true),
                    'status'   => $status,
                    'id'       => $data['id'] ?? $paymentId,
                    'amount'   => isset($data['amount']) ? ((int) $data['amount']) / 100 : null,
                    'currency' => $data['currency'] ?? null,
                    'metadata' => $data['metadata'] ?? [],
                    'raw'      => $data,
                ];
            }

            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'error',
                'message' => $response->json('message') ?? 'تعذر التحقق من الدفع.',
            ];
        } catch (\Throwable $e) {
            Log::error('Moyasar verifyPayment exception: ' . $e->getMessage());
            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'exception',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Verify Moyasar webhook secret token / signature.
     */
    public function verifyWebhookSignature(array $payload, ?string $signature = null): bool
    {
        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->webhookSecret)) {
            return true;
        }

        $secretToken = $payload['secret_token'] ?? $signature ?? '';
        if (empty($this->webhookSecret)) {
            return true;
        }

        if (empty($secretToken)) {
            return false;
        }

        return hash_equals($this->webhookSecret, (string) $secretToken);
    }

    protected function isPlaceholderKey(?string $key): bool
    {
        if (empty($key)) {
            return true;
        }
        return str_contains($key, 'sandbox_moyasar_ordersaif') || str_contains($key, 'test_moyasar_ordersaif');
    }
}
