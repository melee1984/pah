<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statement_account_items', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_method_name', 100)->nullable();
            $table->string('payment_type', 20)->nullable();
            $table->string('funds_recipient', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('statement_account_items', function (Blueprint $table) {
            $table->dropColumn(['payment_method_id', 'payment_method_name', 'payment_type', 'funds_recipient']);
        });
    }
};
