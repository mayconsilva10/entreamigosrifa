<form class="adm-settings-form" action="/admin/customer/setPayments" method="post" data-adm-submit>
  {{pix}}

  <div class="adm-formbar">
    <button type="submit" class="adm-btn adm-btn--primary"><i class="bi bi-check2" aria-hidden="true"></i><span>{{t:admin.settings.save}}</span></button>
  </div>
</form>

<div class="adm-gw-list">
  {{mercado_pago}}
  {{gateway_list}}
</div>

<form id="mp-disconnect" action="/admin/customer/mercadopago/disconnect" method="post" hidden></form>
<form id="mp-disconnect-confirm" action="/admin/customer/mercadopago/disconnect" method="post" hidden><input type="hidden" name="confirm" value="1"></form>
