<form method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.settings.gateways.disconnect.confirm_title}}" data-confirm-text="{{t:platform.settings.gateways.disconnect.confirm_text}}" data-confirm-ok="{{t:platform.settings.gateways.disconnect.submit}}"
      @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
  <button type="submit" class="adm-btn adm-btn--danger adm-btn--sm"><i class="bi bi-x-circle" aria-hidden="true"></i>{{t:platform.settings.gateways.disconnect.submit}}</button>
</form>
