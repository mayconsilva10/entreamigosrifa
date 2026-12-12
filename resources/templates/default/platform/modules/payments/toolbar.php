<form class="adm-toolbar" action="{{action}}" method="get" role="search" x-data>
  {{hidden}}
  {{scope}}
  <div class="adm-toolbar__row">
    <div class="adm-toolbar__search">
      <label class="visually-hidden" for="adm-payments-q">{{t:platform.payments.toolbar.search_label}}</label>
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="adm-payments-q" name="q" class="adm-input" value="{{q}}" placeholder="{{t:platform.payments.toolbar.search_placeholder}}" autocomplete="off" maxlength="100"
             @input.debounce.500ms="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-payments-method">{{t:platform.payments.toolbar.method}}</label>
      <select id="adm-payments-method" name="method" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{methods}}</select>
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-payments-gateway">{{t:platform.payments.toolbar.gateway}}</label>
      <select id="adm-payments-gateway" name="gateway" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{gateways}}</select>
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-payments-from">{{t:platform.payments.toolbar.from}}</label>
      <input type="date" id="adm-payments-from" name="from" class="adm-input" value="{{from}}" @change="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-payments-to">{{t:platform.payments.toolbar.to}}</label>
      <input type="date" id="adm-payments-to" name="to" class="adm-input" value="{{to}}" @change="$el.form.requestSubmit()">
    </div>
    <button type="submit" class="adm-btn adm-btn--secondary"><i class="bi bi-funnel" aria-hidden="true"></i>{{t:platform.payments.toolbar.submit}}</button>
  </div>
  <div class="adm-toolbar__row">
    <nav class="adm-chips" aria-label="{{t:platform.payments.toolbar.filters}}">{{chips}}</nav>
    {{clear}}
  </div>
</form>
