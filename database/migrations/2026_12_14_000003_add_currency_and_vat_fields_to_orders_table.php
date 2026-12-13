<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'currency')) {
                $table->string('currency', 10)->default('EGP')->after('total');
            }
            if (!Schema::hasColumn('orders', 'exchange_rate')) {
                $table->decimal('exchange_rate', 12, 6)->default(1.000000)->after('currency');
            }
            if (!Schema::hasColumn('orders', 'base_currency')) {
                $table->string('base_currency', 10)->default('EGP')->after('exchange_rate');
            }
            if (!Schema::hasColumn('orders', 'base_total')) {
                $table->decimal('base_total', 12, 2)->nullable()->after('base_currency');
            }
            if (!Schema::hasColumn('orders', 'vat_amount')) {
                $table->decimal('vat_amount', 12, 2)->default(0)->after('base_total');
            }
            if (!Schema::hasColumn('orders', 'vat_rate')) {
                $table->decimal('vat_rate', 5, 2)->default(0)->after('vat_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $columns = [
                'currency',
                'exchange_rate',
                'base_currency',
                'base_total',
                'vat_amount',
                'vat_rate',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
