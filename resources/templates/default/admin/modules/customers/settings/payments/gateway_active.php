<section class="adm-card adm-fsection" aria-labelledby="sec-gw-active">
  <header class="adm-fsection__head">
    <span class="adm-fsection__icon" aria-hidden="true"><i class="bi bi-arrow-left-right"></i></span>
    <div>
      <h2 class="adm-fsection__title" id="sec-gw-active">{{t:admin.settings.gateways.active_title}}</h2>
      <p class="adm-hint">{{t:admin.settings.gateways.active_subtitle}}</p>
    </div>
  </header>
  <form action="/admin/customer/gateways/active" method="post">
    <fieldset class="adm-gw-options">
      <legend class="adm-sr-only">{{t:admin.settings.gateways.active_title}}</legend>
      {{options}}
    </fieldset>
    {{empty}}
    <div class="adm-formbar adm-gw-key__bar">
      <button type="submit" class="adm-btn adm-btn--primary" {{disabled}}><i class="bi bi-check2" aria-hidden="true"></i><span>{{t:admin.settings.gateways.active_save}}</span></button>
    </div>
  </form>
</section>
