<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Usuários da gestão da plataforma (guard "platform"), separados dos donos de rifa (customers).
     * role = App\Enums\PlatformRole; two_factor_secret criptografado (cast encrypted); disabled_at = acesso bloqueado sem apagar.
     * platform_password_reset_tokens: broker próprio, para não dividir tokens com os donos que usam o mesmo e-mail.
     */
    public function up(): void
    {
        Schema::create('platform_admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 20)->default('support');
            $table->text('two_factor_secret')->nullable();
            $table->dateTime('two_factor_confirmed_at')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->dateTime('disabled_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('platform_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_password_reset_tokens');
        Schema::dropIfExists('platform_admins');
    }
};
