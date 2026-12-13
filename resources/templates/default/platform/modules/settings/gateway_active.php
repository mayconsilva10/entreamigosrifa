<form method="post" action="{{action}}" class="adm-pgw__selector" x-data data-confirm-title="{{t:platform.settings.gateways.active.confirm_title}}" data-confirm-text="{{confirm_text}}" data-confirm-ok="{{t:platform.settings.gateways.active.submit}}"
      @submit.prevent="if ($el.elements.gateway.value === $el.dataset.current || await $store.confirm.ask({ title: $el.dataset.confirmTitle, message: $el.dataset.confirmText, confirmLabel: $el.dataset.confirmOk })) $el.submit()" data-current="{{current}}">
  <label class="adm-label" for="adm-pgw-active">{{t:platform.settings.gateways.active.label}}</label>
  <div class="adm-pgw__selector-row">
    <select class="adm-input adm-select" name="gateway" id="adm-pgw-active" required aria-describedby="adm-pgw-active-hint">{{options}}</select>
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i>{{t:platform.settings.gateways.active.submit}}</button>
  </div>
  <span class="adm-hint" id="adm-pgw-active-hint"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{t:platform.settings.gateways.active.switch_short}}</span>
</form>
