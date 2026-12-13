<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'price')) {
                $table->decimal('price', 12, 2)->default(0)->change();
            }
            if (Schema::hasColumn('products', 'price_before')) {
                $table->decimal('price_before', 12, 2)->nullable()->default(0)->change();
            }
            if (Schema::hasColumn('products', 'price_after')) {
                $table->decimal('price_after', 12, 2)->nullable()->default(0)->change();
            }
            if (!Schema::hasColumn('products', 'currency_prices')) {
                $table->json('currency_prices')->nullable()->after('price_after');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'currency_prices')) {
                $table->dropColumn('currency_prices');
            }
            if (Schema::hasColumn('products', 'price')) {
                $table->decimal('price', 10, 2)->default(0)->change();
            }
            if (Schema::hasColumn('products', 'price_before')) {
                $table->decimal('price_before', 10, 2)->default(0)->change();
            }
            if (Schema::hasColumn('products', 'price_after')) {
                $table->decimal('price_after', 10, 2)->default(0)->change();
            }
        });
    }
};
