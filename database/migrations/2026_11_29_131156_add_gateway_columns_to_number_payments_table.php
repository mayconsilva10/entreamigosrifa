<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Colunas independentes de gateway em number_payments (as mp_* continuam até a etapa 6, com escrita dupla no model):
     * gateway / gateway_payment_id (único por gateway) / gateway_status (cru, só exibição) / gateway_status_detail /
     * gateway_reference_id (preferência ou link) / gateway_collector_id (conta recebedora em que o pagamento foi gerado) /
     * gateway_duplicate_payment_ids / gateway_account_id (conta do dono em gateway_accounts).
     *
     * Copia as colunas mp_* de customers para gateway_accounts (gateway mercadopago) e as mp_* de number_payments
     * para as colunas novas.
     */
    public function up(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->string('gateway', 30)->default('mercadopago')->after('method');
            $table->foreignId('gateway_account_id')->nullable()->after('gateway')->constrained('gateway_accounts')->nullOnDelete();
            $table->string('gateway_payment_id', 60)->nullable()->after('gateway_account_id');
            $table->string('gateway_status', 30)->nullable()->after('gateway_payment_id');
            $table->string('gateway_status_detail', 60)->nullable()->after('gateway_status');
            $table->string('gateway_reference_id', 80)->nullable()->after('gateway_status_detail');
            $table->string('gateway_collector_id', 60)->nullable()->after('gateway_reference_id');
            $table->json('gateway_duplicate_payment_ids')->nullable()->after('gateway_collector_id');

            $table->unique(['gateway', 'gateway_payment_id']);
        });

        $this->copyMercadoPagoAccounts();
        $this->copyMercadoPagoPayments();
    }

    public function down(): void
    {
        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropUnique(['gateway', 'gateway_payment_id']);
            $table->dropConstrainedForeignId('gateway_account_id');
            $table->dropColumn([
                'gateway', 'gateway_payment_id', 'gateway_status', 'gateway_status_detail',
                'gateway_reference_id', 'gateway_collector_id', 'gateway_duplicate_payment_ids',
            ]);
        });

        DB::table('gateway_accounts')->where('gateway', 'mercadopago')->delete();
    }

    /** Uma conta mercadopago por dono com token (OAuth ou manual) ou conta identificada (mp_user_id). */
    private function copyMercadoPagoAccounts(): void
    {
        DB::table('customers')
            ->select(['id', 'settings', 'mp_user_id', 'mp_access_token', 'mp_refresh_token', 'mp_public_key', 'mp_token_expires_at', 'mp_token_error_at'])
            ->orderBy('id')
            ->chunkById(200, function ($customers): void {
                foreach ($customers as $customer) {
                    $settings = json_decode((string) $customer->settings, true) ?: [];
                    $accessToken = $this->decrypt($customer->mp_access_token);
                    $manualToken = (string) data_get($settings, 'payments.mercado_pago.access_token', '');
                    $manualPublicKey = (string) data_get($settings, 'payments.mercado_pago.public_key', '');
                    $userId = (string) $customer->mp_user_id;

                    if ($accessToken === '' && $manualToken === '' && $userId === '') {
                        continue;
                    }

                    $publicKey = (string) $customer->mp_public_key !== '' ? (string) $customer->mp_public_key : $manualPublicKey;

                    DB::table('gateway_accounts')->insert([
                        'customer_id' => $customer->id,
                        'gateway' => 'mercadopago',
                        'external_account_id' => $userId === '' ? null : $userId,
                        'credentials' => Crypt::encryptString(json_encode([
                            'access_token' => $accessToken === '' ? null : $accessToken,
                            'refresh_token' => $this->decrypt($customer->mp_refresh_token) ?: null,
                            'manual_access_token' => $manualToken === '' ? null : $manualToken,
                        ])),
                        'public_key' => $publicKey === '' ? null : $publicKey,
                        'token_expires_at' => $customer->mp_token_expires_at,
                        'token_error_at' => $customer->mp_token_error_at,
                        'is_active' => $accessToken !== '' || $manualToken !== '',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
    }

    /** Copia mp_* para gateway_* e liga cada pagamento à conta mercadopago do dono da rifa. */
    private function copyMercadoPagoPayments(): void
    {
        DB::table('number_payments')
            ->join('raffles', 'raffles.id', '=', 'number_payments.raffle_id')
            ->leftJoin('gateway_accounts', fn ($join) => $join
                ->on('gateway_accounts.customer_id', '=', 'raffles.customer_id')
                ->where('gateway_accounts.gateway', '=', 'mercadopago'))
            ->select([
                'number_payments.id', 'number_payments.mp_payment_id', 'number_payments.mp_status', 'number_payments.mp_status_detail',
                'number_payments.mp_preference_id', 'number_payments.mp_collector_id', 'number_payments.duplicate_mp_payment_ids',
                'gateway_accounts.id as account_id',
            ])
            ->orderBy('number_payments.id')
            ->chunkById(500, function ($payments): void {
                foreach ($payments as $payment) {
                    DB::table('number_payments')->where('id', $payment->id)->update([
                        'gateway' => 'mercadopago',
                        'gateway_account_id' => $payment->account_id,
                        'gateway_payment_id' => $payment->mp_payment_id,
                        'gateway_status' => $payment->mp_status,
                        'gateway_status_detail' => $payment->mp_status_detail,
                        'gateway_reference_id' => $payment->mp_preference_id,
                        'gateway_collector_id' => $payment->mp_collector_id,
                        'gateway_duplicate_payment_ids' => $payment->duplicate_mp_payment_ids,
                    ]);
                }
            }, 'number_payments.id', 'id');
    }

    private function decrypt(?string $value): string
    {
        if ((string) $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException) {
            return '';
        }
    }
};
