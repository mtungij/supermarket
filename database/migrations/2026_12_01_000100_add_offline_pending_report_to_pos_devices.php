<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline POS production safeguard (additive only): what each till last
 * REPORTED about sales waiting on it (count, value, oldest), so managers can
 * see sales stuck on a till, and so a till whose browser storage is lost
 * leaves an auditable trace of what it held.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_devices', function (Blueprint $table) {
            $table->unsignedInteger('offline_pending_count')->nullable()->after('offline_provisioned_by');
            $table->decimal('offline_pending_value', 15, 2)->nullable()->after('offline_pending_count');
            $table->unsignedInteger('offline_review_count')->nullable()->after('offline_pending_value');
            $table->timestamp('offline_oldest_pending_at')->nullable()->after('offline_review_count');
            $table->timestamp('offline_reported_at')->nullable()->after('offline_oldest_pending_at');
        });
    }

    public function down(): void
    {
        Schema::table('pos_devices', function (Blueprint $table) {
            $table->dropColumn(['offline_pending_count', 'offline_pending_value', 'offline_review_count', 'offline_oldest_pending_at', 'offline_reported_at']);
        });
    }
};
