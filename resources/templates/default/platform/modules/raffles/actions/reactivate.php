<details class="adm-action" open>
  <summary class="adm-action__summary"><i class="bi bi-play-circle" aria-hidden="true"></i>{{t:platform.raffles.reactivate.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data data-confirm-title="{{t:platform.raffles.reactivate.confirm_title}}" data-confirm-text="{{t:platform.raffles.reactivate.confirm_text}}" data-confirm-ok="{{t:platform.raffles.reactivate.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
    <div class="adm-field">
      <label class="adm-label" for="reactivate-reason">{{t:platform.raffles.reason.label_optional}}</label>
      <textarea name="reason" id="reactivate-reason" class="adm-input" rows="2" maxlength="500"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-play-circle" aria-hidden="true"></i>{{t:platform.raffles.reactivate.submit}}</button>
  </form>
</details>
