<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShippingGateway;
use App\Services\Shipping\Drivers\JntShippingDriver;
use App\Services\Shipping\ShippingManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class JntWebhookController extends Controller
{
    /**
     * Handle incoming J&T Express tracking/trajectory push notifications.
     */
    public function handle(Request $request, ShippingManager $shippingManager): JsonResponse
    {
        $rawBody = $request->getContent();
        $rawBizContent = $request->input('bizContent');
        $digestHeader = (string) ($request->header('digest') ?? $request->input('digest') ?? '');
        $apiAccountHeader = (string) ($request->header('apiAccount') ?? $request->input('apiAccount') ?? '');

        Log::info('J&T Express Webhook received', [
            'has_bizContent' => !empty($rawBizContent),
            'has_digest'     => $digestHeader !== '',
            'apiAccount'     => $apiAccountHeader ?: null,
        ]);

        $nodes = $this->extractTrackingNodes($request, $rawBizContent);

        if (empty($nodes)) {
            Log::warning('J&T Webhook: Empty or unrecognized payload', [
                'body' => mb_substr((string) $rawBody, 0, 1000),
            ]);

            return response()->json([
                'code'   => '1',
                'msg'    => 'success',
                'succ'   => true,
                'status' => 'NO_DATA',
            ], 200);
        }

        $processed = 0;

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $billCode = trim((string) ($node['billCode'] ?? $node['waybillNo'] ?? $node['trackingNumber'] ?? ''));
            $txlogisticId = trim((string) ($node['txlogisticId'] ?? $node['orderNo'] ?? $node['orderCode'] ?? ''));

            $shipment = $this->findShipment($billCode, $txlogisticId);
            if (!$shipment) {
                Log::info('J&T Webhook: Shipment not found', [
                    'billCode'     => $billCode,
                    'txlogisticId' => $txlogisticId,
                ]);
                continue;
            }

            $gateway = ShippingGateway::withoutGlobalScopes()
                ->where('tenant_id', $shipment->tenant_id)
                ->where('provider', 'jnt')
                ->where('is_active', true)
                ->first();

            $privateKey = (string) ($gateway?->credentials['private_key'] ?? '');

            // If J&T sent a digest header and we have the merchant's private key, verify it strictly
            if ($digestHeader !== '' && $privateKey !== '') {
                $signedContent = is_string($rawBizContent) && $rawBizContent !== ''
                    ? $rawBizContent
                    : (string) $rawBody;

                $isValid = JntShippingDriver::verifyWebhookDigest($signedContent, $digestHeader, $privateKey);
                if (!$isValid && is_string($rawBizContent) && $rawBizContent !== '') {
                    // Fallback check against rawBody in case digest was computed over rawBody
                    $isValid = JntShippingDriver::verifyWebhookDigest((string) $rawBody, $digestHeader, $privateKey);
                }

                if (!$isValid) {
                    Log::warning('J&T Webhook: Invalid digest signature', [
                        'shipment_id' => $shipment->id,
                        'billCode'    => $billCode,
                    ]);

                    return response()->json([
                        'code'   => '0',
                        'msg'    => 'Invalid signature',
                        'succ'   => false,
                        'status' => 'INVALID_SIGNATURE',
                    ], 401);
                }
            }

            // If request is verified with digest, apply the pushed scan status directly;
            // otherwise verify authoritatively by querying J&T's /logistics/trace API.
            if ($digestHeader !== '' && $privateKey !== '') {
                $resolvedStatus = $this->resolveStatusFromWebhookNode($node);
                $events = $this->formatWebhookEvents($node);

                $shippingManager->applyShipmentStatus($shipment, $resolvedStatus, [
                    'tracking_number' => $shipment->tracking_number,
                    'status'          => $resolvedStatus,
                    'events'          => $events,
                ]);
            } else {
                $shippingManager->syncShipment($shipment);
            }

            $processed++;
        }

        return response()->json([
            'code'      => '1',
            'msg'       => 'success',
            'succ'      => true,
            'processed' => $processed,
        ], 200);
    }

    /**
     * Normalize incoming J&T webhook payload (bizContent form param, bizData, data, or direct JSON) into tracking nodes.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function extractTrackingNodes(Request $request, mixed $rawBizContent): array
    {
        $decoded = null;

        if (is_string($rawBizContent) && $rawBizContent !== '') {
            $decoded = json_decode($rawBizContent, true);
        } elseif (is_array($rawBizContent)) {
            $decoded = $rawBizContent;
        } else {
            $all = $request->all();
            $decoded = $all['bizData'] ?? $all['data'] ?? $all['responseitems'] ?? $all;
        }

        if (!is_array($decoded) || empty($decoded)) {
            return [];
        }

        if (array_is_list($decoded)) {
            return $decoded;
        }

        if (isset($decoded['data']) && is_array($decoded['data'])) {
            return array_is_list($decoded['data']) ? $decoded['data'] : [$decoded['data']];
        }

        if (isset($decoded['responseitems']) && is_array($decoded['responseitems'])) {
            return array_is_list($decoded['responseitems']) ? $decoded['responseitems'] : [$decoded['responseitems']];
        }

        return [$decoded];
    }

    /**
     * Find J&T Shipment by billCode or txlogisticId / order reference.
     */
    protected function findShipment(string $billCode, string $txlogisticId): ?Shipment
    {
        if ($billCode !== '') {
            $shipment = Shipment::withoutGlobalScopes()
                ->where('tracking_number', $billCode)
                ->where('provider', 'jnt')
                ->latest('id')
                ->first();

            if ($shipment) {
                return $shipment;
            }
        }

        if ($txlogisticId !== '') {
            if (preg_match('/^ORD_(\d+)_/i', $txlogisticId, $matches)) {
                $shipment = Shipment::withoutGlobalScopes()
                    ->where('order_id', (int) $matches[1])
                    ->where('provider', 'jnt')
                    ->latest('id')
                    ->first();

                if ($shipment) {
                    return $shipment;
                }
            }

            $order = Order::withoutGlobalScopes()
                ->where('reference_number', $txlogisticId)
                ->first();

            if ($order) {
                return Shipment::withoutGlobalScopes()
                    ->where('order_id', $order->id)
                    ->where('provider', 'jnt')
                    ->latest('id')
                    ->first();
            }
        }

        return null;
    }

    /**
     * Resolve normalized status from a webhook node (either details array or flat scanType fields).
     */
    protected function resolveStatusFromWebhookNode(array $node): string
    {
        if (!empty($node['details']) && is_array($node['details'])) {
            return JntShippingDriver::resolveStatusFromTrace($node);
        }

        $scanType = (string) ($node['scanType'] ?? $node['scanTypeCode'] ?? $node['transitStatus'] ?? $node['status'] ?? '');
        $scanTypeCode = $node['scanTypeCode'] ?? null;
        $desc = (string) ($node['desc'] ?? $node['remark'] ?? $node['description'] ?? '');

        return JntShippingDriver::mapScanToStatus($scanType, $desc, $scanTypeCode);
    }

    /**
     * Format scan events from webhook node for storing in shipment latest_tracking.
     */
    protected function formatWebhookEvents(array $node): array
    {
        if (!empty($node['details']) && is_array($node['details'])) {
            $sorted = JntShippingDriver::sortDetailsNewestFirst($node['details']);
            return array_map(function ($item) {
                $scanType = (string) ($item['scanType'] ?? $item['scanTypeCode'] ?? 'UPDATE');
                $scanTypeCode = $item['scanTypeCode'] ?? null;
                $desc = (string) ($item['desc'] ?? $item['remark'] ?? '');
                return [
                    'status'      => JntShippingDriver::mapScanToStatus($scanType, $desc, $scanTypeCode),
                    'raw_status'  => $scanType,
                    'time'        => $item['scanTime'] ?? now()->toIso8601String(),
                    'description' => $desc,
                    'location'    => $item['scandata'] ?? ($item['scanNetworkName'] ?? ($item['city'] ?? '')),
                ];
            }, $sorted);
        }

        $scanType = (string) ($node['scanType'] ?? $node['scanTypeCode'] ?? $node['status'] ?? 'UPDATE');
        $scanTypeCode = $node['scanTypeCode'] ?? null;
        $desc = (string) ($node['desc'] ?? $node['remark'] ?? '');

        return [[
            'status'      => JntShippingDriver::mapScanToStatus($scanType, $desc, $scanTypeCode),
            'raw_status'  => $scanType,
            'time'        => $node['scanTime'] ?? now()->toIso8601String(),
            'description' => $desc,
            'location'    => $node['opeOrgName'] ?? ($node['scandata'] ?? ($node['city'] ?? '')),
        ]];
    }
}
