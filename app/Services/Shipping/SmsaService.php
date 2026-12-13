<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use App\Models\ShippingGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsaService implements ShippingProviderInterface
{
    protected string $sandboxUrl = 'https://ecomapis-sandbox.azurewebsites.net';
    protected string $liveUrl = 'https://ecomapis.smsaexpress.com';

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
     * Create a shipment and generate an airway bill via SMSA Express.
     */
    public function createShipment(Order $order, ShippingGateway $gateway, array $options = []): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $apiKey = (string) ($creds['api_key'] ?? $creds['passkey'] ?? 'smsa_sandbox_passkey_ordersaif');
        $isSandbox = $this->isSandboxMode($gateway);

        if ($isSandbox && $this->isPlaceholderKey($apiKey)) {
            $awb = 'SMSA' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT) . rand(100, 999);
            return [
                'success'         => true,
                'tracking_number' => $awb,
                'airway_bill_url' => $this->getAirwayBillUrl($awb, $gateway),
                'status'          => 'created',
                'cost'            => (float) ($order->shipping_cost ?? 25),
                'mode'            => 'sandbox',
                'raw_response'    => [
                    'simulated' => true,
                    'awb'       => $awb,
                    'provider'  => 'smsa',
                    'currency'  => 'SAR',
                ],
            ];
        }

        $codAmount = method_exists($order, 'getCodDueAmount')
            ? (float) $order->getCodDueAmount()
            : (($order->payment_status === 'paid') ? 0.0 : (float) ($order->total ?? 0));

        $payload = [
            'ConsigneeAddress' => [
                'ContactName'  => (string) ($order->customer_name ?: 'Customer'),
                'ContactPhoneNumber' => $this->formatSaudiPhone($order->customer_phone),
                'City'         => (string) ($order->governorate ?: 'Riyadh'),
                'Country'      => 'SA',
                'AddressLine1' => (string) ($order->customer_address ?: 'Riyadh, Saudi Arabia'),
            ],
            'ShipperAddress' => [
                'ContactName'  => (string) ($creds['shipper_name'] ?? config('app.name', 'OrderSaif Store')),
                'ContactPhoneNumber' => (string) ($creds['shipper_phone'] ?? '+966500000000'),
                'City'         => (string) ($creds['shipper_city'] ?? 'Riyadh'),
                'Country'      => 'SA',
                'AddressLine1' => (string) ($creds['shipper_address'] ?? 'Riyadh Warehouse'),
            ],
            'OrderNumber'       => (string) $order->reference_number,
            'DeclaredValue'     => (float) ($order->total ?? 0),
            'CODAmount'         => $codAmount,
            'Parcels'           => max(1, count($order->items ?? [])),
            'ShipDate'          => now()->toIso8601String(),
            'ShipmentCurrency'  => 'SAR',
            'Weight'            => (float) ($options['weight'] ?? 1.0),
            'WeightUnit'        => 'KG',
            'ContentDescription'=> "Order #{$order->reference_number}",
        ];

        try {
            $response = Http::withHeaders([
                'apikey'       => $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(20)->post($this->getBaseUrl($gateway) . '/api/shipment/b2c/new', $payload);

            if ($response->successful()) {
                $data = $response->json();
                $awb = $data['sawb'] ?? $data['waybills'][0]['awb'] ?? null;

                if ($awb) {
                    return [
                        'success'         => true,
                        'tracking_number' => (string) $awb,
                        'airway_bill_url' => $this->getAirwayBillUrl((string) $awb, $gateway),
                        'status'          => 'created',
                        'cost'            => (float) ($order->shipping_cost ?? 0),
                        'raw_response'    => $data,
                    ];
                }
            }

            Log::error('SMSA createShipment failed', ['status' => $response->status(), 'body' => $response->body()]);
            return [
                'success' => false,
                'error'   => 'فشل إنشاء شحنة سمسا: ' . ($response->json('title') ?? $response->json('message') ?? 'خطأ غير متوقع'),
            ];
        } catch (\Throwable $e) {
            Log::error('SMSA exception: ' . $e->getMessage());
            return ['success' => false, 'error' => 'تعذر الاتصال بسمسا: ' . $e->getMessage()];
        }
    }

    public function trackShipment(string $trackingNumber, ShippingGateway $gateway): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $apiKey = (string) ($creds['api_key'] ?? $creds['passkey'] ?? '');

        if ($this->isSandboxMode($gateway) && (str_starts_with($trackingNumber, 'SMSA') || $this->isPlaceholderKey($apiKey))) {
            return [
                'success'         => true,
                'tracking_number' => $trackingNumber,
                'status'          => 'in_transit',
                'status_label'    => 'الشحنة في الطريق (تجريبي - سمسا)',
                'scans'           => [
                    ['activity' => 'Shipment Created', 'location' => 'Riyadh Hub', 'date' => now()->subHours(2)->toIso8601String()],
                ],
                'mode'            => 'sandbox',
            ];
        }

        try {
            $response = Http::withHeaders(['apikey' => $apiKey])
                ->timeout(15)
                ->get($this->getBaseUrl($gateway) . "/api/track/single/{$trackingNumber}");

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'success'         => true,
                    'tracking_number' => $trackingNumber,
                    'status'          => (string) ($data['Scans'][0]['ScanDescription'] ?? 'in_transit'),
                    'scans'           => $data['Scans'] ?? [],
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
        $apiKey = (string) ($creds['api_key'] ?? $creds['passkey'] ?? '');

        if ($this->isSandboxMode($gateway) && $this->isPlaceholderKey($apiKey)) {
            return true;
        }

        try {
            $response = Http::withHeaders(['apikey' => $apiKey])
                ->timeout(15)
                ->post($this->getBaseUrl($gateway) . "/api/shipment/cancel/{$trackingNumber}");

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('SMSA cancelShipment failed: ' . $e->getMessage());
            return false;
        }
    }

    public function getAirwayBillUrl(string $trackingNumber, ShippingGateway $gateway): string
    {
        return "https://www.smsaexpress.com/sa/ar/trackingdetails?tracknumbers={$trackingNumber}";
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
        return empty($key) || str_contains($key, 'sandbox_passkey_ordersaif') || str_contains($key, 'test_');
    }
}
