<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline PIN unlock (additive only).
 *
 * pos_offline_credentials: the server's record that cashier X may unlock
 * register Y offline with a PIN. The server never sees the PIN and keeps
 * no verifier: it only issues a one-time random pepper (never stored here),
 * and can REVOKE the credential; tills drop revoked credentials the next
 * time they are online ("fail closed once the device receives the update").
 *
 * pos_offline_unlock_events: unlock successes/failures/lockouts that tills
 * upload for audit (idempotent per event uuid).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_credentials', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kdf', 40);                        // e.g. pbkdf2-sha256:600000 (what the till used)
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 40)->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'pos_device_id', 'user_id'], 'poc_device_user_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['branch_id', 'company_id'], 'poc_branch_fk')->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['pos_device_id', 'company_id'], 'poc_device_fk')->references(['id', 'company_id'])->on('pos_devices')->restrictOnDelete();
        });

        Schema::create('pos_offline_unlock_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->unsignedBigInteger('credential_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('event_uuid');
            $table->string('type', 30);                       // unlocked | failed | locked_out | disabled
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamp('occurred_at');                 // device time
            $table->timestamp('created_at')->nullable();      // received

            $table->unique(['company_id', 'event_uuid'], 'poue_event_unique');
            $table->index(['company_id', 'pos_device_id', 'occurred_at'], 'poue_device_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['pos_device_id', 'company_id'], 'poue_device_fk')->references(['id', 'company_id'])->on('pos_devices')->restrictOnDelete();
            $table->foreign('credential_id', 'poue_credential_fk')->references('id')->on('pos_offline_credentials')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_offline_unlock_events');
        Schema::dropIfExists('pos_offline_credentials');
    }
};
