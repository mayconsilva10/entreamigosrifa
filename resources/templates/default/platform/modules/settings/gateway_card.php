<article class="adm-pgw" id="adm-pgw-{{key}}" aria-labelledby="adm-pgw-{{key}}-title">
  <header class="adm-pgw__head">
    <h3 class="adm-pform__title" id="adm-pgw-{{key}}-title"><i class="bi bi-bank" aria-hidden="true"></i>{{label}}</h3>
    {{badge}}
  </header>
  <dl class="adm-dl">
    {{facts}}
  </dl>
  {{webhook}}
  <form method="post" action="{{connect_action}}" class="adm-pform" autocomplete="off">
    {{fields}}
    {{connect_hint}}
    <button type="submit" class="adm-btn adm-btn--primary adm-btn--sm"><i class="bi bi-plug" aria-hidden="true"></i>{{connect_label}}</button>
  </form>
  {{actions}}
</article>
