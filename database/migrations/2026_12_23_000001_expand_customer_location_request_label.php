<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Geocoded labels can exceed the original 80-character limit.
        DB::statement(
            'ALTER TABLE customer_location_requests MODIFY (received_label VARCHAR2(255 CHAR))'
        );
    }

    public function down(): void
    {
        // Do not shrink this column automatically: existing labels may already
        // contain more than 80 characters and would make the rollback unsafe.
    }
};
