<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_governorates', function (Blueprint $table) {
            if (Schema::hasColumn('shipping_governorates', 'price')) {
                $table->decimal('price', 10, 2)->default(0)->change();
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipping_governorates', function (Blueprint $table) {
            if (Schema::hasColumn('shipping_governorates', 'price')) {
                $table->integer('price')->default(0)->change();
            }
        });
    }
};
