<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One-time codes for the customer app: password recovery (email) and
     * phone-number sign-in (SMS). Codes and tokens are stored as SHA-256
     * hashes only.
     */
    public function up(): void
    {
        Schema::create('customer_otp_challenges', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->string('purpose', 30);
            $table->string('channel', 20);
            $table->string('destination');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->char('code_hash', 64);
            $table->char('verification_token_hash', 64)->nullable()->unique();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['purpose', 'destination']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_otp_challenges');
    }
};
