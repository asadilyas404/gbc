<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_webhook_messages')) {
            return;
        }

        Schema::create('whatsapp_webhook_messages', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('provider_message_id', 191);
            $table->string('phone_e164', 32)->nullable();
            $table->string('message_type', 40)->nullable();
            $table->text('payload')->nullable();
            $table->string('status', 24)->default('received');
            $table->text('failure_reason')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('provider_message_id');
            $table->index(['phone_e164', 'status']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_webhook_messages')) {
            Schema::drop('whatsapp_webhook_messages');
        }
    }
};
