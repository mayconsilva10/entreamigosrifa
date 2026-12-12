<details class="adm-action">
  <summary class="adm-action__summary adm-action__summary--danger"><i class="bi bi-flag" aria-hidden="true"></i>{{t:platform.raffles.finish.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.raffles.finish.confirm_title}}" data-confirm-text="{{t:platform.raffles.finish.confirm_text}}" data-confirm-ok="{{t:platform.raffles.finish.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
    <p class="adm-hint">{{t:platform.raffles.finish.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="finish-reason">{{t:platform.raffles.reason.label}}</label>
      <textarea name="reason" id="finish-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.raffles.reason.placeholder}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--danger adm-btn--sm"><i class="bi bi-flag" aria-hidden="true"></i>{{t:platform.raffles.finish.submit}}</button>
  </form>
</details>
