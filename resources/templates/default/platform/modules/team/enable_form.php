<form method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.team.actions.enable_title}}" data-confirm-text="{{t:platform.team.actions.enable_text}}" data-confirm-ok="{{t:platform.team.actions.enable}}"
      @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
  <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm"><i class="bi bi-person-check" aria-hidden="true"></i>{{t:platform.team.actions.enable}}</button>
</form>
