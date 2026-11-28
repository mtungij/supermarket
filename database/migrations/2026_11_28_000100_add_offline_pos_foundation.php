<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline POS foundation (additive only).
 *
 * - pos_devices: a register can be provisioned for offline selling on ONE
 *   browser. The HMAC secret is stored encrypted (APP_KEY) because the
 *   server must verify request signatures; the browser keeps it only as a
 *   non-extractable WebCrypto key. Rotating it (re-provisioning) or
 *   revoking the device invalidates the old browser immediately.
 * - pos_offline_grants: a time-limited, server-recorded permission for one
 *   cashier to sell offline on one provisioned register. No password, PIN
 *   or session credential is ever sent to the browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_devices', function (Blueprint $table) {
            $table->boolean('offline_enabled')->default(false)->after('status');
            $table->text('offline_secret')->nullable()->after('offline_enabled');
            $table->timestamp('offline_provisioned_at')->nullable()->after('offline_secret');
            $table->foreignId('offline_provisioned_by')->nullable()->after('offline_provisioned_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('pos_offline_grants', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->json('permissions');
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'pos_device_id', 'user_id'], 'pog_device_user_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['branch_id', 'company_id'], 'pog_branch_fk')->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['pos_device_id', 'company_id'], 'pog_device_fk')->references(['id', 'company_id'])->on('pos_devices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_offline_grants');
        Schema::table('pos_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('offline_provisioned_by');
            $table->dropColumn(['offline_enabled', 'offline_secret', 'offline_provisioned_at']);
        });
    }
};
