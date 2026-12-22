<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('tenants') || !Schema::hasTable('products')) {
            return;
        }

        $tenant = DB::table('tenants')->where('slug', 'deja-saudi')->first();
        if (!$tenant) {
            return;
        }

        $updates = [
            // استراس — كود 97
            799 => 'products/gallery/img_6b26829340c0e4.31746960.jpeg',
            // منقط — كود 55
            800 => 'products/gallery/img_6b268293449835.50102164.jpeg',
            // دانتل — كود 53
            801 => 'products/gallery/img_6b2682934f4488.04089318.jpeg',
            // جوبير — كود 51
            802 => 'products/gallery/img_6b2682934fe0e5.53765582.jpeg',
            // مشجر — كود 60
            803 => 'products/gallery/img_6b268293464794.98184264.jpeg',
            // ماركه — كود 06 (LV أسود؛ صورة كود 7 غير موجودة في المعرض)
            804 => 'products/gallery/img_6b2682934e0166.07815196.jpeg',
        ];

        foreach ($updates as $productId => $path) {
            DB::table('products')
                ->where('tenant_id', $tenant->id)
                ->where('id', $productId)
                ->update([
                    'main_image_path' => $path,
                    'image_url' => '/storage/' . $path,
                ]);
        }
    }

    public function down(): void
    {
        // No-op: keep updated main images safe on rollback
    }
};
