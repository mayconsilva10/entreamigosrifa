<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Colunas mp_* de number_payments => coluna gateway_* que as substitui. */
    private const PAYMENT_COLUMNS = [
        'mp_payment_id' => 'gateway_payment_id',
        'mp_status' => 'gateway_status',
        'mp_status_detail' => 'gateway_status_detail',
        'mp_preference_id' => 'gateway_reference_id',
        'mp_collector_id' => 'gateway_collector_id',
        'duplicate_mp_payment_ids' => 'gateway_duplicate_payment_ids',
    ];

    private const CUSTOMER_COLUMNS = ['mp_user_id', 'mp_access_token', 'mp_refresh_token', 'mp_public_key', 'mp_token_expires_at', 'mp_token_error_at'];

    /**
     * Fim da escrita dupla: o Mercado Pago passa a viver só em gateway_accounts (conta mercadopago do dono, inclusive o
     * token manual, antes em customers.settings sem criptografia) e em number_payments.gateway_*. Antes de remover as
     * colunas mp_*, completa o que ainda faltar nas novas (nunca sobrescreve um valor já copiado).
     */
    public function up(): void
    {
        $this->completeMercadoPagoAccounts();
        $this->completePaymentColumns();

        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropUnique(['mp_payment_id']);
        });

        Schema::table('number_payments', function (Blueprint $table) {
            $table->dropColumn(array_keys(self::PAYMENT_COLUMNS));
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(self::CUSTOMER_COLUMNS);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('mp_user_id', 40)->nullable();
            $table->text('mp_access_token')->nullable();
            $table->text('mp_refresh_token')->nullable();
            $table->string('mp_public_key', 100)->nullable();
            $table->dateTime('mp_token_expires_at')->nullable();
            $table->dateTime('mp_token_error_at')->nullable();
        });

        Schema::table('number_payments', function (Blueprint $table) {
            $table->string('mp_payment_id', 40)->nullable()->unique();
            $table->string('mp_status', 30)->nullable();
            $table->string('mp_status_detail', 60)->nullable();
            $table->string('mp_preference_id', 80)->nullable();
            $table->string('mp_collector_id', 30)->nullable();
            $table->json('duplicate_mp_payment_ids')->nullable();
        });

        DB::table('number_payments')->where('gateway', 'mercadopago')->update(collect(self::PAYMENT_COLUMNS)
            ->mapWithKeys(fn (string $column, string $legacy) => [$legacy => DB::raw($column)])
            ->all());

        DB::table('gateway_accounts')->where('gateway', 'mercadopago')->orderBy('id')->chunkById(200, function ($accounts): void {
            foreach ($accounts as $account) {
                $credentials = $this->credentials($account->credentials);
                $customer = DB::table('customers')->where('id', $account->customer_id)->first(['settings']);
                $settings = json_decode((string) $customer?->settings, true) ?: [];
                data_set($settings, 'payments.mercado_pago.access_token', (string) ($credentials['manual_access_token'] ?? ''));

                DB::table('customers')->where('id', $account->customer_id)->update([
                    'settings' => json_encode($settings),
                    'mp_user_id' => $account->external_account_id,
                    'mp_access_token' => empty($credentials['access_token']) ? null : Crypt::encryptString((string) $credentials['access_token']),
                    'mp_refresh_token' => empty($credentials['refresh_token']) ? null : Crypt::encryptString((string) $credentials['refresh_token']),
                    'mp_public_key' => $account->public_key,
                    'mp_token_expires_at' => $account->token_expires_at,
                    'mp_token_error_at' => $account->token_error_at,
                ]);
            }
        });
    }

    /**
     * Dono com dado do Mercado Pago e sem conta mercadopago ganha a conta; conta sem o token manual recebe o das
     * configurações. Em seguida o token manual sai de customers.settings.
     */
    private function completeMercadoPagoAccounts(): void
    {
        DB::table('customers')
            ->select(['id', 'settings', ...self::CUSTOMER_COLUMNS])
            ->orderBy('id')
            ->chunkById(200, function ($customers): void {
                foreach ($customers as $customer) {
                    $settings = json_decode((string) $customer->settings, true) ?: [];
                    $manualToken = (string) data_get($settings, 'payments.mercado_pago.access_token', '');
                    $manualPublicKey = (string) data_get($settings, 'payments.mercado_pago.public_key', '');
                    $accessToken = $this->decrypt($customer->mp_access_token);
                    $userId = (string) $customer->mp_user_id;
                    $account = DB::table('gateway_accounts')->where('gateway', 'mercadopago')->where('customer_id', $customer->id)->first();

                    if ($account === null && ($accessToken !== '' || $manualToken !== '' || $userId !== '')) {
                        $publicKey = (string) $customer->mp_public_key !== '' ? (string) $customer->mp_public_key : $manualPublicKey;
                        $otherActive = DB::table('gateway_accounts')->where('customer_id', $customer->id)->where('is_active', true)->exists();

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
                            'is_active' => ($accessToken !== '' || $manualToken !== '') && ! $otherActive,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } elseif ($account !== null && $manualToken !== '') {
                        $credentials = $this->credentials($account->credentials);
                        if (empty($credentials['manual_access_token'])) {
                            $credentials['manual_access_token'] = $manualToken;
                            DB::table('gateway_accounts')->where('id', $account->id)->update([
                                'credentials' => Crypt::encryptString(json_encode($credentials)),
                                'updated_at' => now(),
                            ]);
                        }
                    }

                    if (data_get($settings, 'payments.mercado_pago') !== null) {
                        unset($settings['payments']['mercado_pago']);
                        DB::table('customers')->where('id', $customer->id)->update(['settings' => json_encode($settings)]);
                    }
                }
            });
    }

    /** Pagamentos do Mercado Pago com coluna gateway_* vazia recebem o valor da mp_* correspondente. */
    private function completePaymentColumns(): void
    {
        DB::table('number_payments')->where('gateway', 'mercadopago')->update(collect(self::PAYMENT_COLUMNS)
            ->mapWithKeys(fn (string $column, string $legacy) => [$column => DB::raw("COALESCE({$column}, {$legacy})")])
            ->all());
    }

    /** @return array<string, mixed> */
    private function credentials(?string $value): array
    {
        $json = $this->decrypt($value);

        return $json === '' ? [] : (json_decode($json, true) ?: []);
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
