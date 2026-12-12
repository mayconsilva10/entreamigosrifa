<details class="adm-action">
  <summary class="adm-action__summary adm-action__summary--danger"><i class="bi bi-plug" aria-hidden="true"></i>{{t:platform.customers.disconnect.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.customers.disconnect.confirm_title}}" data-confirm-text="{{t:platform.customers.disconnect.confirm_text}}" data-confirm-ok="{{t:platform.customers.disconnect.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
    <p class="adm-hint">{{t:platform.customers.disconnect.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="disconnect-reason">{{t:platform.customers.reason.label}}</label>
      <textarea name="reason" id="disconnect-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.customers.reason.placeholder}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--danger adm-btn--sm"><i class="bi bi-plug" aria-hidden="true"></i>{{t:platform.customers.disconnect.submit}}</button>
  </form>
</details>
