        <!-- Modo Surpresinha (o sistema escolhe) -->
        <div id="rf-panel-lucky" class="rf-panel rf-panel--lucky" {{luckyPanelAria}}>
            <p class="rf-panel__hint">{{luckyHint}}</p>
            <template x-if="canLucky">
                <div>
                    <div class="rf-packs" role="radiogroup" aria-label="{{t:raffle_js.packs_aria}}">
                        <template x-for="size in packs" :key="size">
                            <button type="button" role="radio" class="rf-pack" :class="{ 'is-active': qty === size }" :aria-checked="qty === size" @click="qty = size">
                                <span class="rf-pack__tag" x-show="size === popularPack" x-text="$t('pack_popular')"></span>
                                <strong x-text="$tc('numbers_count', size)"></strong>
                                <span class="rf-pack__price" x-text="price(size)"></span>
                            </button>
                        </template>
                    </div>
                    <div class="rf-stepper">
                        <button type="button" class="rf-stepper__btn" @click="setQty(qty - 1)" :disabled="qty <= minQty" aria-label="{{t:raffle_js.qty_less}}"><i class="bi bi-dash-lg" aria-hidden="true"></i></button>
                        <label for="rf-qty" class="rf-sr-only">{{t:raffle_js.qty_label}}</label>
                        <input id="rf-qty" type="number" inputmode="numeric" :min="minQty" :max="cap" class="rf-input rf-stepper__input" :value="qty" @change="setQty($event.target.value); $event.target.value = qty">
                        <button type="button" class="rf-stepper__btn" @click="setQty(qty + 1)" :disabled="qty >= cap" aria-label="{{t:raffle_js.qty_more}}"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>
                    </div>
                    <button type="button" class="rf-btn rf-btn--block rf-lucky__go" @click="takeLucky()">
                        <span aria-hidden="true">🎲</span> <span x-text="luckyLabel"></span>
                    </button>
                </div>
            </template>
            <p class="rf-panel__hint" x-show="!canLucky" x-cloak><strong x-text="luckyEmpty">{{t:raffle_js.random_none}}</strong></p>
        </div>
