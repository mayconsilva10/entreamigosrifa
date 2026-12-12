<details class="adm-action">
  <summary class="adm-action__summary"><i class="bi bi-key" aria-hidden="true"></i>{{t:platform.customers.password.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.customers.password.confirm_title}}" data-confirm-text="{{t:platform.customers.password.hint}}" data-confirm-ok="{{t:platform.customers.password.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
    <p class="adm-hint">{{t:platform.customers.password.hint}} <strong>{{email}}</strong></p>
    <button type="submit" class="adm-btn adm-btn--secondary adm-btn--sm"><i class="bi bi-envelope" aria-hidden="true"></i>{{t:platform.customers.password.submit}}</button>
  </form>
</details>
