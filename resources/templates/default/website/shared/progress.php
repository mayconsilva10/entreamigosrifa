<!-- Barra de progresso das vendas (some quando a rifa desliga show_progress) -->
<div class="rf-progress-wrap">
    <div class="rf-progress" role="progressbar" aria-label="{{t:raffle.sold_numbers_aria}}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{soldPercent}}">
        <div class="rf-progress__bar" style="width: {{soldPercent}}%"></div>
    </div>
    <p class="rf-progress__label">{{t!:raffle.sold_summary}}{{raisedSuffix}}</p>
</div>
