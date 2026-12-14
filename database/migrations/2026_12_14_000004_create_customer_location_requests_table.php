<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_location_requests')) {
            return;
        }

        Schema::create('customer_location_requests', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->integer('branch_id');
            $table->string('customer_id', 64)->nullable();
            $table->string('phone_e164', 32);
            $table->string('order_id', 64)->nullable();
            $table->string('draft_context_id', 64)->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('locale', 10)->default('en');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->string('outbound_message_id', 191)->nullable();
            $table->string('last_inbound_message_id', 191)->nullable();
            // CUSTOMER_ADDRESSES.ID is Oracle NUMBER(19), not a UUID.
            $table->decimal('selected_location_id', 19, 0)->nullable();
            $table->decimal('received_latitude', 10, 7)->nullable();
            $table->decimal('received_longitude', 10, 7)->nullable();
            $table->text('received_address')->nullable();
            $table->string('received_label', 80)->nullable();
            $table->text('failure_reason')->nullable();
            $table->integer('attempt_count')->default(0);
            $table->string('created_by', 64)->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index(['branch_id', 'phone_e164', 'status']);
            $table->index(['branch_id', 'draft_context_id']);
            $table->index(['branch_id', 'order_id']);
            $table->index('outbound_message_id');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('customer_location_requests')) {
            Schema::drop('customer_location_requests');
        }
    }
};
