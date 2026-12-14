<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('partners')) {
            Schema::table('partners', fn (Blueprint $table) => $table->json('commission_rates')->nullable());
        }

        if (Schema::hasTable('cart')) {
            Schema::table('cart', fn (Blueprint $table) => $table->json('commission_pricing')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cart', 'commission_pricing')) {
            Schema::table('cart', fn (Blueprint $table) => $table->dropColumn('commission_pricing'));
        }

        if (Schema::hasColumn('partners', 'commission_rates')) {
            Schema::table('partners', fn (Blueprint $table) => $table->dropColumn('commission_rates'));
        }
    }
};
