<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingProviderInterface;
use App\Services\Shipping\Drivers\BostaShippingDriver;
use App\Services\Shipping\Drivers\JntShippingDriver;
use App\Services\Shipping\Drivers\AramexShippingDriver;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShippingGateway;
use App\Models\User;
use App\Services\CustomerNotificationService;
use App\Services\WebhookSender;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class ShippingManager
{
    /**
     * Get instance of driver by provider name.
     */
    public function driver(string $provider): ShippingProviderInterface
    {
        return match ($provider) {
            'bosta' => new BostaShippingDriver(),
            'jnt' => new JntShippingDriver(),
            'aramex' => new AramexShippingDriver(),
            default => throw new InvalidArgumentException("Unsupported shipping provider: {$provider}"),
        };
    }

    /**
     * Create shipment for order using specified provider gateway.
     */
    public function createShipment(Order $order, string $provider): Shipment
    {
        $tenantId = $order->tenant_id;
        $gateway = ShippingGateway::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('is_active', true)
            ->first();

        $providerTitle = match ($provider) {
            'bosta'  => 'بوسطة (Bosta)',
            'jnt'    => 'J&T Express',
            'aramex' => 'أرامكس (Aramex)',
            default  => $provider,
        };

        if (!$gateway) {
            throw new \RuntimeException("شركة الشحن {$providerTitle} غير مفعلة في متجرك. يرجى تفعيلها أولاً من قائمة شركات الشحن.");
        }

        $creds = $gateway->credentials ?? [];
        $hasKey = !empty($creds['api_key']) || !empty($creds['access_token']) || !empty($creds['password']) || !empty($creds['api_account']) || !empty($creds['private_key']);
        if (!$hasKey) {
            throw new \RuntimeException("لم يتم إدخال بيانات الربط (API Key) لشركة {$providerTitle}. يرجى إدخال البيانات في صفحة شركات الشحن أولاً.");
        }

        $driver = $this->driver($provider);
        $result = $driver->createShipment($order, $gateway);

        if (!$result['success']) {
            throw new \RuntimeException($result['error'] ?? 'فشل إنشاء الشحنة مع شركة الشحن.');
        }

        return Shipment::create([
            'tenant_id' => $tenantId,
            'order_id' => $order->id,
            'provider' => $provider,
            'tracking_number' => $result['tracking_number'],
            'airway_bill_url' => $result['airway_bill_url'],
            'status' => $result['status'] ?? 'created',
            'cost' => $result['cost'] ?? 0.00,
            'raw_response' => $result['raw_response'] ?? [],
        ]);
    }

    /**
     * Cancel an existing shipment with the provider.
     */
    public function cancelShipment(Shipment $shipment): bool
    {
        $tenantId = $shipment->tenant_id;
        $gateway = ShippingGateway::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('provider', $shipment->provider)
            ->where('is_active', true)
            ->first();

        if (!$gateway) {
            return false;
        }

        $driver = $this->driver($shipment->provider);
        $success = $driver->cancelShipment($shipment->tracking_number, $gateway);

        if ($success) {
            $shipment->update(['status' => 'cancelled']);
        }

        return $success;
    }

    /**
     * Sync a single shipment's live status from its shipping provider and update the order.
     *
     * @return array{checked: bool, updated: bool, shipment_status: string, order_status: ?string, tracking: array}
     */
    public function syncShipment(Shipment $shipment): array
    {
        if (empty($shipment->tracking_number)) {
            return [
                'checked'         => false,
                'updated'         => false,
                'shipment_status' => $shipment->status ?? 'created',
                'order_status'    => null,
                'tracking'        => [],
            ];
        }

        $gateway = ShippingGateway::withoutGlobalScopes()
            ->where('tenant_id', $shipment->tenant_id)
            ->where('provider', $shipment->provider)
            ->where('is_active', true)
            ->first();

        if (!$gateway) {
            return [
                'checked'         => false,
                'updated'         => false,
                'shipment_status' => $shipment->status ?? 'created',
                'order_status'    => null,
                'tracking'        => [],
            ];
        }

        $driver = $this->driver($shipment->provider);
        $tracking = $driver->trackShipment($shipment->tracking_number, $gateway);

        $rawStatus = (string) ($tracking['status'] ?? ($tracking['state']['value'] ?? ''));
        $normalized = $this->normalizeProviderStatus($rawStatus);

        $applied = $this->applyShipmentStatus($shipment, $normalized, $tracking);

        return [
            'checked'         => true,
            'updated'         => $applied['shipment_updated'] || $applied['order_updated'],
            'shipment_status' => $applied['shipment_status'],
            'order_status'    => $applied['order_status'],
            'tracking'        => $tracking,
        ];
    }

    /**
     * Sync all active shipments (optionally scoped to a tenant/provider).
     * Uses batch tracking for J&T Express to minimize HTTP calls.
     *
     * @return array{checked: int, updated: int, delivered: int}
     */
    public function syncActiveShipments(?int $tenantId = null, ?string $provider = null, int $limit = 200, int $days = 45): array
    {
        $query = Shipment::withoutGlobalScopes()
            ->whereNotNull('tracking_number')
            ->where('tracking_number', '!=', '')
            ->whereIn('status', ['created', 'picked_up', 'in_transit'])
            ->where('created_at', '>=', now()->subDays($days))
            ->orderBy('updated_at', 'asc');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        if ($provider !== null) {
            $query->where('provider', $provider);
        }

        $shipments = $query->limit($limit)->get();

        $summary = [
            'checked'   => 0,
            'updated'   => 0,
            'delivered' => 0,
        ];

        if ($shipments->isEmpty()) {
            return $summary;
        }

        $ordersById = Order::withoutGlobalScopes()
            ->whereIn('id', $shipments->pluck('order_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        // Group shipments by tenant_id + provider so each gateway is loaded once
        $groups = $shipments->groupBy(fn (Shipment $s) => $s->tenant_id . '|' . $s->provider);

        foreach ($groups as $groupShipments) {
            /** @var Shipment $first */
            $first = $groupShipments->first();
            $gateway = ShippingGateway::withoutGlobalScopes()
                ->where('tenant_id', $first->tenant_id)
                ->where('provider', $first->provider)
                ->where('is_active', true)
                ->first();

            if (!$gateway) {
                continue;
            }

            // Filter out shipments whose linked order is already in a terminal state
            $activeGroup = $groupShipments->filter(function (Shipment $s) use ($ordersById) {
                $order = $ordersById->get($s->order_id);
                return $order && !in_array($order->status, ['delivered', 'cancelled', 'fake'], true);
            });

            if ($activeGroup->isEmpty()) {
                continue;
            }

            if ($first->provider === 'jnt') {
                /** @var JntShippingDriver $jntDriver */
                $jntDriver = $this->driver('jnt');
                $trackingNumbers = $activeGroup->pluck('tracking_number')->all();
                $batchResults = $jntDriver->trackBatch($trackingNumbers, $gateway);

                foreach ($activeGroup as $shipment) {
                    $summary['checked']++;
                    $tracking = $batchResults[$shipment->tracking_number] ?? null;
                    if (!$tracking) {
                        continue;
                    }

                    $normalized = $this->normalizeProviderStatus((string) ($tracking['status'] ?? 'in_transit'));
                    $applied = $this->applyShipmentStatus($shipment, $normalized, $tracking, $ordersById->get($shipment->order_id));

                    if ($applied['shipment_updated'] || $applied['order_updated']) {
                        $summary['updated']++;
                        if ($applied['order_status'] === 'delivered') {
                            $summary['delivered']++;
                        }
                    }
                }
            } else {
                $driver = $this->driver($first->provider);
                foreach ($activeGroup as $shipment) {
                    $summary['checked']++;
                    try {
                        $tracking = $driver->trackShipment($shipment->tracking_number, $gateway);
                        $rawStatus = (string) ($tracking['status'] ?? ($tracking['state']['value'] ?? 'in_transit'));
                        $normalized = $this->normalizeProviderStatus($rawStatus);
                        $applied = $this->applyShipmentStatus($shipment, $normalized, $tracking, $ordersById->get($shipment->order_id));

                        if ($applied['shipment_updated'] || $applied['order_updated']) {
                            $summary['updated']++;
                            if ($applied['order_status'] === 'delivered') {
                                $summary['delivered']++;
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Shipment sync failed for #{$shipment->id}: " . $e->getMessage());
                    }
                }
            }
        }

        return $summary;
    }

    /**
     * Apply a normalized shipment status to both Shipment and Order models safely.
     *
     * @return array{shipment_updated: bool, order_updated: bool, shipment_status: string, order_status: ?string}
     */
    public function applyShipmentStatus(
        Shipment $shipment,
        string $newShipmentStatus,
        array $trackingData = [],
        ?Order $order = null
    ): array {
        $newShipmentStatus = $this->normalizeProviderStatus($newShipmentStatus);
        $currentShipmentStatus = (string) ($shipment->status ?? 'created');

        // Prevent downgrading a terminal shipment back to in_transit/picked_up/created
        $isCurrentTerminal = in_array($currentShipmentStatus, ['delivered', 'cancelled', 'returned'], true);
        $isIncomingTerminal = in_array($newShipmentStatus, ['delivered', 'cancelled', 'returned'], true);

        $effectiveShipmentStatus = ($isCurrentTerminal && !$isIncomingTerminal)
            ? $currentShipmentStatus
            : $newShipmentStatus;

        // Don't overwrite 'created' with 'in_transit' if there are zero actual scan events
        if (
            $currentShipmentStatus === 'created'
            && $effectiveShipmentStatus === 'in_transit'
            && array_key_exists('events', $trackingData)
            && empty($trackingData['events'])
        ) {
            $effectiveShipmentStatus = 'created';
        }

        $shipmentUpdated = false;
        $rawResponse = is_array($shipment->raw_response) ? $shipment->raw_response : [];

        $shipmentDirty = ($effectiveShipmentStatus !== $currentShipmentStatus);
        if (!empty($trackingData)) {
            $rawResponse['latest_tracking'] = [
                'status'    => $effectiveShipmentStatus,
                'events'    => array_slice($trackingData['events'] ?? [], 0, 20),
                'synced_at' => now()->toIso8601String(),
            ];
            $shipmentDirty = true;
        }

        if ($shipmentDirty) {
            $shipment->update([
                'status'       => $effectiveShipmentStatus,
                'raw_response' => $rawResponse,
            ]);
            $shipmentUpdated = ($effectiveShipmentStatus !== $currentShipmentStatus);
        }

        $order = $order ?? Order::withoutGlobalScopes()->find($shipment->order_id);
        $orderUpdated = false;
        $finalOrderStatus = $order?->status;

        if ($order) {
            $oldOrderStatus = $order->status;
            $targetOrderStatus = null;

            if ($effectiveShipmentStatus === 'delivered' && $oldOrderStatus !== 'delivered') {
                $targetOrderStatus = 'delivered';
            } elseif (
                in_array($effectiveShipmentStatus, ['cancelled', 'returned'], true)
                && !in_array($oldOrderStatus, ['delivered', 'cancelled', 'fake'], true)
            ) {
                $targetOrderStatus = 'cancelled';
            } elseif (
                in_array($effectiveShipmentStatus, ['picked_up', 'in_transit'], true)
                && in_array($oldOrderStatus, ['pending', 'processing', 'confirmed'], true)
            ) {
                $targetOrderStatus = 'shipped';
            }

            if ($targetOrderStatus !== null && $targetOrderStatus !== $oldOrderStatus) {
                $orderUpdate = ['status' => $targetOrderStatus];

                if ($effectiveShipmentStatus === 'returned') {
                    $returnNote = "[شركة الشحن] تم إرجاع الشحنة من {$shipment->provider} ({$shipment->tracking_number})";
                    if (!str_contains((string) $order->notes, $returnNote)) {
                        $orderUpdate['notes'] = trim(($order->notes ? $order->notes . "\n" : '') . $returnNote);
                    }
                }

                $order->update($orderUpdate);
                $orderUpdated = true;
                $finalOrderStatus = $targetOrderStatus;

                // Fire tenant outbound webhooks (order.updated / order.delivered)
                try {
                    $payload = $order->fresh()->toArray();
                    WebhookSender::trigger('order.updated', $payload, $order->tenant_id);
                    if ($targetOrderStatus === 'delivered') {
                        WebhookSender::trigger('order.delivered', $payload, $order->tenant_id);
                    }
                } catch (\Throwable $e) {
                    Log::warning("Outbound webhook failed after shipment sync for Order #{$order->id}: " . $e->getMessage());
                }

                // Notify customer if registered
                if ($order->user_id) {
                    try {
                        $customer = User::find($order->user_id);
                        if ($customer) {
                            app(CustomerNotificationService::class)->sendOrderStatusUpdate(
                                $customer,
                                $order,
                                $oldOrderStatus,
                                $targetOrderStatus,
                                [],
                                $order->tenant_id
                            );
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Customer notification failed after shipment sync for Order #{$order->id}: " . $e->getMessage());
                    }
                }
            }
        }

        return [
            'shipment_updated' => $shipmentUpdated,
            'order_updated'    => $orderUpdated,
            'shipment_status'  => $effectiveShipmentStatus,
            'order_status'     => $finalOrderStatus,
        ];
    }

    /**
     * Normalize generic status strings from drivers/providers into canonical shipment statuses.
     */
    protected function normalizeProviderStatus(string $status): string
    {
        $clean = mb_strtolower(trim($status));
        if ($clean === '' || $clean === 'unknown' || $clean === 'error') {
            return 'in_transit';
        }

        if (in_array($clean, ['created', 'picked_up', 'in_transit', 'delivered', 'returned', 'cancelled'], true)) {
            return $clean;
        }

        return JntShippingDriver::mapScanToStatus($status);
    }
}

