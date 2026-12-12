<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Status da tarifa no formato comum a todos os gateways (GatewayPaymentStatus). "status" continua com o valor cru do
     * gateway. As linhas existentes (Mercado Pago e liberações manuais) são preenchidas a partir do status cru.
     *
     * @var array<string, list<string>>
     */
    private const BACKFILL = [
        'approved' => ['approved'],
        'pending' => ['pending'],
        'in_review' => ['in_process', 'authorized', 'in_mediation'],
        'rejected' => ['rejected'],
        'cancelled' => ['cancelled'],
        'refunded' => ['refunded'],
        'charged_back' => ['charged_back'],
    ];

    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('gateway_status', 20)->nullable()->after('status');
            $table->index(['gateway_status', 'created_at']);
        });

        foreach (self::BACKFILL as $normalized => $raw) {
            DB::table('transactions')->whereIn('status', $raw)->update(['gateway_status' => $normalized]);
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['gateway_status', 'created_at']);
            $table->dropColumn('gateway_status');
        });
    }
};
