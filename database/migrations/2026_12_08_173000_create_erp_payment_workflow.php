<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_payment_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('maker_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('director_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('authorizer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('funding_account', 30);
            $table->date('business_date');
            $table->timestamp('director_approved_at')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('erp_payment_workflows', function (Blueprint $table) {
            $table->foreignId('payment_id')->primary()->constrained('transaksi_payment_plan', 'id_payment')->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('request_director_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('erp_payment_batches')->restrictOnDelete();
            $table->boolean('request_approval_required')->default(true);
            $table->timestamp('request_decided_at')->nullable();
            $table->string('request_status', 20);
            $table->char('request_fingerprint', 64);
            $table->string('decision_note', 500)->nullable();
            $table->json('settlement_snapshot')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_payment_workflows');
        Schema::dropIfExists('erp_payment_batches');
    }
};
