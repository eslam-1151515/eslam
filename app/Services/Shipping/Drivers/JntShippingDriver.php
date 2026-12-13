<?php

namespace App\Services\Shipping\Drivers;

use App\Contracts\ShippingProviderInterface;
use App\Models\Order;
use App\Models\ShippingGateway;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class JntShippingDriver implements ShippingProviderInterface
{
    /**
     * Create shipment order with J&T Express Egypt Open Platform (open.jtjms-eg.com)
     */
    public function createShipment(Order $order, ShippingGateway $gateway, array $options = []): array
    {
        $creds = $gateway->credentials ?? [];
        $apiAccount = $creds['api_account'] ?? $creds['api_key'] ?? $creds['api_password'] ?? null;
        $privateKey = $creds['private_key'] ?? null;
        $customerCode = $creds['customer_code'] ?? 'TEST';
        $isSandbox = (bool) ($creds['is_sandbox'] ?? false);

        if (empty($apiAccount) || empty($privateKey)) {
            return [
                'success' => false,
                'error'   => 'بيانات الربط لشركة J&T Express غير مكتملة (apiAccount / privateKey مطلوبين).',
            ];
        }

        $baseUrl = $isSandbox 
            ? 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api' 
            : 'https://openapi.jtjms-eg.com/webopenplatformapi/api';

        $url = "{$baseUrl}/order/addOrder";

        // Determine Store/Sender information dynamically from merchant settings
        $tenantId = $order->tenant_id;
        $tenant = $order->tenant ?? \App\Models\Tenant::find($tenantId);

        // 1. Sender Name from merchant settings ('store_name') or tenant name
        $senderName = \App\Models\Setting::get('store_name', null, $tenantId)
            ?: ($tenant?->name ?: 'متجر');

        // 2. Sender Phone from merchant settings ('phone' - رقم الهاتف للاتصال)
        $senderPhoneRaw = \App\Models\Setting::get('phone', null, $tenantId);
        if (empty($senderPhoneRaw)) {
            $senderPhoneRaw = \App\Models\Setting::get('whatsapp', null, $tenantId) ?: ($tenant?->phone ?: '01033398191');
        }
        $senderPhone = preg_replace('/[\s\+\-]/', '', (string) $senderPhoneRaw);
        if (str_starts_with($senderPhone, '201')) {
            $senderPhone = '0' . substr($senderPhone, 2);
        }

        // 3. Sender Address from merchant settings ('address')
        $rawSenderAddress = \App\Models\Setting::get('address', null, $tenantId);
        if (empty($rawSenderAddress)) {
            $rawSenderAddress = 'شركه ال سيف، ش معتصم، طلخا، الدقهلية';
        }

        $senderProv = 'الدقهلية';
        $egGovs = ['القاهرة', 'الجيزة', 'الإسكندرية', 'الدقهلية', 'البحيرة', 'الشرقية', 'الغربية', 'المنوفية', 'القليوبية', 'كفر الشيخ', 'دمياط', 'بورسعيد', 'الإسماعيلية', 'السويس', 'شمال سيناء', 'جنوب سيناء', 'بني سويف', 'المنيا', 'أسيوط', 'سوهاج', 'قنا', 'الأقصر', 'أسوان', 'البحر الأحمر', 'الوادي الجديد', 'مطروح', 'الفيوم'];
        foreach ($egGovs as $gov) {
            if (str_contains($rawSenderAddress, $gov)) {
                $senderProv = $gov;
                break;
            }
        }

        $parts = preg_split('/[\/،,\-]+/u', $rawSenderAddress);
        $cleanParts = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array($p, $cleanParts)) {
                $cleanParts[] = $p;
            }
        }

        $senderCity = 'طلخا';
        foreach ($cleanParts as $cp) {
            if ($cp !== $senderProv && (str_contains($cp, 'طلخا') || str_contains($cp, 'منصورة') || str_contains($cp, 'مدينة'))) {
                $senderCity = trim(str_replace('مدينة', '', $cp)) ?: 'طلخا';
                break;
            }
        }

        $streetParts = array_filter($cleanParts, function($cp) use ($senderProv, $senderCity) {
            return !str_contains($cp, $senderProv) && !str_contains($cp, $senderCity);
        });
        $senderStreet = !empty($streetParts) ? implode(' - ', $streetParts) : ($cleanParts[0] ?? 'شارع معتصم');


        // Clean and format recipient details
        $receiverPhone = preg_replace('/[\s\+\-]/', '', $order->customer_phone);
        if (str_starts_with($receiverPhone, '201')) {
            $receiverPhone = '0' . substr($receiverPhone, 2);
        }

        // governorate might be a string column or an object relation
        $receiverProv = 'القاهرة';
        if ($order->governorate) {
            if (is_string($order->governorate)) {
                $receiverProv = $order->governorate;
            } elseif (is_object($order->governorate) && isset($order->governorate->name)) {
                $receiverProv = $order->governorate->name;
            }
        }
        $receiverAddress = $order->customer_address ?: ($order->shipping_address ?: $receiverProv);
        $receiverCity = $receiverProv;

        // Build items array - items is a JSON column (array), not an Eloquent relation
        $items = [];
        $orderItems = is_string($order->items) ? json_decode($order->items, true) : (array)($order->items ?? []);
        if (!empty($orderItems)) {
            foreach ($orderItems as $item) {
                $items[] = [
                    'itemName'  => $item['name'] ?? ($item['product_name'] ?? 'منتج'),
                    'number'    => (int) ($item['quantity'] ?? 1),
                    'itemValue' => (float) ($item['price'] ?? $order->total),
                    'itemType'  => 'ITN1',
                ];
            }
        } else {
            $items[] = [
                'itemName'  => "طلب رقم #{$order->reference_number}",
                'number'    => 1,
                'itemValue' => (float) $order->total,
                'itemType'  => 'ITN1',
            ];
        }

        $txlogisticId = "ORD_{$order->id}_{$order->reference_number}";

        $password = $creds['password'] ?? $creds['customer_password'] ?? 'nZ1wCm@1';
        $pwd = strtoupper(md5($password . 'jadada236t2'));
        $bodyDigest = base64_encode(md5($customerCode . $pwd . $privateKey, true));

        // Build rich remark: payment status + product options/specs + real customer notes (excluding WhatsApp logs)
        $remarkParts = [];
        if ($order->isPaidOnline()) {
            $remarkParts[] = 'مدفوع إلكترونياً (لا يُحصّل مبلغ عند التسليم)';
        }
        if (!empty($orderItems)) {
            $itemSpecs = [];
            foreach ($orderItems as $item) {
                $specs = [];
                if (!empty($item['options']) && is_array($item['options'])) {
                    foreach ($item['options'] as $optKey => $optVal) {
                        if (!empty($optVal)) {
                            $specs[] = "{$optKey}: {$optVal}";
                        }
                    }
                }
                if (!empty($item['selectedColor'])) {
                    $specs[] = "اللون: {$item['selectedColor']}";
                }
                if (!empty($item['selectedSize'])) {
                    $specs[] = "المقاس: {$item['selectedSize']}";
                }

                if (!empty($specs)) {
                    $specsStr = implode(' | ', $specs);
                    $itemName = $item['name'] ?? ($item['product_name'] ?? '');
                    if (count($orderItems) > 1 && $itemName) {
                        $itemSpecs[] = "{$itemName} ({$specsStr})";
                    } else {
                        $itemSpecs[] = $specsStr;
                    }
                }
            }
            if (!empty($itemSpecs)) {
                $remarkParts[] = implode(' - ', $itemSpecs);
            }
        }

        if (!empty($order->notes)) {
            $cleanNotes = [];
            $lines = explode("\n", (string) $order->notes);
            foreach ($lines as $line) {
                $lineTrim = trim($line);
                if ($lineTrim === '') continue;
                if (preg_match('/\[واتساب\]|\[whatsapp\]|بواسطة الواتس/ui', $lineTrim)) {
                    continue;
                }
                $cleanNotes[] = $lineTrim;
            }
            if (!empty($cleanNotes)) {
                $remarkParts[] = "ملاحظات: " . implode(' - ', $cleanNotes);
            }
        }

        $remark = !empty($remarkParts) ? implode(" | ", $remarkParts) : '';

        $payload = [
            'customerCode'  => $customerCode,
            'digest'        => $bodyDigest,
            'serviceType'   => '01',
            'orderType'     => '2',
            'deliveryType'  => '04',
            'operateType'   => '1',
            'txlogisticId'  => $txlogisticId,
            'goodsType'     => 'ITN1',
            'expressType'   => 'EZ',
            'payType'       => 'PP_PM',
            'priceCurrency' => 'EGP',
            'totalQuantity' => 1,
            'weight'        => 1.0,
            'itemsValue'    => $order->getCodDueAmount(),
            'remark'        => $remark,
            'sender'        => [
                'name'        => $senderName,
                'mobile'      => $senderPhone,
                'phone'       => '',
                'countryCode' => 'EGY',
                'prov'        => $senderProv,
                'city'        => $senderCity,
                'area'        => $senderCity,
                'street'      => $senderStreet,
                'address'     => $senderStreet,
            ],
            'receiver'      => [
                'name'        => $order->customer_name,
                'mobile'      => $receiverPhone,
                'phone'       => $receiverPhone,
                'countryCode' => 'EGY',
                'prov'        => $receiverProv,
                'city'        => $receiverCity,
                'area'        => $receiverCity,
                'street'      => $receiverAddress,
                'address'     => $receiverAddress,
            ],
            'items'         => $items,
        ];

        $bizContent = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $timestamp = (string) round(microtime(true) * 1000);
        $headerDigest = base64_encode(md5($bizContent . $privateKey, true));

        try {
            $response = Http::asForm()
                ->withHeaders([
                    'apiAccount'   => $apiAccount,
                    'digest'       => $headerDigest,
                    'timestamp'    => $timestamp,
                    'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
                ])
                ->timeout(20)
                ->post($url, [
                    'bizContent' => $bizContent,
                ]);

            $resData = $response->json();

            if ($response->successful() && (
                ($resData['code'] ?? '') === '1' ||
                ($resData['succ'] ?? false) === true ||
                !empty($resData['data']['billCode'])
            )) {
                $dataNode = $resData['data'] ?? [];
                $trackingNumber = $dataNode['billCode'] ?? ($dataNode['txlogisticId'] ?? $txlogisticId);
                $sortingCode = $dataNode['sortingCode'] ?? ($dataNode['filterResult'] ?? '');

                return [
                    'success'         => true,
                    'tracking_number' => $trackingNumber,
                    'airway_bill_url' => "https://www.jtjms-eg.com/track?bills={$trackingNumber}",
                    'status'          => 'created',
                    'cost'            => (float) ($order->shipping_cost ?? 60.0),
                    'sorting_code'    => $sortingCode,
                    'raw_response'    => $resData,
                ];
            }

            $errorMsg = $resData['msg'] ?? ($resData['message'] ?? 'فشل إنشاء الشحنة مع J&T Express');
            Log::warning("J&T Express Shipment Creation Error for Order #{$order->id}: " . json_encode($resData, JSON_UNESCAPED_UNICODE));

            return [
                'success' => false,
                'error'   => "خطأ من J&T Express: {$errorMsg}",
                'raw'     => $resData,
            ];
        } catch (\Throwable $e) {
            Log::error("J&T Express Shipment Exception for Order #{$order->id}: " . $e->getMessage());
            return [
                'success' => false,
                'error'   => "حدث خطأ أثناء الاتصال بسيرفر J&T Express: " . $e->getMessage(),
            ];
        }
    }

    /**
     * Track shipment status from J&T Express Open Platform
     */
    public function trackShipment(string $trackingNumber, ShippingGateway $gateway): array
    {
        $results = $this->trackBatch([$trackingNumber], $gateway);

        if (isset($results[$trackingNumber])) {
            return $results[$trackingNumber];
        }

        return [
            'tracking_number' => $trackingNumber,
            'status'          => 'in_transit',
            'events'          => [],
        ];
    }

    /**
     * Track multiple shipments at once using J&T Express /logistics/trace (supports comma-separated billCodes).
     *
     * @param  array<int, string>  $trackingNumbers
     * @return array<string, array{tracking_number: string, status: string, events: array, raw?: array}>
     */
    public function trackBatch(array $trackingNumbers, ShippingGateway $gateway): array
    {
        $trackingNumbers = array_values(array_unique(array_filter(array_map('trim', $trackingNumbers))));
        if (empty($trackingNumbers)) {
            return [];
        }

        $creds = $gateway->credentials ?? [];
        $apiAccount = $creds['api_account'] ?? $creds['api_key'] ?? null;
        $privateKey = $creds['private_key'] ?? null;
        $customerCode = $creds['customer_code'] ?? 'TEST';
        $isSandbox = (bool) ($creds['is_sandbox'] ?? false);

        if (empty($apiAccount) || empty($privateKey)) {
            return [];
        }

        $baseUrl = $isSandbox
            ? 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api'
            : 'https://openapi.jtjms-eg.com/webopenplatformapi/api';

        $url = "{$baseUrl}/logistics/trace";
        $results = [];

        foreach (array_chunk($trackingNumbers, 25) as $chunk) {
            $payload = [
                'customerCode' => $customerCode,
                'billCodes'    => implode(',', $chunk),
            ];

            $bizContent = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $timestamp = (string) round(microtime(true) * 1000);
            $digest = base64_encode(md5($bizContent . $privateKey, true));

            try {
                $response = Http::asForm()
                    ->withHeaders([
                        'apiAccount'   => $apiAccount,
                        'digest'       => $digest,
                        'timestamp'    => $timestamp,
                        'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
                    ])
                    ->timeout(15)
                    ->post($url, [
                        'bizContent' => $bizContent,
                    ]);

                $resData = $response->json();

                if (!$response->successful() || !is_array($resData)) {
                    Log::warning('J&T Express trace HTTP failure', [
                        'status' => $response->status(),
                        'bills'  => $chunk,
                    ]);
                    continue;
                }

                $dataNode = $resData['data'] ?? null;
                if (!is_array($dataNode)) {
                    continue;
                }

                // J&T may return a list of objects or a single associative object
                $billNodes = array_is_list($dataNode) ? $dataNode : [$dataNode];

                foreach ($billNodes as $billNode) {
                    if (!is_array($billNode)) {
                        continue;
                    }

                    $billCode = (string) ($billNode['billCode'] ?? $billNode['waybillNo'] ?? ($chunk[0] ?? ''));
                    if ($billCode === '') {
                        continue;
                    }

                    $details = is_array($billNode['details'] ?? null) ? $billNode['details'] : [];
                    $sortedDetails = static::sortDetailsNewestFirst($details);

                    $events = [];
                    foreach ($sortedDetails as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $scanType = (string) ($item['scanType'] ?? $item['scanTypeCode'] ?? 'UPDATE');
                        $scanTypeCode = $item['scanTypeCode'] ?? null;
                        $desc = (string) ($item['desc'] ?? $item['remark'] ?? '');
                        $events[] = [
                            'status'      => static::mapScanToStatus($scanType, $desc, $scanTypeCode),
                            'raw_status'  => $scanType,
                            'time'        => $item['scanTime'] ?? now()->toIso8601String(),
                            'description' => $desc,
                            'location'    => $item['scandata'] ?? ($item['scanNetworkName'] ?? ($item['city'] ?? '')),
                        ];
                    }

                    $results[$billCode] = [
                        'tracking_number' => $billCode,
                        'status'          => static::resolveStatusFromTrace($billNode, $sortedDetails),
                        'events'          => $events,
                        'raw'             => $billNode,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('J&T Express trace exception: ' . $e->getMessage(), [
                    'bills' => $chunk,
                ]);
            }
        }

        return $results;
    }

    /**
     * Sort J&T trace details newest-first by scanTime while keeping original order on ties.
     */
    public static function sortDetailsNewestFirst(array $details): array
    {
        if (count($details) <= 1) {
            return array_values($details);
        }

        $indexed = [];
        foreach (array_values($details) as $idx => $item) {
            $ts = 0;
            if (is_array($item) && !empty($item['scanTime'])) {
                $parsed = strtotime((string) $item['scanTime']);
                if ($parsed !== false) {
                    $ts = $parsed;
                }
            }
            $indexed[] = ['idx' => $idx, 'ts' => $ts, 'item' => $item];
        }

        usort($indexed, function ($a, $b) {
            if ($a['ts'] !== $b['ts']) {
                return $b['ts'] <=> $a['ts'];
            }
            return $a['idx'] <=> $b['idx'];
        });

        return array_map(fn ($row) => $row['item'], $indexed);
    }

    /**
     * Resolve normalized shipment status from a J&T trace node.
     */
    public static function resolveStatusFromTrace(array $traceNode, ?array $sortedDetails = null): string
    {
        $details = $sortedDetails ?? static::sortDetailsNewestFirst(
            is_array($traceNode['details'] ?? null) ? $traceNode['details'] : []
        );

        if (!empty($details) && is_array($details[0])) {
            $latest = $details[0];
            $scanType = (string) ($latest['scanType'] ?? $latest['scanTypeCode'] ?? $latest['status'] ?? '');
            $scanTypeCode = $latest['scanTypeCode'] ?? null;
            $desc = (string) ($latest['desc'] ?? $latest['remark'] ?? '');
            return static::mapScanToStatus($scanType, $desc, $scanTypeCode);
        }

        $fallbackStatus = (string) ($traceNode['transitStatus'] ?? $traceNode['status'] ?? $traceNode['orderStatus'] ?? '');
        if ($fallbackStatus !== '') {
            return static::mapScanToStatus($fallbackStatus, '');
        }

        return 'in_transit';
    }

    /**
     * Map J&T scanType / scanTypeCode / description to normalized OrderSaif shipment status:
     * created | picked_up | in_transit | delivered | returned | cancelled
     */
    public static function mapScanToStatus(?string $scanType, ?string $description = '', int|string|null $scanTypeCode = null): string
    {
        if ($scanTypeCode !== null && $scanTypeCode !== '') {
            $codeInt = is_numeric($scanTypeCode) ? (int) $scanTypeCode : null;
            if ($codeInt === 100) {
                return 'delivered';
            }
            if (in_array($codeInt, [111, 172], true)) {
                return 'returned';
            }
            if ($codeInt === 10) {
                return 'picked_up';
            }
            if (in_array($codeInt, [50, 92, 94, 110, 120], true)) {
                return 'in_transit';
            }
        }

        $scan = mb_strtolower(trim((string) $scanType));
        $desc = mb_strtolower(trim((string) $description));

        $returnNeedles = [
            'return', 'returned', 'return sign', 'return_sign', 'rts',
            '退回', '退件', '退签', '退回签收', '退件扫描',
            'مرتجع', 'تم الإرجاع', 'إرجاع', 'ارتجاع',
        ];
        $cancelNeedles = [
            'cancel', 'cancelled', 'canceled', 'void',
            '取消', '订单取消',
            'ملغي', 'إلغاء', 'الغاء',
        ];
        $abnormalNeedles = [
            'abnormal', 'left over', 'detention', 'fail to receive',
            'not delivered', 'undelivered', 'delivery failed', 'failed delivery',
            'unsuccessful', 'reschedule', 'refused', 'unreachable',
            '问题件', '疑难件', '留仓', '派件失败', '未妥投',
            'لم يتم التسليم', 'تعذر التسليم', 'فشل التوصيل', 'فشل التسليم', 'رفض الاستلام', 'تأجيل', 'لا يرد',
        ];
        $deliveredNeedles = [
            'signing scan', 'delivered', 'completed the delivery', 'pod', 'sign', 'signed',
            '快件签收', '签收', '客户签收', '本人签收',
            'تم التسليم', 'تم التوصيل', 'تم التوقيع', 'تسليم العميل', 'سلم للعميل',
        ];
        $pickupNeedles = [
            'pickup scan', 'pick up', 'pickup', 'picked up', 'picked_up', 'collect',
            '揽收', '快件揽收',
            'تم الاستلام من المرسل', 'تم استلام الشحنة',
        ];

        // 1. Evaluate explicit scanType first so boilerplate text in desc (like "If there is any problem or complaint") never overrides it
        if ($scan !== '') {
            foreach ($returnNeedles as $needle) {
                if (str_contains($scan, $needle)) return 'returned';
            }
            foreach ($cancelNeedles as $needle) {
                if (str_contains($scan, $needle)) return 'cancelled';
            }
            foreach ($abnormalNeedles as $needle) {
                if (str_contains($scan, $needle)) return 'in_transit';
            }
            foreach ($deliveredNeedles as $needle) {
                if (str_contains($scan, $needle)) return 'delivered';
            }
            foreach ($pickupNeedles as $needle) {
                if (str_contains($scan, $needle)) return 'picked_up';
            }
        }

        // 2. Fallback to description matching when scanType is generic or absent
        if ($desc !== '') {
            foreach ($returnNeedles as $needle) {
                if (str_contains($desc, $needle)) return 'returned';
            }
            foreach ($cancelNeedles as $needle) {
                if (str_contains($desc, $needle)) return 'cancelled';
            }
            foreach ($abnormalNeedles as $needle) {
                if (str_contains($desc, $needle)) return 'in_transit';
            }
            foreach ($deliveredNeedles as $needle) {
                if (str_contains($desc, $needle)) return 'delivered';
            }
            foreach ($pickupNeedles as $needle) {
                if (str_contains($desc, $needle)) return 'picked_up';
            }
        }

        return 'in_transit';
    }

    /**
     * Verify J&T Open Platform webhook digest header: base64(md5(bizContent + privateKey, true))
     */
    public static function verifyWebhookDigest(string $rawBizContent, string $digestHeader, string $privateKey): bool
    {
        if ($digestHeader === '' || $privateKey === '') {
            return false;
        }

        $expected = base64_encode(md5($rawBizContent . $privateKey, true));
        return hash_equals($expected, trim($digestHeader));
    }

    /**
     * Cancel shipment on J&T Express
     */
    public function cancelShipment(string $trackingNumber, ShippingGateway $gateway): bool
    {
        $creds = $gateway->credentials ?? [];
        $apiAccount = $creds['api_account'] ?? null;
        $privateKey = $creds['private_key'] ?? null;
        $customerCode = $creds['customer_code'] ?? 'TEST';
        $isSandbox = (bool) ($creds['is_sandbox'] ?? false);

        if (empty($apiAccount) || empty($privateKey)) {
            return false;
        }

        $baseUrl = $isSandbox 
            ? 'https://demoopenapi.jtjms-eg.com/webopenplatformapi/api' 
            : 'https://openapi.jtjms-eg.com/webopenplatformapi/api';

        $url = "{$baseUrl}/order/cancelOrder";

        $password = $creds['password'] ?? $creds['customer_password'] ?? 'nZ1wCm@1';
        $pwd = strtoupper(md5($password . 'jadada236t2'));
        $bodyDigest = base64_encode(md5($customerCode . $pwd . $privateKey, true));

        $txlogisticId = '';
        $shipment = \App\Models\Shipment::where('tracking_number', $trackingNumber)->first();
        if ($shipment && $shipment->order) {
            $txlogisticId = "ORD_{$shipment->order->id}_{$shipment->order->reference_number}";
        }

        $payload = [
            'customerCode' => $customerCode,
            'digest'       => $bodyDigest,
            'orderType'    => 1,
            'txlogisticId' => $txlogisticId,
            'billCode'     => $trackingNumber,
            'reason'       => 'Cancelled by merchant in OrderSaif',
        ];

        $bizContent = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $timestamp = (string) round(microtime(true) * 1000);
        $headerDigest = base64_encode(md5($bizContent . $privateKey, true));

        try {
            $response = Http::asForm()
                ->withHeaders([
                    'apiAccount'   => $apiAccount,
                    'digest'       => $headerDigest,
                    'timestamp'    => $timestamp,
                    'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
                ])
                ->timeout(15)
                ->post($url, [
                    'bizContent' => $bizContent,
                ]);

            $resData = $response->json();
            return (($resData['code'] ?? '') === '1' || ($resData['succ'] ?? false) === true);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
