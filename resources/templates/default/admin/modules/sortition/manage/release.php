<section class="adm-card adm-manage-release" aria-labelledby="adm-manage-release-title">
  <header class="adm-manage-release__head">
    <span class="adm-release__icon" aria-hidden="true"><i class="bi bi-rocket-takeoff"></i></span>
    <div>
      <h2 class="adm-manage-release__title" id="adm-manage-release-title">{{t:admin.manage.release.title}}</h2>
      <p class="adm-manage-release__text">{{t:admin.manage.release.text}}</p>
    </div>
  </header>

  <dl class="adm-manage-release__facts">
    <div><dt>{{t:admin.manage.release.numbers}}</dt><dd class="adm-num">{{numbers}}</dd></div>
    <div><dt>{{t:admin.manage.release.price}}</dt><dd class="adm-num">{{price}}</dd></div>
    <div><dt>{{t:admin.manage.release.potential}}</dt><dd class="adm-num">{{potential}}</dd></div>
    <div class="is-fee"><dt>{{t:admin.manage.release.fee}}</dt><dd class="adm-num">{{fee}}</dd></div>
  </dl>

  <ol class="adm-steps">
    {{steps}}
  </ol>
</section>
