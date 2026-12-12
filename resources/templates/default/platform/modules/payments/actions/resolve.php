<details class="adm-action">
  <summary class="adm-action__summary"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{t:platform.payments.resolve.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.payments.resolve.confirm_title}}" data-confirm-text="{{t:platform.payments.resolve.confirm_text}}" data-confirm-ok="{{t:platform.payments.resolve.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
    <p class="adm-hint">{{t:platform.payments.resolve.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="resolve-reason">{{t:platform.raffles.reason.label}}</label>
      <textarea name="reason" id="resolve-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.payments.resolve.placeholder}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{t:platform.payments.resolve.submit}}</button>
  </form>
</details>
