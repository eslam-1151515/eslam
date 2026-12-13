<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use App\Models\ShippingGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RedboxService implements ShippingProviderInterface
{
    protected string $sandboxUrl = 'https://stage-api.redboxsa.com/v3';
    protected string $liveUrl = 'https://api.redboxsa.com/v3';

    public function isSandboxMode(ShippingGateway $gateway): bool
    {
        $settings = is_array($gateway->settings) ? $gateway->settings : [];
        return empty($settings['is_live']) && (($settings['mode'] ?? 'sandbox') !== 'live');
    }

    public function getBaseUrl(ShippingGateway $gateway): string
    {
        return $this->isSandboxMode($gateway) ? $this->sandboxUrl : $this->liveUrl;
    }

    /**
     * Create a RedBox shipment (Locker / Home Delivery) in Saudi Arabia.
     */
    public function createShipment(Order $order, ShippingGateway $gateway, array $options = []): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $apiKey = (string) ($creds['api_key'] ?? $creds['token'] ?? 'redbox_sandbox_token_ordersaif');

        if ($this->isSandboxMode($gateway) && $this->isPlaceholderKey($apiKey)) {
            $tracking = 'RBX' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT) . rand(100, 999);
            return [
                'success'         => true,
                'tracking_number' => $tracking,
                'airway_bill_url' => $this->getAirwayBillUrl($tracking, $gateway),
                'status'          => 'created',
                'cost'            => (float) ($order->shipping_cost ?? 20),
                'mode'            => 'sandbox',
                'raw_response'    => [
                    'simulated'       => true,
                    'tracking_number' => $tracking,
                    'provider'        => 'redbox',
                    'currency'        => 'SAR',
                ],
            ];
        }

        $codAmount = method_exists($order, 'getCodDueAmount')
            ? (float) $order->getCodDueAmount()
            : (($order->payment_status === 'paid') ? 0.0 : (float) ($order->total ?? 0));

        $payload = [
            'reference'        => (string) $order->reference_number,
            'cod_amount'       => $codAmount,
            'cod_currency'     => 'SAR',
            'customer_name'    => (string) ($order->customer_name ?: 'Customer'),
            'customer_phone'   => $this->formatSaudiPhone($order->customer_phone),
            'customer_email'   => (string) ($order->customer_email ?: 'customer@ordersaif.com'),
            'customer_address' => (string) ($order->customer_address ?: 'Riyadh'),
            'customer_city'    => (string) ($order->governorate ?: 'Riyadh'),
            'point_id'         => $options['point_id'] ?? null,
            'items'            => array_map(fn ($item) => [
                'name'       => (string) ($item['name'] ?? 'Product'),
                'quantity'   => (int) ($item['quantity'] ?? $item['qty'] ?? 1),
                'unit_price' => (float) ($item['price'] ?? 0),
                'currency'   => 'SAR',
            ], $order->items ?? []),
        ];

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(20)
                ->post($this->getBaseUrl($gateway) . '/shipments', $payload);

            if ($response->successful()) {
                $data = $response->json();
                $tracking = $data['tracking_number'] ?? $data['shipment']['tracking_number'] ?? null;

                if ($tracking) {
                    return [
                        'success'         => true,
                        'tracking_number' => (string) $tracking,
                        'airway_bill_url' => (string) ($data['label_url'] ?? $this->getAirwayBillUrl((string) $tracking, $gateway)),
                        'status'          => 'created',
                        'cost'            => (float) ($order->shipping_cost ?? 0),
                        'raw_response'    => $data,
                    ];
                }
            }

            Log::error('RedBox createShipment failed', ['status' => $response->status(), 'body' => $response->body()]);
            return [
                'success' => false,
                'error'   => 'فشل إنشاء شحنة رد بوكس: ' . ($response->json('message') ?? 'خطأ غير متوقع'),
            ];
        } catch (\Throwable $e) {
            Log::error('RedBox exception: ' . $e->getMessage());
            return ['success' => false, 'error' => 'تعذر الاتصال برد بوكس: ' . $e->getMessage()];
        }
    }

    public function trackShipment(string $trackingNumber, ShippingGateway $gateway): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $apiKey = (string) ($creds['api_key'] ?? $creds['token'] ?? '');

        if ($this->isSandboxMode($gateway) && (str_starts_with($trackingNumber, 'RBX') || $this->isPlaceholderKey($apiKey))) {
            return [
                'success'         => true,
                'tracking_number' => $trackingNumber,
                'status'          => 'in_transit',
                'status_label'    => 'في الطريق إلى نقطة استلام رد بوكس (تجريبي)',
                'mode'            => 'sandbox',
            ];
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->get($this->getBaseUrl($gateway) . "/shipments/{$trackingNumber}");

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'success'         => true,
                    'tracking_number' => $trackingNumber,
                    'status'          => (string) ($data['status'] ?? 'in_transit'),
                    'raw'             => $data,
                ];
            }

            return ['success' => false, 'status' => 'unknown'];
        } catch (\Throwable $e) {
            return ['success' => false, 'status' => 'error', 'error' => $e->getMessage()];
        }
    }

    public function cancelShipment(string $trackingNumber, ShippingGateway $gateway): bool
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $apiKey = (string) ($creds['api_key'] ?? $creds['token'] ?? '');

        if ($this->isSandboxMode($gateway) && $this->isPlaceholderKey($apiKey)) {
            return true;
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->delete($this->getBaseUrl($gateway) . "/shipments/{$trackingNumber}");

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('RedBox cancelShipment failed: ' . $e->getMessage());
            return false;
        }
    }

    public function getAirwayBillUrl(string $trackingNumber, ShippingGateway $gateway): string
    {
        return "https://redboxsa.com/track/{$trackingNumber}";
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
        return '+966500000000';
    }

    protected function isPlaceholderKey(?string $key): bool
    {
        return empty($key) || str_contains($key, 'sandbox_token_ordersaif') || str_contains($key, 'test_');
    }
}
