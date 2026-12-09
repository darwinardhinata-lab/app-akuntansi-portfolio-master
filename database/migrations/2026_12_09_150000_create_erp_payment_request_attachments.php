<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_payment_request_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->foreign('payment_id', 'erp_request_attachment_payment_fk')
                ->references('id_payment')->on('transaksi_payment_plan')->restrictOnDelete();
            $table->string('name');
            $table->string('path', 120)->unique();
            $table->string('mime', 40);
            $table->char('sha256', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_payment_request_attachments');
    }
};
