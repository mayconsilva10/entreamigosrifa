<div class="st-phone" x-data="phone('{{source}}')" :class="soldOut && 'is-sold-out'">
  <div class="st-phone__notch" aria-hidden="true"></div>
  <div class="st-phone__screen">
    <div class="st-phone__cover" aria-hidden="true">
      <i class="bi" :class="coverIcon"></i>
    </div>
    <div class="st-phone__body">
      <span class="st-phone__tag">{{t:site.phone.tag}}</span>
      <p class="st-phone__title" x-text="screenTitle"></p>
      <p class="st-phone__price"><strong class="is-num" x-text="money(screenPrice)"></strong> {{t:site.phone.per_number}}</p>

      <div class="st-phone__progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="percent">
        <span :style="`width:${percent}%`"></span>
      </div>
      <div class="st-phone__stats">
        <span><strong class="is-num" x-text="`${percent}%`"></strong> {{t:site.phone.sold}}</span>
        <span><strong class="is-num" x-text="money(raised)"></strong> {{t:site.phone.raised}}</span>
      </div>

      <ol class="st-phone__grid" aria-hidden="true">
        <template x-for="cell in cells" :key="cell.n">
          <li :class="cell.sold && 'is-sold'" x-text="cell.label"></li>
        </template>
        <li class="st-phone__more" x-show="hidden > 0" x-text="moreLabel"></li>
      </ol>

      <span class="st-phone__cta">{{t:site.phone.cta}}</span>
      <span class="st-phone__pix"><i class="bi bi-qr-code" aria-hidden="true"></i>{{t:site.phone.pix}}</span>
    </div>

    <div class="st-phone__toasts" aria-hidden="true">
      <template x-for="toast in toasts" :key="toast.id">
        <div class="st-toast" x-transition:enter="st-toast--enter" x-transition:enter-start="st-toast--from" x-transition:leave="st-toast--leave" x-transition:leave-end="st-toast--from">
          <i class="bi bi-check-circle-fill"></i><span x-text="toast.text"></span>
        </div>
      </template>
    </div>
    <div class="st-phone__done" x-show="soldOut" x-transition.opacity aria-hidden="true">
      <i class="bi bi-trophy-fill"></i><span x-text="$t('sold_out')"></span>
    </div>
  </div>
</div>
