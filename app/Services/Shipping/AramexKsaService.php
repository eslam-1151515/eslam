<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use App\Models\ShippingGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AramexKsaService implements ShippingProviderInterface
{
    protected string $sandboxUrl = 'https://ws.sbx.aramex.net/ShippingAPI.V2';
    protected string $liveUrl = 'https://ws.aramex.net/ShippingAPI.V2';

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
     * Create an Aramex KSA shipment with SAR currency & SA country code.
     */
    public function createShipment(Order $order, ShippingGateway $gateway, array $options = []): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $accountNumber = (string) ($creds['account_number'] ?? '20016');
        $userName = (string) ($creds['user_name'] ?? $creds['account_email'] ?? 'aramex_sandbox@ordersaif.com');
        $password = (string) ($creds['password'] ?? $creds['api_key'] ?? 'aramex_sandbox_pass_ordersaif');
        $accountPin = (string) ($creds['account_pin'] ?? '331421');
        $accountEntity = (string) ($creds['account_entity'] ?? 'RUH');
        $accountCountryCode = (string) ($creds['account_country_code'] ?? 'SA');

        if ($this->isSandboxMode($gateway) && $this->isPlaceholderCreds($userName, $password)) {
            $tracking = 'ARXSA' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT) . rand(100, 999);
            return [
                'success'         => true,
                'tracking_number' => $tracking,
                'airway_bill_url' => $this->getAirwayBillUrl($tracking, $gateway),
                'status'          => 'created',
                'cost'            => (float) ($order->shipping_cost ?? 28),
                'mode'            => 'sandbox',
                'raw_response'    => [
                    'simulated' => true,
                    'id'        => $tracking,
                    'provider'  => 'aramex_ksa',
                    'currency'  => 'SAR',
                ],
            ];
        }

        $codAmount = method_exists($order, 'getCodDueAmount')
            ? (float) $order->getCodDueAmount()
            : (($order->payment_status === 'paid') ? 0.0 : (float) ($order->total ?? 0));

        $itemsCount = 1;
        if (is_array($order->items)) {
            $itemsCount = array_sum(array_column($order->items, 'qty')) ?: count($order->items) ?: 1;
        }

        try {
            $response = Http::acceptJson()->timeout(20)->post(
                $this->getBaseUrl($gateway) . '/Shipping/Service_1_0.svc/json/CreateShipments',
                [
                    'ClientInfo' => [
                        'UserName'           => $userName,
                        'Password'           => $password,
                        'Version'            => 'v1.0',
                        'AccountNumber'      => $accountNumber,
                        'AccountPin'         => $accountPin,
                        'AccountEntity'      => $accountEntity,
                        'AccountCountryCode' => $accountCountryCode,
                    ],
                    'Shipments' => [
                        [
                            'Reference1' => (string) $order->reference_number,
                            'Shipper'    => [
                                'Reference1'    => (string) $order->tenant_id,
                                'AccountNumber' => $accountNumber,
                                'PartyAddress'  => [
                                    'Line1'       => (string) ($creds['shipper_address'] ?? 'Riyadh Warehouse'),
                                    'City'        => (string) ($creds['shipper_city'] ?? 'Riyadh'),
                                    'CountryCode' => 'SA',
                                ],
                                'Contact' => [
                                    'PersonName'   => config('app.name', 'OrderSaif'),
                                    'CompanyName'  => config('app.name', 'OrderSaif'),
                                    'PhoneNumber1' => (string) ($creds['shipper_phone'] ?? '+966500000000'),
                                    'CellPhone'    => (string) ($creds['shipper_phone'] ?? '+966500000000'),
                                ],
                            ],
                            'Consignee' => [
                                'Reference1'   => (string) $order->reference_number,
                                'PartyAddress' => [
                                    'Line1'       => (string) ($order->customer_address ?: 'Riyadh'),
                                    'City'        => (string) ($order->governorate ?: 'Riyadh'),
                                    'CountryCode' => 'SA',
                                ],
                                'Contact' => [
                                    'PersonName'   => (string) ($order->customer_name ?: 'Customer'),
                                    'PhoneNumber1' => $this->formatSaudiPhone($order->customer_phone),
                                    'CellPhone'    => $this->formatSaudiPhone($order->customer_phone),
                                ],
                            ],
                            'ShippingDateTime'       => now()->toIso8601String(),
                            'DueDate'                => now()->addDays(2)->toIso8601String(),
                            'Comments'               => "Order #{$order->reference_number}",
                            'PickupLocation'         => 'Reception',
                            'OperationsInstructions' => 'Handle with care',
                            'Details'                => [
                                'ActualWeight'       => ['Value' => (float) ($options['weight'] ?? 1.0), 'Unit' => 'KG'],
                                'DescriptionOfGoods' => "Order #{$order->reference_number}",
                                'GoodsOriginCountry' => 'SA',
                                'NumberOfPieces'     => $itemsCount,
                                'ProductGroup'       => 'DOM',
                                'ProductType'        => 'CDS',
                                'PaymentType'        => 'P',
                                'CustomsValueAmount' => [
                                    'CurrencyCode' => 'SAR',
                                    'Value'        => (float) ($order->total ?? 0),
                                ],
                                'CashOnDeliveryAmount' => [
                                    'CurrencyCode' => 'SAR',
                                    'Value'        => $codAmount,
                                ],
                            ],
                        ],
                    ],
                ]
            );

            if ($response->successful()) {
                $data = $response->json();
                $shipmentResult = $data['Shipments'][0] ?? null;

                if ($shipmentResult && !empty($shipmentResult['ID'])) {
                    $trackingNumber = (string) $shipmentResult['ID'];
                    return [
                        'success'         => true,
                        'tracking_number' => $trackingNumber,
                        'airway_bill_url' => $shipmentResult['ShipmentLabel']['LabelURL'] ?? $this->getAirwayBillUrl($trackingNumber, $gateway),
                        'status'          => 'created',
                        'cost'            => (float) ($order->shipping_cost ?? 0),
                        'raw_response'    => $data,
                    ];
                }
            }

            Log::error('AramexKsa createShipment failed', ['status' => $response->status(), 'body' => $response->body()]);
            return ['success' => false, 'error' => 'فشل إنشاء شحنة أرامكس السعودية.'];
        } catch (\Throwable $e) {
            Log::error('AramexKsa exception: ' . $e->getMessage());
            return ['success' => false, 'error' => 'تعذر الاتصال بأرامكس السعودية: ' . $e->getMessage()];
        }
    }

    public function trackShipment(string $trackingNumber, ShippingGateway $gateway): array
    {
        $creds = is_array($gateway->credentials) ? $gateway->credentials : [];
        $userName = (string) ($creds['user_name'] ?? $creds['account_email'] ?? '');
        $password = (string) ($creds['password'] ?? $creds['api_key'] ?? '');

        if ($this->isSandboxMode($gateway) && (str_starts_with($trackingNumber, 'ARXSA') || $this->isPlaceholderCreds($userName, $password))) {
            return [
                'success'         => true,
                'tracking_number' => $trackingNumber,
                'status'          => 'in_transit',
                'status_label'    => 'جاري التوصيل عبر أرامكس السعودية (تجريبي)',
                'mode'            => 'sandbox',
            ];
        }

        try {
            $response = Http::acceptJson()->timeout(15)->post(
                $this->getBaseUrl($gateway) . '/Tracking/Service_1_0.svc/json/TrackShipments',
                [
                    'ClientInfo' => [
                        'UserName'           => $userName,
                        'Password'           => $password,
                        'Version'            => 'v1.0',
                        'AccountNumber'      => (string) ($creds['account_number'] ?? ''),
                        'AccountPin'         => (string) ($creds['account_pin'] ?? ''),
                        'AccountEntity'      => (string) ($creds['account_entity'] ?? 'RUH'),
                        'AccountCountryCode' => (string) ($creds['account_country_code'] ?? 'SA'),
                    ],
                    'Shipments' => [$trackingNumber],
                ]
            );

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'success'         => true,
                    'tracking_number' => $trackingNumber,
                    'status'          => (string) ($data['TrackingResults'][0]['Value'][0]['UpdateDescription'] ?? 'in_transit'),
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
        $userName = (string) ($creds['user_name'] ?? $creds['account_email'] ?? '');
        $password = (string) ($creds['password'] ?? $creds['api_key'] ?? '');

        if ($this->isSandboxMode($gateway) && $this->isPlaceholderCreds($userName, $password)) {
            return true;
        }

        try {
            $response = Http::acceptJson()->timeout(15)->post(
                $this->getBaseUrl($gateway) . '/Shipping/Service_1_0.svc/json/CancelPickup',
                [
                    'ClientInfo' => [
                        'UserName'           => $userName,
                        'Password'           => $password,
                        'Version'            => 'v1.0',
                        'AccountNumber'      => (string) ($creds['account_number'] ?? ''),
                        'AccountPin'         => (string) ($creds['account_pin'] ?? ''),
                        'AccountEntity'      => (string) ($creds['account_entity'] ?? 'RUH'),
                        'AccountCountryCode' => (string) ($creds['account_country_code'] ?? 'SA'),
                    ],
                    'PickupGUID' => $trackingNumber,
                ]
            );

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('AramexKsa cancelShipment failed: ' . $e->getMessage());
            return false;
        }
    }

    public function getAirwayBillUrl(string $trackingNumber, ShippingGateway $gateway): string
    {
        return "https://www.aramex.com/sa/ar/track/results?mode=0&ShipmentNumber={$trackingNumber}";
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

    protected function isPlaceholderCreds(?string $userName, ?string $password): bool
    {
        return empty($userName) || empty($password) || str_contains($userName, 'ordersaif.com') || str_contains($password, 'ordersaif');
    }
}
