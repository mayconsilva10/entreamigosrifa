<form method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.coupons.actions.disable_title}}" data-confirm-text="{{t:platform.coupons.actions.disable_text}}" data-confirm-ok="{{t:platform.coupons.actions.disable}}"
      @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
  <button type="submit" class="adm-btn adm-btn--ghost adm-btn--sm"><i class="bi bi-slash-circle" aria-hidden="true"></i>{{t:platform.coupons.actions.disable}}</button>
</form>
