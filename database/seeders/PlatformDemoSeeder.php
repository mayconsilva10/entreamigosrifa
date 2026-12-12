<?php

namespace Database\Seeders;

use App\Enums\PlatformRole;
use App\Models\Customer;
use App\Models\GatewayAccount;
use App\Models\NumberPayment;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\Raffle;
use App\Models\Transaction;
use App\Services\PlatformAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Dados de demonstração da gestão da plataforma (NÃO roda no DatabaseSeeder):
 *   php artisan db:seed --class=PlatformDemoSeeder
 *
 * Cria donos (normal, bloqueado, com Mercado Pago conectado e com token rejeitado), rifas em todos os estados
 * (aguardando liberação, ativa, finalizada, suspensa), tarifas de liberação (aprovada, pendente, estornada, recusada),
 * pagamentos de números em todos os status e pendências, equipe (Owner, Finance, Support, desativado) e auditoria.
 * Senha de todos os usuários demo: "demo-12345". Só roda nos ambientes local/testing e não repete se já rodou.
 */
class PlatformDemoSeeder extends Seeder
{
    public const PASSWORD = 'demo-12345';

    public const MARKER_EMAIL = 'dono.ativo@demo.local';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('PlatformDemoSeeder só roda nos ambientes local e testing.');
        }

        if (Customer::query()->where('email', self::MARKER_EMAIL)->exists()) {
            $this->command?->info('Dados de demonstração da gestão já existem.');

            return;
        }

        PlatformSetting::query()->firstOrCreate(['id' => 1], ['price_per_number' => config('rifa.price_per_number')]);

        $team = $this->seedTeam();
        $owners = $this->seedOwners();
        $buyer = $this->owner('comprador@demo.local', 'Comprador Demo', '11988887777');

        $active = Raffle::factory()->for($owners['connected'])->withNumbers([1, 2, 3], Raffle::UNAVAILABLE, $buyer->id)
            ->withNumbers([4, 5], Raffle::RESERVED, $buyer->id)
            ->create(['title' => 'Demo — rifa ativa', 'share_code' => 'demo-ativa', 'total_numbers' => 200]);
        $awaiting = Raffle::factory()->for($owners['active'])->awaitingPayment()
            ->create(['title' => 'Demo — aguardando liberação', 'share_code' => 'demo-aguardando', 'total_numbers' => 500]);
        $finished = Raffle::factory()->for($owners['connected'])
            ->create(['title' => 'Demo — finalizada', 'share_code' => 'demo-finalizada', 'status' => Raffle::STATUS_FINISHED]);
        $suspended = Raffle::factory()->for($owners['token_error'])->suspended('Denúncia de prêmio inexistente')
            ->create(['title' => 'Demo — suspensa', 'share_code' => 'demo-suspensa']);
        $suspendedAwaiting = Raffle::factory()->for($owners['blocked'])->awaitingPayment()->suspended('Dono bloqueado')
            ->create(['title' => 'Demo — suspensa antes da liberação', 'share_code' => 'demo-suspensa-liberacao']);

        Transaction::factory()->for($active)->amount(20)->create();
        Transaction::factory()->for($finished)->amount(10)->create();
        Transaction::factory()->for($awaiting)->pending()->amount(50)->create();
        Transaction::factory()->for($suspended)->amount(10)->create(['status' => 'refunded']);
        Transaction::factory()->for($suspendedAwaiting)->amount(10)->create(['status' => 'rejected']);

        $this->seedNumberPayments($active, $finished, $buyer);
        $this->seedAudit($team['owner'], $owners['blocked'], $suspended);
    }

    /**
     * @return array{owner: PlatformAdmin, finance: PlatformAdmin, support: PlatformAdmin}
     */
    private function seedTeam(): array
    {
        $member = fn (string $email, string $name, PlatformRole $role, bool $disabled = false): PlatformAdmin => PlatformAdmin::query()->updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => self::PASSWORD, 'role' => $role, 'disabled_at' => $disabled ? now() : null],
        );

        $member('desativado@demo.local', 'Ex-suporte Demo', PlatformRole::Support, true);

        return [
            'owner' => $member('owner@demo.local', 'Owner Demo', PlatformRole::Owner),
            'finance' => $member('financeiro@demo.local', 'Financeiro Demo', PlatformRole::Finance),
            'support' => $member('suporte@demo.local', 'Suporte Demo', PlatformRole::Support),
        ];
    }

    /**
     * @return array{active: Customer, connected: Customer, token_error: Customer, blocked: Customer}
     */
    private function seedOwners(): array
    {
        $connected = $this->owner('dono.mp@demo.local', 'Dona com Mercado Pago', '18999990002');
        GatewayAccount::saveMercadoPago($connected, ['access_token' => 'APP_USR-demo', 'refresh_token' => 'TG-demo'], [
            'external_account_id' => '123456789', 'public_key' => 'APP_USR-demo-public', 'token_expires_at' => now()->addMonths(5),
        ]);

        $tokenError = $this->owner('dono.token@demo.local', 'Dono com token rejeitado', '18999990003');
        GatewayAccount::saveMercadoPago($tokenError, ['access_token' => 'APP_USR-demo-old'], [
            'external_account_id' => '987654321', 'token_expires_at' => now()->subDay(), 'token_error_at' => now()->subHours(3),
        ]);

        $blocked = $this->owner('dono.bloqueado@demo.local', 'Dono Bloqueado', '18999990004');
        $blocked->forceFill(['blocked_at' => now()->subDays(2), 'blocked_reason' => 'Chargebacks repetidos'])->save();

        return [
            'active' => $this->owner(self::MARKER_EMAIL, 'Dono Ativo', '18999990001'),
            'connected' => $connected,
            'token_error' => $tokenError,
            'blocked' => $blocked,
        ];
    }

    private function owner(string $email, string $name, string $phone): Customer
    {
        return Customer::query()->create(['email' => $email, 'name' => $name, 'phone' => $phone, 'password' => Hash::make(self::PASSWORD)]);
    }

    /** Um pagamento por status (pix e checkout_pro) e um por pendência, para a tela de pagamentos e os alertas do painel. */
    private function seedNumberPayments(Raffle $active, Raffle $finished, Customer $buyer): void
    {
        $payment = fn (Raffle $raffle) => NumberPayment::factory()->for($raffle)->for($buyer);

        $payment($active)->approved()->create(['numbers' => [1, 2, 3], 'amount' => 30]);
        $payment($active)->pending()->create(['numbers' => [4, 5], 'amount' => 20]);
        $payment($active)->pending()->create(['method' => NumberPayment::METHOD_CHECKOUT_PRO, 'numbers' => [6], 'amount' => 10, 'checkout_url' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=demo']);
        $payment($active)->create(['status' => NumberPayment::STATUS_REJECTED, 'gateway_status' => 'rejected', 'numbers' => [7], 'amount' => 10]);
        $payment($active)->create(['status' => NumberPayment::STATUS_EXPIRED, 'gateway_status' => 'pending', 'numbers' => [8], 'amount' => 10, 'expires_at' => now()->subHour()]);
        $payment($active)->create(['status' => NumberPayment::STATUS_SUPERSEDED, 'numbers' => [9], 'amount' => 10]);
        $payment($finished)->refunded()->create(['numbers' => [10], 'amount' => 10]);

        $payment($active)->approved()->withIssue(NumberPayment::ISSUE_NUMBERS_TAKEN, [1])->create(['numbers' => [1], 'amount' => 10]);
        $payment($finished)->approved()->withIssue(NumberPayment::ISSUE_RAFFLE_CLOSED)->create(['numbers' => [11], 'amount' => 10]);
        $payment($active)->approved()->withIssue(NumberPayment::ISSUE_DUPLICATE)->create(['numbers' => [12], 'amount' => 10]);
        $payment($active)->approved()->withIssue(NumberPayment::ISSUE_AMOUNT_MISMATCH)->create(['numbers' => [13], 'amount' => 5]);
        $payment($finished)->refunded()->withIssue(NumberPayment::ISSUE_CHARGEBACK)->create(['numbers' => [14], 'amount' => 10, 'gateway_status' => 'charged_back']);
    }

    private function seedAudit(PlatformAdmin $owner, Customer $blocked, Raffle $suspended): void
    {
        PlatformAudit::record('login', null, [], $owner);
        PlatformAudit::record('customer.blocked', $blocked, ['before' => ['blocked' => false], 'after' => ['blocked' => true, 'reason' => 'Chargebacks repetidos']], $owner);
        PlatformAudit::record('raffle.suspended', $suspended, ['before' => ['suspended' => false], 'after' => ['suspended' => true, 'reason' => 'Denúncia de prêmio inexistente']], $owner);
    }
}
