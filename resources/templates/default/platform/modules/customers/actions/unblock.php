<details class="adm-action" open>
  <summary class="adm-action__summary"><i class="bi bi-unlock" aria-hidden="true"></i>{{t:platform.customers.unblock.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.customers.unblock.confirm_title}}" data-confirm-text="{{t:platform.customers.unblock.confirm_text}}" data-confirm-ok="{{t:platform.customers.unblock.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
    <div class="adm-field">
      <label class="adm-label" for="unblock-reason">{{t:platform.customers.reason.label_optional}}</label>
      <textarea name="reason" id="unblock-reason" class="adm-input" rows="2" maxlength="500"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-unlock" aria-hidden="true"></i>{{t:platform.customers.unblock.submit}}</button>
  </form>
</details>
