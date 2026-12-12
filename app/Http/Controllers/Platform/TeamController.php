<?php

namespace App\Http\Controllers\Platform;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Services\Platform\PlatformTeam;
use App\Support\AdminUi;
use App\Support\LegacyView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Equipe da gestão (só Owner, Gate platform.team.manage): lista, convite (usuário + link de senha de uso único, 24 h),
 * mudança de papel, desativar/reativar e reenviar link. Regra do último Owner em PlatformTeam / PlatformAdmin.
 * Toda escrita é auditada em PlatformTeam (team.*).
 */
class TeamController extends PlatformController
{
    public function __construct(private PlatformTeam $team) {}

    public function index(): string
    {
        $members = $this->team->members();
        $activeOwners = $members->filter(fn (PlatformAdmin $member) => $member->isOwner() && ! $member->isDisabled())->count();

        $rows = '';
        foreach ($members as $member) {
            $rows .= $this->row($member, $activeOwners);
        }

        $content = LegacyView::render('platform/modules/team/index', [
            'header' => LegacyView::render('admin/components/page_header', [
                'breadcrumb' => '',
                'title' => e(__('platform.nav.team')),
                'subtitle' => '<p class="adm-page-header__subtitle">'.e(__('platform.team.subtitle')).'</p>',
                'actions' => '',
            ]),
            'count' => '<span class="adm-count">'.AdminUi::integer($members->count()).'</span>',
            'rows' => $rows,
            'invite' => LegacyView::render('platform/modules/team/invite', [
                'action' => e(route('platform.team.invite')),
                'name' => e((string) old('name', '')),
                'email' => e((string) old('email', '')),
                'roles' => $this->roleOptions(PlatformRole::tryFrom((string) old('role')) ?? PlatformRole::Support),
            ]),
        ]);

        return $this->panel(__('platform.nav.team'), $content, 'team');
    }

    public function invite(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->only(['name', 'email', 'role']), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190', Rule::unique('platform_admins', 'email')],
            'role' => ['required', Rule::enum(PlatformRole::class)],
        ], [
            'email.unique' => __('platform.team.flash.email_taken'),
        ]);

        if ($validator->fails()) {
            return redirect()->route('platform.team.index')
                ->withInput($request->only(['name', 'email', 'role']))
                ->with('toast', ['danger', (string) $validator->errors()->first()]);
        }

        $data = $validator->validated();
        $admin = $this->team->invite(trim($data['name']), trim($data['email']), PlatformRole::from($data['role']));

        return $this->back('success', __('platform.team.flash.invited', ['email' => $admin->email]));
    }

    public function updateRole(Request $request, int $member): RedirectResponse
    {
        $role = PlatformRole::tryFrom((string) $request->input('role'));
        if ($role === null) {
            return $this->back('danger', __('platform.team.flash.invalid_role'));
        }

        return $this->result($this->team->changeRole($this->admin(), $this->member($member), $role), 'role_changed');
    }

    public function disable(int $member): RedirectResponse
    {
        return $this->result($this->team->disable($this->admin(), $this->member($member)), 'disabled');
    }

    public function enable(int $member): RedirectResponse
    {
        return $this->result($this->team->enable($this->member($member)), 'enabled');
    }

    public function resendLink(int $member): RedirectResponse
    {
        $admin = $this->member($member);
        if ($admin->isDisabled()) {
            return $this->back('danger', __('platform.team.flash.link_disabled'));
        }

        $this->team->resendLink($admin);

        return $this->back('success', __('platform.team.flash.link_sent', ['email' => $admin->email]));
    }

    private function member(int $id): PlatformAdmin
    {
        return PlatformAdmin::query()->findOrFail($id);
    }

    /** @param  'ok'|'unchanged'|'self'|'last_owner'  $status */
    private function result(string $status, string $success): RedirectResponse
    {
        return $status === 'ok'
            ? $this->back('success', __('platform.team.flash.'.$success))
            : $this->back('danger', __('platform.team.flash.'.$status));
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->route('platform.team.index')->with('toast', [$type, $message]);
    }

    private function roleOptions(PlatformRole $selected): string
    {
        $options = '';
        foreach (PlatformRole::cases() as $role) {
            $options .= '<option value="'.$role->value.'"'.($role === $selected ? ' selected' : '').'>'.e($role->label()).'</option>';
        }

        return $options;
    }

    private function row(PlatformAdmin $member, int $activeOwners): string
    {
        $isSelf = $member->is($this->admin());
        $isLastOwner = $member->isOwner() && ! $member->isDisabled() && $activeOwners <= 1;
        $datetime = __('common.datetime_format');

        [$status, $label] = match (true) {
            $member->isDisabled() => ['rejected', __('platform.team.status.disabled')],
            $member->isPendingInvitation() => ['pending', __('platform.team.status.pending')],
            default => ['paid', __('platform.team.status.active')],
        };

        $tags = ($isSelf ? ' <span class="adm-tag">'.e(__('platform.team.you')).'</span>' : '')
            .($isLastOwner ? '<span class="adm-cell-sub">'.e(__('platform.team.last_owner')).'</span>' : '');

        $role = $isSelf || $isLastOwner
            ? e($member->role->label())
            : LegacyView::render('platform/modules/team/role_form', [
                'action' => e(route('platform.team.role', $member->id)),
                'id' => 'team-role-'.$member->id,
                'label' => e(__('platform.team.role_for', ['name' => $member->name])),
                'roles' => $this->roleOptions($member->role),
            ]);

        $actions = '';
        if (! $isSelf) {
            if (! $member->isDisabled()) {
                $actions .= LegacyView::render('platform/modules/team/link_form', [
                    'action' => e(route('platform.team.link', $member->id)),
                    'label' => e(__($member->isPendingInvitation() ? 'platform.team.actions.resend_invite' : 'platform.team.actions.reset_link')),
                ]);
            }

            if ($member->isDisabled()) {
                $actions .= LegacyView::render('platform/modules/team/enable_form', ['action' => e(route('platform.team.enable', $member->id))]);
            } elseif (! $isLastOwner) {
                $actions .= LegacyView::render('platform/modules/team/disable_form', ['action' => e(route('platform.team.disable', $member->id))]);
            }
        }

        return '<tr>'
            .'<td data-label="'.e(__('platform.team.table.member')).'"><strong>'.self::text($member->name).'</strong>'.$tags
            .'<span class="adm-cell-sub">'.self::text($member->email).'</span></td>'
            .'<td data-label="'.e(__('platform.team.table.role')).'">'.$role.'</td>'
            .'<td data-label="'.e(__('platform.team.table.status')).'">'.AdminUi::badge($status, $label).'</td>'
            .'<td class="adm-num" data-label="'.e(__('platform.team.table.last_login')).'">'
            .e($member->last_login_at?->translatedFormat($datetime) ?? '—')
            .($member->last_login_ip ? '<span class="adm-cell-sub">'.e($member->last_login_ip).'</span>' : '').'</td>'
            .'<td data-label="'.e(__('platform.team.table.actions')).'"><div class="adm-team__actions">'.$actions.'</div></td>'
            .'</tr>';
    }

    /** Texto do usuário: escapado e sem "{{" (não vira variável de outra view do LegacyView). */
    private static function text(string $value): string
    {
        return str_replace('{{', '{&#123;', e($value));
    }
}
