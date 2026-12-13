<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (!Schema::hasColumn('tenants', 'country_code')) {
                $table->string('country_code', 10)->default('EG')->after('phone');
            }
            if (!Schema::hasColumn('tenants', 'base_currency')) {
                $table->string('base_currency', 10)->default('EGP')->after('country_code');
            }
            if (!Schema::hasColumn('tenants', 'wallet_currency')) {
                $table->string('wallet_currency', 10)->default('EGP')->after('base_currency');
            }
            if (!Schema::hasColumn('tenants', 'enabled_currencies')) {
                $table->json('enabled_currencies')->nullable()->after('wallet_currency');
            }
            if (!Schema::hasColumn('tenants', 'exchange_rates')) {
                $table->json('exchange_rates')->nullable()->after('enabled_currencies');
            }
            if (!Schema::hasColumn('tenants', 'auto_detect_currency')) {
                $table->boolean('auto_detect_currency')->default(true)->after('exchange_rates');
            }
            if (!Schema::hasColumn('tenants', 'vat_enabled')) {
                $table->boolean('vat_enabled')->default(false)->after('auto_detect_currency');
            }
            if (!Schema::hasColumn('tenants', 'vat_rate')) {
                $table->decimal('vat_rate', 5, 2)->default(15.00)->after('vat_enabled');
            }
            if (!Schema::hasColumn('tenants', 'vat_number')) {
                $table->string('vat_number', 30)->nullable()->after('vat_rate');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $columns = [
                'country_code',
                'base_currency',
                'wallet_currency',
                'enabled_currencies',
                'exchange_rates',
                'auto_detect_currency',
                'vat_enabled',
                'vat_rate',
                'vat_number',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('tenants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
