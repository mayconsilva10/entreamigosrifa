<article class="adm-pgw{{active_class}}" id="adm-pgw-{{key}}" aria-labelledby="adm-pgw-{{key}}-title">
  <div class="adm-pgw__row">
    <div class="adm-pgw__id">
      <span class="adm-pgw__logo" aria-hidden="true"><i class="bi bi-bank"></i></span>
      <div class="adm-pgw__name-wrap">
        <h3 class="adm-pgw__name" id="adm-pgw-{{key}}-title">{{label}} {{badge}}</h3>
        <p class="adm-pgw__meta">{{meta}}</p>
      </div>
    </div>
    <div class="adm-pgw__account">{{account}}</div>
    {{actions}}
  </div>
  {{webhook_status}}
  <details class="adm-pgw__setup">
    <summary class="adm-pgw__toggle"><i class="bi bi-key" aria-hidden="true"></i>{{connect_label}}<i class="bi bi-chevron-down adm-pgw__chevron" aria-hidden="true"></i></summary>
    <form method="post" action="{{connect_action}}" class="adm-pgw__form" autocomplete="off">
      <div class="adm-pgw__fields">
        {{fields}}
      </div>
      {{webhook}}
      {{connect_hint}}
      <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-plug" aria-hidden="true"></i>{{submit_label}}</button>
    </form>
  </details>
</article>
