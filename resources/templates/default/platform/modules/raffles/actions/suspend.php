<details class="adm-action">
  <summary class="adm-action__summary adm-action__summary--danger"><i class="bi bi-pause-circle" aria-hidden="true"></i>{{t:platform.raffles.suspend.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.raffles.suspend.confirm_title}}" data-confirm-text="{{t:platform.raffles.suspend.confirm_text}}" data-confirm-ok="{{t:platform.raffles.suspend.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk, danger: true })) $el.submit()">
    <p class="adm-hint">{{t:platform.raffles.suspend.hint}}</p>
    <div class="adm-field">
      <label class="adm-label" for="suspend-reason">{{t:platform.raffles.reason.label}}</label>
      <textarea name="reason" id="suspend-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.raffles.reason.placeholder_owner}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--danger adm-btn--sm"><i class="bi bi-pause-circle" aria-hidden="true"></i>{{t:platform.raffles.suspend.submit}}</button>
  </form>
</details>
