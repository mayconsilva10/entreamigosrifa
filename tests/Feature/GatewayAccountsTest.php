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
use Tests\TestCase;

/**
 * Banco genérico (etapa 2 de .claude/gateways): gateway_accounts, colunas gateway_* em number_payments,
 * cópia dos dados mp_* e escrita dupla até a etapa 6.
 */
class GatewayAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const COPY_MIGRATION = 'migrations/2026_11_29_131156_add_gateway_columns_to_number_payments_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_migration_copies_customer_and_payment_mercado_pago_columns(): void
    {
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
    }

    public function test_owner_mercado_pago_columns_are_mirrored_into_the_gateway_account(): void
    {
        $owner = Customer::factory()->create();
        $this->assertFalse($owner->gatewayAccounts()->exists());

        $owner->forceFill(['mp_user_id' => '123', 'mp_access_token' => 'OAUTH', 'mp_refresh_token' => 'REFRESH', 'mp_public_key' => 'PUB'])->save();

        $account = $owner->gatewayAccounts()->sole();
        $this->assertSame('123', $account->external_account_id);
        $this->assertSame('OAUTH', $account->credential('access_token'));
        $this->assertTrue($account->hasCredentials());
        $this->assertTrue($account->is_active);

        $owner->markMercadoPagoTokenError();
        $this->assertNotNull($account->fresh()->token_error_at);

        $owner->disconnectMercadoPago();
        $account->refresh();
        $this->assertSame(1, $owner->gatewayAccounts()->count());
        $this->assertNull($account->external_account_id);
        $this->assertFalse($account->hasCredentials());
        $this->assertFalse($account->is_active);
        $this->assertNull($account->token_error_at);

        $owner->saveSettings(['payments' => ['mercado_pago' => ['access_token' => 'MANUAL', 'public_key' => 'PUB-MANUAL']]]);
        $account->refresh();
        $this->assertSame('MANUAL', $account->credential('manual_access_token'));
        $this->assertSame('PUB-MANUAL', $account->public_key);
        $this->assertTrue($account->is_active);
    }

    public function test_legacy_mp_columns_are_written_into_the_gateway_columns(): void
    {
        $owner = Customer::factory()->create(['mp_user_id' => '123', 'mp_access_token' => 'OAUTH']);
        $raffle = Raffle::factory()->create(['customer_id' => $owner->id]);

        $payment = NumberPayment::factory()->create(['raffle_id' => $raffle->id, 'mp_payment_id' => '4321', 'mp_collector_id' => '123']);

        $this->assertSame(NumberPayment::DEFAULT_GATEWAY, $payment->fresh()->gateway);
        $this->assertSame($owner->gatewayAccounts()->value('id'), $payment->gateway_account_id);
        $this->assertSame('4321', $payment->gateway_payment_id);
        $this->assertSame('123', $payment->gateway_collector_id);

        $payment->update(['mp_status' => 'approved', 'mp_status_detail' => 'accredited', 'mp_preference_id' => 'PREF']);
        $payment->duplicate_mp_payment_ids = ['999'];
        $payment->save();

        $stored = $payment->fresh();
        $this->assertSame('approved', $stored->gateway_status);
        $this->assertSame('accredited', $stored->gateway_status_detail);
        $this->assertSame('PREF', $stored->gateway_reference_id);
        $this->assertSame(['999'], $stored->gateway_duplicate_payment_ids);
    }

    public function test_gateway_columns_are_written_back_into_mp_columns_only_for_mercado_pago(): void
    {
        $payment = NumberPayment::factory()->create(['mp_payment_id' => null]);
        $payment->update(['gateway_payment_id' => '777', 'gateway_status' => 'pending', 'gateway_reference_id' => 'PREF-2']);

        $stored = $payment->fresh();
        $this->assertSame('777', $stored->mp_payment_id);
        $this->assertSame('pending', $stored->mp_status);
        $this->assertSame('PREF-2', $stored->mp_preference_id);

        $other = NumberPayment::factory()->create(['mp_payment_id' => null, 'gateway' => 'outro']);
        $other->update(['gateway_payment_id' => 'pay_1', 'gateway_status' => 'RECEIVED']);

        $stored = $other->fresh();
        $this->assertSame('pay_1', $stored->gateway_payment_id);
        $this->assertNull($stored->mp_payment_id);
        $this->assertNull($stored->mp_status);
    }

    public function test_gateway_payment_id_is_unique_per_gateway(): void
    {
        NumberPayment::factory()->create(['mp_payment_id' => null, 'gateway' => 'outro', 'gateway_payment_id' => 'X1']);
        NumberPayment::factory()->create(['mp_payment_id' => 'X1']);

        $this->expectException(QueryException::class);

        NumberPayment::factory()->create(['mp_payment_id' => null, 'gateway' => 'outro', 'gateway_payment_id' => 'X1']);
    }
}
