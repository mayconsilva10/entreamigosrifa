<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conta da plataforma em cada gateway que recebe a taxa de liberação (uma por gateway).
     * credentials = chaves criptografadas (cast encrypted:array; ex.: access_token + webhook_secret, api_key + webhook_token,
     * secret_key + webhook_secret); is_active = gateway que cobra as novas taxas (no máximo um);
     * connected_by = administrador da gestão que salvou as credenciais.
     */
    public function up(): void
    {
        Schema::create('platform_gateway_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30)->unique();
            $table->text('credentials')->nullable();
            $table->string('public_key', 150)->nullable();
            $table->string('external_account_id', 60)->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->foreignId('connected_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_gateway_accounts');
    }
};
