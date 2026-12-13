<?php

namespace App\Console\Commands;

use App\Services\Shipping\ShippingManager;
use Illuminate\Console\Command;

class SyncShipmentsStatus extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shipments:sync-status
                            {--tenant= : معرف المتجر المحدد فقط}
                            {--provider= : شركة الشحن المحددة مثل jnt}
                            {--limit=200 : أقصى عدد شحنات في الدورة الواحدة}
                            {--days=45 : مزامنة الشحنات المنشأة خلال آخر X يوم}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'مزامنة حالات الشحنات النشطة (مثل J&T Express) وتحديث حالة الطلبات في المتاجر تلقائياً';

    /**
     * Execute the console command.
     */
    public function handle(ShippingManager $shippingManager): int
    {
        $tenantId = $this->option('tenant') ? (int) $this->option('tenant') : null;
        $provider = $this->option('provider') ? (string) $this->option('provider') : null;
        $limit = max(1, (int) $this->option('limit'));
        $days = max(1, (int) $this->option('days'));

        $this->info('بدء مزامنة حالات الشحنات النشطة...');

        $summary = $shippingManager->syncActiveShipments($tenantId, $provider, $limit, $days);

        $this->info("تم فحص {$summary['checked']} شحنة | تم تحديث {$summary['updated']} طلب | تم تسليم {$summary['delivered']} طلب.");

        return self::SUCCESS;
    }
}
