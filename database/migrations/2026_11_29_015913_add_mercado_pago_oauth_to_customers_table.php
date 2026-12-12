<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conta Mercado Pago do dono conectada por OAuth (tokens criptografados pelo cast "encrypted").
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('mp_user_id', 40)->nullable();
            $table->text('mp_access_token')->nullable();
            $table->text('mp_refresh_token')->nullable();
            $table->string('mp_public_key', 100)->nullable();
            $table->dateTime('mp_token_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['mp_user_id', 'mp_access_token', 'mp_refresh_token', 'mp_public_key', 'mp_token_expires_at']);
        });
    }
};
