<?php

namespace Tests\Feature\Platform;

use App\Models\Customer;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Raffle;
use App\Services\PlatformAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tela de auditoria (só Owner): filtros por usuário, ação, tipo de objeto e período, detalhe com antes/depois,
 * e rótulos traduzidos das ações com ponto (customer.blocked, operations.*) em todas as telas e nos dois idiomas.
 */
class PlatformAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** @param  array<string, mixed>  $attributes */
    private function log(?PlatformAdmin $admin, string $action, array $attributes = []): PlatformAuditLog
    {
        return PlatformAuditLog::factory()->create(array_merge(['platform_admin_id' => $admin?->id, 'action' => $action], $attributes));
    }

    public function test_only_owner_sees_the_audit_log(): void
    {
        $log = $this->log(null, 'login_failed');

        $this->get(route('platform.audit.index'))->assertNotFound();

        foreach ([PlatformAdmin::factory()->finance()->create(), PlatformAdmin::factory()->support()->create()] as $admin) {
            $this->actingAs($admin, 'platform');
            $this->get(route('platform.audit.index'))->assertForbidden();
            $this->get(route('platform.audit.show', $log))->assertForbidden();
            $this->get(route('platform.dashboard'))->assertDontSee(route('platform.audit.index'), false);
        }

        $this->actingAs(PlatformAdmin::factory()->create(), 'platform')->get(route('platform.audit.index'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('Tentativa de login recusada');
    }

    public function test_filters_by_user_action_subject_and_period(): void
    {
        $owner = PlatformAdmin::factory()->create(['name' => 'Ana Dona']);
        $support = PlatformAdmin::factory()->support()->create(['name' => 'Beto Suporte']);
        $customer = Customer::factory()->create();
        $raffle = Raffle::factory()->create();

        $blocked = $this->log($support, 'customer.blocked', ['subject_type' => $customer->getMorphClass(), 'subject_id' => $customer->id, 'created_at' => now()->subDays(10)]);
        $suspended = $this->log($owner, 'raffle.suspended', ['subject_type' => $raffle->getMorphClass(), 'subject_id' => $raffle->id, 'created_at' => now()->subDays(2)]);
        $failed = $this->log(null, 'login_failed', ['created_at' => now()]);

        $this->actingAs($owner, 'platform');
        $see = fn (array $query) => $this->get(route('platform.audit.index', $query))->assertOk();

        $see(['admin' => $support->id])->assertSee(route('platform.audit.show', $blocked), false)
            ->assertDontSee(route('platform.audit.show', $suspended), false)
            ->assertDontSee(route('platform.audit.show', $failed), false);

        $see(['admin' => 'system'])->assertSee(route('platform.audit.show', $failed), false)
            ->assertDontSee(route('platform.audit.show', $blocked), false);

        $see(['action' => 'raffle.suspended'])->assertSee(route('platform.audit.show', $suspended), false)
            ->assertDontSee(route('platform.audit.show', $blocked), false);

        $see(['subject' => $customer->getMorphClass()])->assertSee(route('platform.audit.show', $blocked), false)
            ->assertDontSee(route('platform.audit.show', $suspended), false);

        $see(['from' => now()->subDays(3)->format('Y-m-d'), 'to' => now()->subDay()->format('Y-m-d')])
            ->assertSee(route('platform.audit.show', $suspended), false)
            ->assertDontSee(route('platform.audit.show', $blocked), false)
            ->assertDontSee(route('platform.audit.show', $failed), false);

        // Datas invertidas são trocadas; valores desconhecidos são ignorados (sem erro, sem filtro)
        $see(['from' => now()->subDay()->format('Y-m-d'), 'to' => now()->subDays(3)->format('Y-m-d')])
            ->assertSee(route('platform.audit.show', $suspended), false)
            ->assertDontSee(route('platform.audit.show', $failed), false);
        $see(['action' => 'nao.existe', 'subject' => 'App\\Models\\Nada', 'admin' => 'abc', 'from' => '2026-02-31'])
            ->assertSee(route('platform.audit.show', $blocked), false)
            ->assertSee(route('platform.audit.show', $failed), false);

        $see(['action' => 'customer.blocked', 'admin' => $owner->id])->assertSee('Nenhum registro com estes filtros');

        // Selects montados com o que existe, rótulos traduzidos
        $see([])->assertSee('<option value="customer.blocked">Dono bloqueado</option>', false)
            ->assertSee('Beto Suporte')
            ->assertSee('Dono de rifa');
    }

    public function test_detail_shows_before_and_after(): void
    {
        $owner = PlatformAdmin::factory()->create(['name' => 'Ana Dona']);
        $log = $this->log($owner, 'settings.updated', [
            'changes' => ['before' => ['price_per_number' => '0.10', 'support_url' => null], 'after' => ['price_per_number' => '0.20', 'section' => 'fees'], 'reason' => '<b>teste</b> {{x}}'],
            'ip' => '10.0.0.9',
        ]);

        $this->actingAs($owner, 'platform')->get(route('platform.audit.show', $log))
            ->assertOk()
            ->assertSee('Registro #'.$log->id)
            ->assertSee('Configurações alteradas')
            ->assertSee('Antes e depois')
            ->assertSee('<tr class="is-changed">', false)
            ->assertSee('<del>0.10</del>', false)
            ->assertSee('<ins>0.20</ins>', false)
            ->assertSee('<ins>fees</ins>', false)
            ->assertSee('10.0.0.9')
            ->assertSee('&lt;b&gt;teste&lt;/b&gt;', false)
            ->assertDontSee('<b>teste</b>', false);

        $this->get(route('platform.audit.show', 999999))->assertNotFound();
    }

    public function test_dotted_action_keys_are_translated_everywhere(): void
    {
        foreach (array_keys(__('platform.audit.actions')) as $action) {
            $this->assertNotSame($action, PlatformAudit::label($action), $action);
        }
        $this->assertSame('Dono bloqueado', PlatformAudit::label('customer.blocked'));
        $this->assertSame('Comando agendado rodado manualmente', PlatformAudit::label('operations.command_run'));
        $this->assertSame('acao.desconhecida', PlatformAudit::label('acao.desconhecida'));

        app()->setLocale('en');
        $this->assertSame('Owner blocked', PlatformAudit::label('customer.blocked'));
        $this->assertSame('Failed job retried', PlatformAudit::label('operations.failed_job_retried'));
        app()->setLocale('pt_BR');

        $owner = PlatformAdmin::factory()->create();
        $customer = Customer::factory()->create();
        $raffle = Raffle::factory()->for($customer)->create();
        $this->log($owner, 'customer.blocked', ['subject_type' => $customer->getMorphClass(), 'subject_id' => $customer->id]);
        $this->log($owner, 'raffle.suspended', ['subject_type' => $raffle->getMorphClass(), 'subject_id' => $raffle->id]);

        $this->actingAs($owner, 'platform');
        $this->get(route('platform.customers.show', $customer))->assertOk()
            ->assertSee('Dono bloqueado')
            ->assertDontSee('customer.blocked');
        $this->get(route('platform.raffles.show', $raffle))->assertOk()
            ->assertSee('Rifa suspensa')
            ->assertDontSee('raffle.suspended');

        $this->withHeader('Accept-Language', 'en')->get(route('platform.audit.index'))->assertOk()
            ->assertSee('Owner blocked')
            ->assertSee('Raffle suspended');
    }
}
