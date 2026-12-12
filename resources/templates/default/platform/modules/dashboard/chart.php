<section class="adm-card adm-dash__section" aria-labelledby="adm-revenue-chart-title">
  <header class="adm-section-head">
    <h2 class="adm-section-head__title" id="adm-revenue-chart-title"><i class="bi bi-bar-chart" aria-hidden="true"></i>{{t:platform.dashboard.chart.title}}</h2>
    <span class="adm-bars__total">{{total}}</span>
  </header>
  <ol class="adm-bars" style="--bars: {{count}}" aria-label="{{t:platform.dashboard.chart.label}}">
    {{bars}}
  </ol>
  <div class="adm-bars__axis" aria-hidden="true"><span>{{from}}</span><span>{{to}}</span></div>
</section>
