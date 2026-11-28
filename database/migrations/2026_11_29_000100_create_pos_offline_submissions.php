<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline sales synchronisation (additive only).
 *
 * pos_offline_submissions: the server's durable record of EVERY offline sale
 * a register submitted, whatever the outcome, keyed by (company, client_uuid):
 *   synced        -> posted through CheckoutService (sale_id set)
 *   needs_review  -> kept with its reasons until a manager acts
 *   rejected      -> kept for reconciliation (e.g. tampered)
 *   closed        -> a manager reconciled it without posting (cash outcome recorded)
 * The original payload and its hash are never changed (a reused client_uuid
 * with a different payload is refused).
 *
 * sales.offline_local_ref: the till's local reference printed on the
 * offline receipt (OFF-XXXX-000001), shown on the official receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_offline_submissions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->uuid('client_uuid');
            $table->string('local_ref', 40);
            $table->char('payload_hash', 64);
            $table->longText('payload');                       // exact JSON text (App\Casts\ExactJson): re-hashable, key order kept
            $table->string('total', 20);                       // as charged (display/search); the payload is the record
            $table->foreignId('cashier_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('grant_id')->nullable();
            $table->timestamp('transacted_at')->nullable();    // device time corrected by its recorded clock offset
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            $table->json('reasons')->nullable();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('resolution', 30)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'client_uuid'], 'pos_sub_client_unique');
            $table->index(['company_id', 'branch_id', 'status'], 'pos_sub_status_idx');
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign(['branch_id', 'company_id'], 'pos_sub_branch_fk')->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['pos_device_id', 'company_id'], 'pos_sub_device_fk')->references(['id', 'company_id'])->on('pos_devices')->restrictOnDelete();
            $table->foreign(['sale_id', 'company_id'], 'pos_sub_sale_fk')->references(['id', 'company_id'])->on('sales')->restrictOnDelete();
            $table->foreign('grant_id', 'pos_sub_grant_fk')->references('id')->on('pos_offline_grants')->nullOnDelete();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('offline_local_ref', 40)->nullable()->after('client_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('offline_local_ref'));
        Schema::dropIfExists('pos_offline_submissions');
    }
};
