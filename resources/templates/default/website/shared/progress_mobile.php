<!-- Barra de progresso do layout mobile (mesmo formato do celular de demonstração da home) -->
<div class="rf-progress-wrap rf-m-progress">
    <div class="rf-progress" role="progressbar" aria-label="{{t:raffle.sold_numbers_aria}}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{soldPercent}}">
        <div class="rf-progress__bar" style="width: {{soldPercent}}%"></div>
    </div>
    <p class="rf-m-progress__stats">
        <span><strong>{{soldPercent}}%</strong> {{t:raffle.mobile_sold}}</span>
        <span class="rf-m-progress__right">{{progressRight}}</span>
    </p>
</div>
