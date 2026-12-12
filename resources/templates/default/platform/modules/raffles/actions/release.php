<details class="adm-action" open>
  <summary class="adm-action__summary"><i class="bi bi-unlock" aria-hidden="true"></i>{{t:platform.raffles.release.title}}</summary>
  <form class="adm-action__form" method="post" action="{{action}}" x-data="{ kind: 'courtesy' }" data-confirm-title="{{t:platform.raffles.release.confirm_title}}" data-confirm-text="{{t:platform.raffles.release.confirm_text}}" data-confirm-ok="{{t:platform.raffles.release.submit}}"
        @submit.prevent="if (await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()">
    <p class="adm-hint">{{t:platform.raffles.release.hint}} <strong>{{fee}}</strong></p>
    <fieldset class="adm-field">
      <legend class="adm-label">{{t:platform.raffles.release.kind}}</legend>
      <label class="adm-radio"><input type="radio" name="kind" value="courtesy" x-model="kind" checked> {{t:platform.raffles.release.kind_courtesy}}</label>
      <label class="adm-radio"><input type="radio" name="kind" value="external" x-model="kind"> {{t:platform.raffles.release.kind_external}}</label>
    </fieldset>
    <div class="adm-field" x-show="kind === 'external'" x-cloak>
      <label class="adm-label" for="release-amount">{{t:platform.raffles.release.amount}}</label>
      <input type="text" name="amount" id="release-amount" class="adm-input" inputmode="decimal" maxlength="12" :required="kind === 'external'" placeholder="0,00">
    </div>
    <div class="adm-field">
      <label class="adm-label" for="release-reason">{{t:platform.raffles.reason.label}}</label>
      <textarea name="reason" id="release-reason" class="adm-input" rows="2" minlength="3" maxlength="500" required placeholder="{{t:platform.raffles.reason.placeholder}}"></textarea>
    </div>
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-unlock" aria-hidden="true"></i>{{t:platform.raffles.release.submit}}</button>
  </form>
</details>
