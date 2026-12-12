<form method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.customers.impersonate.confirm_title}}" data-confirm-text="{{t:platform.customers.impersonate.confirm_text}}" data-confirm-ok="{{t:platform.customers.impersonate.submit}}"
      @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
  <button type="submit" class="adm-btn adm-btn--secondary"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>{{t:platform.customers.impersonate.submit}}</button>
</form>
