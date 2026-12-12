<details class="adm-action">
  <summary class="adm-action__summary adm-action__summary--danger"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>{{t:platform.finance.refund.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.finance.refund.confirm_title}}" data-confirm-text="{{t:platform.finance.refund.confirm_text}}" data-confirm-ok="{{t:platform.finance.refund.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
    <p class="adm-hint">{{t:platform.finance.refund.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="refund-reason">{{t:platform.raffles.reason.label}}</label>
      <textarea name="reason" id="refund-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.finance.refund.placeholder}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--danger adm-btn--sm"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>{{t:platform.finance.refund.submit}}</button>
  </form>
</details>
