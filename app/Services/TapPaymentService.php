<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TapPaymentService
{
    public const SUPPORTED_CURRENCIES = ['SAR', 'USD'];
    public const SUPPORTED_SOURCES = [
        'mada'       => 'src_sa.mada',
        'applepay'   => 'src_apple_pay',
        'creditcard' => 'src_card',
        'all'        => 'src_all',
    ];

    protected string $secretKey;
    protected string $publicKey;
    protected string $mode;
    protected bool $isActive;
    protected bool $isConfigured;

    public function __construct(
        ?string $secretKey = null,
        ?string $publicKey = null,
        ?string $mode = null,
        ?bool $isActive = null
    ) {
        $this->secretKey = $secretKey ?: (string) (Setting::getGlobal('tap_secret_key', Setting::get('tap_secret_key', 'sk_test_sandbox_tap_ordersaif')) ?: 'sk_test_sandbox_tap_ordersaif');
        $this->publicKey = $publicKey ?: (string) (Setting::getGlobal('tap_public_key', Setting::get('tap_public_key', 'pk_test_sandbox_tap_ordersaif')) ?: 'pk_test_sandbox_tap_ordersaif');
        $this->mode = $mode ?: (string) (Setting::getGlobal('tap_mode', Setting::get('tap_mode', 'sandbox')) ?: 'sandbox');
        $this->isActive = $isActive ?? (bool) Setting::getGlobal('tap_active', Setting::get('tap_active', 1));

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
        $publicKey = (string) ($creds['public_key'] ?? $creds['publishable_key'] ?? '');
        $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'sandbox';

        return new self($secretKey, $publicKey, $mode, (bool) $gateway->is_active);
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
        return 'https://api.tap.company/v2';
    }

    public function getSupportedCurrencies(): array
    {
        return self::SUPPORTED_CURRENCIES;
    }

    public function getPublicKey(): string
    {
        return $this->publicKey;
    }

    public function getWebhookUrl(): string
    {
        return url('/api/webhooks/tap');
    }

    /**
     * Create a Tap charge for a store customer order.
     */
    public function createStoreOrderCheckout(Order $order, ?string $currency = null, ?string $source = null): array
    {
        $resolvedCurrency = strtoupper(trim($currency ?: ($order->currency ?? 'SAR')));
        if (!in_array($resolvedCurrency, self::SUPPORTED_CURRENCIES, true)) {
            $resolvedCurrency = 'SAR';
        }

        $amount = (float) ($order->customer_total ?? $order->total ?? 0);
        $sourceKey = strtolower((string) ($source ?: 'all'));
        $sourceId = self::SUPPORTED_SOURCES[$sourceKey] ?? 'src_all';
        $callbackUrl = url("/checkout/payment-callback/tap?order_id={$order->id}");

        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->secretKey)) {
            $simChargeId = 'chg_sim_' . $order->id . '_' . time();
            $simUrl = $callbackUrl . "&simulated=1&status=CAPTURED&tap_id={$simChargeId}&currency={$resolvedCurrency}";

            $order->update([
                'transaction_id'  => $simChargeId,
                'payment_details' => array_merge($order->payment_details ?? [], [
                    'gateway'     => 'tap',
                    'mode'        => 'sandbox',
                    'tap_id'      => $simChargeId,
                    'source'      => $sourceId,
                    'currency'    => $resolvedCurrency,
                    'simulated'   => true,
                ]),
            ]);

            return [
                'success'      => true,
                'redirect_url' => $simUrl,
                'charge_id'    => $simChargeId,
                'currency'     => $resolvedCurrency,
                'mode'         => 'sandbox',
                'message'      => 'تم إنشاء جلسة دفع تجريبية عبر تاب (Sandbox) بنجاح.',
            ];
        }

        $names = explode(' ', trim($order->customer_name ?: 'Customer'));
        $firstName = $names[0] ?? 'Customer';
        $lastName = count($names) > 1 ? implode(' ', array_slice($names, 1)) : 'Client';
        $phoneDigits = preg_replace('/[^0-9]/', '', (string) $order->customer_phone);

        return $this->createCharge([
            'amount'       => round($amount, 2),
            'currency'     => $resolvedCurrency,
            'source_id'    => $sourceId,
            'description'  => "Order #{$order->reference_number}",
            'reference'    => [
                'transaction' => "STORE_ORDER_{$order->tenant_id}_{$order->id}",
                'order'       => (string) $order->reference_number,
            ],
            'metadata'     => [
                'store_order_id' => $order->id,
                'tenant_id'      => $order->tenant_id,
            ],
            'customer'     => [
                'first_name' => $firstName,
                'last_name'  => $lastName,
                'email'      => $order->customer_email ?: 'customer@ordersaif.com',
                'phone'      => [
                    'country_code' => str_starts_with($phoneDigits, '20') ? '20' : '966',
                    'number'       => $phoneDigits ?: '500000000',
                ],
            ],
            'redirect_url' => $callbackUrl,
            'post_url'     => $this->getWebhookUrl(),
            'order'        => $order,
        ]);
    }

    /**
     * Create a charge via Tap Payments API v2.
     */
    public function createCharge(array $params): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'بوابة تاب غير مفعلة أو غير مهيأة.',
            ];
        }

        $currency = strtoupper((string) ($params['currency'] ?? 'SAR'));
        if (!in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            $currency = 'SAR';
        }

        $payload = [
            'amount'            => (float) ($params['amount'] ?? 0),
            'currency'          => $currency,
            'threeDSecure'      => true,
            'save_card'         => false,
            'description'       => (string) ($params['description'] ?? 'OrderSaif Payment'),
            'statement_descriptor' => 'OrderSaif',
            'metadata'          => $params['metadata'] ?? [],
            'reference'         => $params['reference'] ?? [],
            'customer'          => $params['customer'] ?? [],
            'source'            => ['id' => (string) ($params['source_id'] ?? 'src_all')],
            'post'              => ['url' => (string) ($params['post_url'] ?? $this->getWebhookUrl())],
            'redirect'          => ['url' => (string) ($params['redirect_url'] ?? url('/'))],
        ];

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(20)
                ->post($this->getBaseUrl() . '/charges', $payload);

            if ($response->successful()) {
                $data = $response->json();
                $chargeId = $data['id'] ?? null;
                $redirectUrl = $data['transaction']['url'] ?? null;

                if ($redirectUrl) {
                    if (isset($params['order']) && $params['order'] instanceof Order) {
                        $params['order']->update([
                            'transaction_id'  => $chargeId,
                            'payment_details' => array_merge($params['order']->payment_details ?? [], [
                                'gateway'  => 'tap',
                                'mode'     => $this->mode,
                                'tap_id'   => $chargeId,
                                'currency' => $currency,
                            ]),
                        ]);
                    }

                    return [
                        'success'      => true,
                        'redirect_url' => $redirectUrl,
                        'charge_id'    => $chargeId,
                        'currency'     => $currency,
                        'mode'         => $this->mode,
                        'raw'          => $data,
                    ];
                }
            }

            Log::error('Tap createCharge failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => 'فشل إنشاء عملية الدفع في تاب: ' . ($response->json('errors.0.description') ?? 'خطأ غير متوقع'),
            ];
        } catch (\Throwable $e) {
            Log::error('Tap createCharge exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'تعذر الاتصال ببوابة تاب: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Retrieve and verify a Tap charge by ID.
     */
    public function verifyCharge(string $chargeId): array
    {
        if (str_starts_with($chargeId, 'chg_sim_') && $this->isSandboxMode()) {
            return [
                'success' => true,
                'paid'    => true,
                'status'  => 'CAPTURED',
                'id'      => $chargeId,
                'mode'    => 'sandbox',
            ];
        }

        if ($this->isPlaceholderKey($this->secretKey)) {
            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'unconfigured',
                'message' => 'مفاتيح تاب الحقيقية غير مضبوطة.',
            ];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(15)
                ->get($this->getBaseUrl() . "/charges/{$chargeId}");

            if ($response->successful()) {
                $data = $response->json();
                $status = strtoupper((string) ($data['status'] ?? ''));

                return [
                    'success'  => true,
                    'paid'     => in_array($status, ['CAPTURED', 'AUTHORIZED'], true),
                    'status'   => $status,
                    'id'       => $data['id'] ?? $chargeId,
                    'amount'   => $data['amount'] ?? null,
                    'currency' => $data['currency'] ?? null,
                    'metadata' => $data['metadata'] ?? [],
                    'raw'      => $data,
                ];
            }

            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'error',
                'message' => 'تعذر التحقق من العملية في تاب.',
            ];
        } catch (\Throwable $e) {
            Log::error('Tap verifyCharge exception: ' . $e->getMessage());
            return [
                'success' => false,
                'paid'    => false,
                'status'  => 'exception',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Verify Tap webhook hashstring signature (HMAC-SHA256).
     */
    public function verifyWebhookSignature(array $payload, ?string $hashString = null): bool
    {
        if ($this->isSandboxMode() && $this->isPlaceholderKey($this->secretKey)) {
            return true;
        }

        if (empty($hashString)) {
            return false;
        }

        $id = (string) ($payload['id'] ?? '');
        $amount = isset($payload['amount']) ? number_format((float) $payload['amount'], 2, '.', '') : '';
        $currency = (string) ($payload['currency'] ?? '');
        $gatewayRef = (string) ($payload['reference']['gateway'] ?? '');
        $paymentRef = (string) ($payload['reference']['payment'] ?? '');
        $status = (string) ($payload['status'] ?? '');
        $created = (string) ($payload['transaction']['created'] ?? '');

        $toBeHashed = "x_id{$id}x_amount{$amount}x_currency{$currency}x_gateway_reference{$gatewayRef}x_payment_reference{$paymentRef}x_status{$status}x_created{$created}";
        $computed = hash_hmac('sha256', $toBeHashed, $this->secretKey);

        return hash_equals(strtolower($computed), strtolower(trim($hashString)));
    }

    protected function isPlaceholderKey(?string $key): bool
    {
        if (empty($key)) {
            return true;
        }
        return str_contains($key, 'sandbox_tap_ordersaif') || str_contains($key, 'test_tap_ordersaif');
    }
}
