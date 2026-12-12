<section class="adm-card adm-fsection" aria-labelledby="sec-gw-{{key}}">
  <header class="adm-fsection__head">
    <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-bank"></i></span>
    <div>
      <h2 class="adm-fsection__title" id="sec-gw-{{key}}">{{label}}</h2>
      <p class="adm-hint">{{subtitle}}</p>
    </div>
    <div class="adm-fsection__aside">{{state}}</div>
  </header>
  {{warning}}
  {{body}}
</section>
<form id="gw-disconnect-{{key}}" action="/admin/customer/gateways/{{key}}/disconnect" method="post" hidden></form>
<form id="gw-disconnect-confirm-{{key}}" action="/admin/customer/gateways/{{key}}/disconnect" method="post" hidden><input type="hidden" name="confirm" value="1"></form>
