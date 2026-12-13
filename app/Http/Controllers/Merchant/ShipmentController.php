<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Shipping\ShippingManager;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;

class ShipmentController extends Controller
{
    /**
     * Create a shipment for an order using the selected provider.
     */
    public function store(Request $request, Order $order): RedirectResponse
    {
        $request->validate([
            'provider' => ['required', 'string', 'in:bosta,jnt,aramex'],
        ]);

        try {
            $shippingManager = new ShippingManager();
            $shipment = $shippingManager->createShipment($order, $request->provider);

            // Automatically update order status to shipped
            $order->update(['status' => 'shipped']);

            return redirect()->back()->with('success', "تم إنشاء الشحنة بنجاح عبر شركة ({$request->provider}) برقم تتبع: {$shipment->tracking_number} ✓");
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'فشل إنشاء الشحنة: ' . $e->getMessage());
        }
    }

    /**
     * Get live tracking info for a shipment and sync its status to the order.
     */
    public function track(Shipment $shipment): JsonResponse
    {
        $shippingManager = new ShippingManager();
        $result = $shippingManager->syncShipment($shipment);

        return response()->json([
            'tracking_number' => $shipment->tracking_number,
            'status'          => $result['shipment_status'],
            'shipment_status' => $result['shipment_status'],
            'order_status'    => $result['order_status'],
            'updated'         => $result['updated'],
            'events'          => $result['tracking']['events'] ?? [],
        ]);
    }

    /**
     * Sync all active shipments for the current tenant from shipping carriers.
     */
    public function syncAll(Request $request): JsonResponse|RedirectResponse
    {
        $tenantId = session()->get('tenant_id') ?? config('tenant.id');
        if (!$tenantId) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'تعذر تحديد المتجر الحالي.'], 422);
            }
            return redirect()->back()->with('error', 'تعذر تحديد المتجر الحالي.');
        }

        $shippingManager = new ShippingManager();
        $summary = $shippingManager->syncActiveShipments((int) $tenantId);

        $message = $summary['updated'] > 0
            ? "تم فحص {$summary['checked']} شحنة وتحديث {$summary['updated']} طلب (تم تسليم {$summary['delivered']}) ✓"
            : "تم فحص {$summary['checked']} شحنة — كافة الحالات محدثة بالفعل ✓";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success'       => true,
                'checked_count' => $summary['checked'],
                'updated_count' => $summary['updated'],
                'delivered_count' => $summary['delivered'],
                'message'       => $message,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Cancel an active shipment with carrier.
     */
    public function cancel(Shipment $shipment): RedirectResponse
    {
        try {
            $shippingManager = new ShippingManager();
            $success = $shippingManager->cancelShipment($shipment);

            if ($success) {
                return redirect()->back()->with('success', 'تم إلغاء الشحنة لدى شركة الشحن بنجاح ✓');
            }

            return redirect()->back()->with('error', 'تعذر إلغاء الشحنة من جانب شركة الشحن (قد تكون خرجت بالفعل).');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'حدث خطأ أثناء إلغاء الشحنة: ' . $e->getMessage());
        }
    }
}
