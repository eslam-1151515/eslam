<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('storefront_ai_conversations')) {
            Schema::create('storefront_ai_conversations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('visitor_token', 64)->index();
                $table->string('persona_name', 50)->default('سارة');
                $table->string('persona_avatar', 160)->nullable();
                $table->string('dialect', 10)->default('eg'); // eg | sa
                $table->string('currency', 10)->default('EGP');
                $table->string('status', 20)->default('active')->index(); // active | closed | blocked
                $table->string('customer_name')->nullable();
                $table->string('customer_phone', 30)->nullable();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->string('order_reference', 50)->nullable();
                $table->string('ip_address', 45)->nullable()->index();
                $table->unsignedInteger('message_count')->default(0);
                $table->unsignedTinyInteger('off_topic_count')->default(0);
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'visitor_token', 'status'], 'sf_ai_conv_tenant_visitor_status_idx');
                $table->index(['tenant_id', 'ip_address', 'created_at'], 'sf_ai_conv_tenant_ip_created_idx');
            });
        }

        if (!Schema::hasTable('storefront_ai_messages')) {
            Schema::create('storefront_ai_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('conversation_id')->constrained('storefront_ai_conversations')->cascadeOnDelete();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('role', 20); // user | assistant
                $table->longText('content');
                $table->json('rich_payload')->nullable();
                $table->json('tool_calls')->nullable();
                $table->unsignedInteger('latency_ms')->nullable();
                $table->unsignedInteger('tokens_in')->nullable();
                $table->unsignedInteger('tokens_out')->nullable();
                $table->string('model_used', 100)->nullable();
                $table->timestamps();

                $table->index(['conversation_id', 'id'], 'sf_ai_msg_conv_id_idx');
                $table->index(['tenant_id', 'created_at'], 'sf_ai_msg_tenant_created_idx');
            });
        }

        if (Schema::hasTable('product_images') && !Schema::hasColumn('product_images', 'variant_label')) {
            Schema::table('product_images', function (Blueprint $table) {
                $table->string('variant_label', 120)->nullable()->after('image_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_images') && Schema::hasColumn('product_images', 'variant_label')) {
            Schema::table('product_images', function (Blueprint $table) {
                $table->dropColumn('variant_label');
            });
        }

        Schema::dropIfExists('storefront_ai_messages');
        Schema::dropIfExists('storefront_ai_conversations');
    }
};
