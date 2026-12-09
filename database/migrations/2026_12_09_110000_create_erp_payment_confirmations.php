<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_payment_confirmations', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_id')->primary();
            $table->foreign('payment_id')->references('payment_id')->on('erp_payment_workflows')->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('bank_reference', 100);
            $table->date('paid_date');
            $table->decimal('amount', 20, 2);
            $table->string('proof_path', 100);
            $table->char('proof_hash', 64);
            $table->string('journal_id', 50)->nullable()->unique();
            $table->unsignedSmallInteger('version')->default(1);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'bank_reference'], 'erp_payment_bank_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_payment_confirmations');
    }
};
