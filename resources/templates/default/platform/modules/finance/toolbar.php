<form class="adm-toolbar" action="{{action}}" method="get" role="search" x-data>
  {{status}}
  <div class="adm-toolbar__row">
    <div class="adm-toolbar__search">
      <label class="visually-hidden" for="adm-finance-q">{{t:platform.finance.toolbar.search_label}}</label>
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="adm-finance-q" name="q" class="adm-input" value="{{q}}" placeholder="{{t:platform.finance.toolbar.search_placeholder}}" autocomplete="off" maxlength="100"
             @input.debounce.500ms="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-finance-from">{{t:platform.finance.toolbar.from}}</label>
      <input type="date" id="adm-finance-from" name="from" class="adm-input" value="{{from}}" @change="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-finance-to">{{t:platform.finance.toolbar.to}}</label>
      <input type="date" id="adm-finance-to" name="to" class="adm-input" value="{{to}}" @change="$el.form.requestSubmit()">
    </div>
    <div class="adm-toolbar__sort">
      <label class="adm-toolbar__label" for="adm-finance-gateway">{{t:platform.finance.toolbar.gateway}}</label>
      <select id="adm-finance-gateway" name="gateway" class="adm-input adm-select" @change="$el.form.requestSubmit()">{{gateways}}</select>
    </div>
    <button type="submit" class="adm-btn adm-btn--secondary"><i class="bi bi-funnel" aria-hidden="true"></i>{{t:platform.finance.toolbar.submit}}</button>
  </div>
  <div class="adm-toolbar__row">
    <nav class="adm-chips" aria-label="{{t:platform.finance.toolbar.filters}}">{{chips}}</nav>
    {{clear}}
  </div>
</form>
