<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloqueio do dono pela gestão (nunca apaga dados) e último acesso ao /admin (lista de donos da gestão).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('blocked_at')->nullable()->index();
            $table->string('blocked_reason', 500)->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['blocked_at']);
            $table->dropColumn(['blocked_at', 'blocked_reason', 'last_login_at']);
        });
    }
};
