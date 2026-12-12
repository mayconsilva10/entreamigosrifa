<form method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.team.actions.link_title}}" data-confirm-text="{{t:platform.team.actions.link_text}}" data-confirm-ok="{{label}}"
      @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
  <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm"><i class="bi bi-envelope" aria-hidden="true"></i>{{label}}</button>
</form>
