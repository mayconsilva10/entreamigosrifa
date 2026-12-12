{{header}}
<section class="adm-card adm-dash__section" aria-labelledby="adm-health-title">
  <header class="adm-section-head">
    <h2 class="adm-section-head__title" id="adm-health-title"><i class="bi bi-activity" aria-hidden="true"></i>{{t:platform.operations.health.title}}</h2>
    {{count}}
  </header>
  <ul class="adm-attention adm-op-health">{{items}}</ul>
</section>
<div class="adm-dash">
  <div class="adm-dash__main">
    {{logs}}
  </div>
  <aside class="adm-dash__aside" aria-label="{{t:platform.operations.aside}}">
    {{failed_jobs}}
  </aside>
</div>
