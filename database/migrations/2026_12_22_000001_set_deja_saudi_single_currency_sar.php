<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('tenants')) {
            return;
        }

        DB::table('tenants')
            ->where('slug', 'deja-saudi')
            ->update([
                'base_currency' => 'SAR',
                'enabled_currencies' => json_encode(['SAR']),
            ]);
    }

    public function down(): void
    {
        // No-op: keep deja-saudi currency settings safe on rollback
    }
};
