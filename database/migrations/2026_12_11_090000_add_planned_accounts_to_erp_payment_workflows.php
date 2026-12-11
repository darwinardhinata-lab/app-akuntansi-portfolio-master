<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erp_payment_workflows', function (Blueprint $table) {
            $table->string('planned_funding_account', 30)->nullable();
            $table->string('planned_expense_coa', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('erp_payment_workflows', fn (Blueprint $table) =>
            $table->dropColumn(['planned_funding_account', 'planned_expense_coa']));
    }
};
