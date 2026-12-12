<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Banco genérico (.claude/gateways): gateway_accounts, colunas gateway_* em number_payments, cópia dos dados mp_*
 * (etapa 2) e remoção das colunas mp_* (etapa 6).
 */
class GatewayAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const COPY_MIGRATION = 'migrations/2026_11_29_131156_add_gateway_columns_to_number_payments_table.php';

    private const DROP_MIGRATION = 'migrations/2026_12_12_185330_drop_mercado_pago_columns.php';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_migrations_copy_customer_and_payment_mercado_pago_columns_and_then_drop_them(): void
    {
        $drop = require database_path(self::DROP_MIGRATION);
        $drop->down();
        $migration = require database_path(self::COPY_MIGRATION);
        $migration->down();

        $oauthOwner = Customer::factory()->create();
        $manualOwner = Customer::factory()->create();
        $emptyOwner = Customer::factory()->create();
        DB::table('gateway_accounts')->delete();

        DB::table('customers')->where('id', $oauthOwner->id)->update([
            'mp_user_id' => '555',
            'mp_access_token' => Crypt::encryptString('OAUTH-TOKEN'),
            'mp_refresh_token' => Crypt::encryptString('REFRESH-TOKEN'),
            'mp_public_key' => 'PUB-OAUTH',
            'mp_token_expires_at' => '2027-05-01 10:00:00',
            'mp_token_error_at' => '2026-11-28 09:00:00',
        ]);
        DB::table('customers')->where('id', $manualOwner->id)->update([
            'mp_user_id' => '777',
            'settings' => json_encode(['payments' => ['mercado_pago' => ['access_token' => 'MANUAL-TOKEN', 'public_key' => 'PUB-MANUAL']]]),
        ]);

        $raffle = Raffle::factory()->create(['customer_id' => $oauthOwner->id]);
        $paymentId = DB::table('number_payments')->insertGetId([
            'raffle_id' => $raffle->id,
            'method' => NumberPayment::METHOD_CHECKOUT_PRO,
            'status' => NumberPayment::STATUS_APPROVED,
            'amount' => 20,
            'numbers' => json_encode([1, 2]),
            'mp_payment_id' => '9001',
            'mp_status' => 'approved',
            'mp_status_detail' => 'accredited',
            'mp_preference_id' => 'PREF-1',
            'mp_collector_id' => '555',
            'duplicate_mp_payment_ids' => json_encode(['9002']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();

        $oauthAccount = GatewayAccount::query()->where('customer_id', $oauthOwner->id)->sole();
        $this->assertSame('mercadopago', $oauthAccount->gateway);
        $this->assertSame('555', $oauthAccount->external_account_id);
        $this->assertSame('OAUTH-TOKEN', $oauthAccount->credential('access_token'));
        $this->assertSame('REFRESH-TOKEN', $oauthAccount->credential('refresh_token'));
        $this->assertSame('PUB-OAUTH', $oauthAccount->public_key);
        $this->assertSame('2027-05-01 10:00:00', $oauthAccount->token_expires_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($oauthAccount->token_error_at);
        $this->assertTrue($oauthAccount->is_active);
        $this->assertStringNotContainsString('OAUTH-TOKEN', (string) DB::table('gateway_accounts')->where('id', $oauthAccount->id)->value('credentials'));

        $manualAccount = GatewayAccount::query()->where('customer_id', $manualOwner->id)->sole();
        $this->assertSame('MANUAL-TOKEN', $manualAccount->credential('manual_access_token'));
        $this->assertSame('', $manualAccount->credential('access_token'));
        $this->assertSame('PUB-MANUAL', $manualAccount->public_key);
        $this->assertTrue($manualAccount->is_active);

        $this->assertFalse(GatewayAccount::query()->where('customer_id', $emptyOwner->id)->exists());

        $payment = NumberPayment::query()->findOrFail($paymentId);
        $this->assertSame('mercadopago', $payment->gateway);
        $this->assertSame($oauthAccount->id, $payment->gateway_account_id);
        $this->assertSame('9001', $payment->gateway_payment_id);
        $this->assertSame('approved', $payment->gateway_status);
        $this->assertSame('accredited', $payment->gateway_status_detail);
        $this->assertSame('PREF-1', $payment->gateway_reference_id);
        $this->assertSame('555', $payment->gateway_collector_id);
        $this->assertSame(['9002'], $payment->gateway_duplicate_payment_ids);

        // A remoção completa o que faltar nas colunas novas e tira o token manual das configurações sem criptografia
        DB::table('number_payments')->where('id', $paymentId)->update(['gateway_status' => null]);
        DB::table('gateway_accounts')->where('id', $manualAccount->id)->delete();

        $drop->up();

        $this->assertFalse(Schema::hasColumn('customers', 'mp_user_id'));
        $this->assertFalse(Schema::hasColumn('customers', 'mp_access_token'));
        $this->assertFalse(Schema::hasColumn('number_payments', 'mp_payment_id'));
        $this->assertFalse(Schema::hasColumn('number_payments', 'duplicate_mp_payment_ids'));
        $this->assertSame('approved', $payment->fresh()->gateway_status);
        $this->assertSame('9001', $payment->fresh()->gateway_payment_id);

        $recreated = GatewayAccount::query()->where('customer_id', $manualOwner->id)->sole();
        $this->assertSame('MANUAL-TOKEN', $recreated->credential('manual_access_token'));
        $this->assertSame('777', $recreated->external_account_id);
        $this->assertSame('MANUAL-TOKEN', $manualOwner->fresh()->mercadoPagoToken());
        $this->assertStringNotContainsString('MANUAL-TOKEN', (string) DB::table('customers')->where('id', $manualOwner->id)->value('settings'));
        $this->assertSame('OAUTH-TOKEN', $oauthOwner->fresh()->mercadoPagoToken());
    }

    public function test_mercado_pago_connection_lives_in_the_gateway_account(): void
    {
        $owner = Customer::factory()->create();
        $this->assertFalse($owner->gatewayAccounts()->exists());
        $this->assertNull(GatewayAccount::saveMercadoPago($owner, ['access_token' => null]));

        GatewayAccount::saveMercadoPago($owner, ['access_token' => 'OAUTH', 'refresh_token' => 'REFRESH'], ['external_account_id' => '123', 'public_key' => 'PUB']);

        $account = $owner->gatewayAccounts()->sole();
        $this->assertSame('123', $account->external_account_id);
        $this->assertSame('OAUTH', $account->credential('access_token'));
        $this->assertTrue($account->is_active);
        $this->assertTrue($owner->fresh()->hasMercadoPagoConnected());
        $this->assertSame('123', $owner->fresh()->mercadoPagoAccountId());

        $owner->markMercadoPagoTokenError();
        $this->assertNotNull($account->fresh()->token_error_at);
        $this->assertTrue($owner->fresh()->hasMercadoPagoTokenError());

        $owner->disconnectMercadoPago();
        $account->refresh();
        $this->assertSame(1, $owner->gatewayAccounts()->count());
        $this->assertNull($account->external_account_id);
        $this->assertFalse($account->hasCredentials());
        $this->assertFalse($account->is_active);
        $this->assertNull($account->token_error_at);

        GatewayAccount::saveMercadoPago($owner, ['manual_access_token' => 'MANUAL']);
        $account->refresh();
        $this->assertSame('MANUAL', $account->credential('manual_access_token'));
        $this->assertTrue($account->is_active);
        $this->assertFalse($owner->fresh()->hasMercadoPagoConnected());
        $this->assertSame('MANUAL', $owner->fresh()->mercadoPagoToken());
    }

    public function test_new_payment_is_linked_to_the_owner_account_of_its_gateway(): void
    {
        $owner = Customer::factory()->withMercadoPago()->create();
        $raffle = Raffle::factory()->create(['customer_id' => $owner->id]);

        $payment = NumberPayment::factory()->create(['raffle_id' => $raffle->id, 'gateway_payment_id' => '4321']);

        $this->assertSame(NumberPayment::DEFAULT_GATEWAY, $payment->fresh()->gateway);
        $this->assertSame($owner->gatewayAccounts()->value('id'), $payment->gateway_account_id);
    }

    public function test_gateway_payment_id_is_unique_per_gateway(): void
    {
        NumberPayment::factory()->create(['gateway' => 'outro', 'gateway_payment_id' => 'X1']);
        NumberPayment::factory()->create(['gateway_payment_id' => 'X1']);

        $this->expectException(QueryException::class);

        NumberPayment::factory()->create(['gateway' => 'outro', 'gateway_payment_id' => 'X1']);
    }
}
