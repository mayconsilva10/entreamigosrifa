        <!-- Modo escolha livre -->
        <div id="rf-panel-pick" class="rf-panel" {{gridPanelAria}}>
            <div class="rf-toolbar">
                <form class="rf-search" @submit.prevent="search()" role="search">
                    <label for="rf-search-input" class="rf-sr-only">{{t:raffle.search_number}}</label>
                    <i class="bi bi-search rf-search__icon" aria-hidden="true"></i>
                    <input id="rf-search-input" type="number" inputmode="numeric" min="1" :max="total" x-model="query" @input.debounce.600ms="query ? search() : (searchMessage = '')" enterkeyhint="search" placeholder="{{t:raffle.search_number}}" class="rf-input">
                </form>

                <div class="rf-nav" x-ref="nav" x-show="!onlyFree && bands.length > 1">
                    <button type="button" class="rf-icon-btn rf-nav__arrow" @click="band--" :disabled="band === 0" aria-label="{{t:raffle.band_previous}}"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
                    <label for="rf-band-select" class="rf-sr-only">{{t:raffle.band_select}}</label>
                    <select id="rf-band-select" class="rf-nav__select" x-model.number="band">
                        <template x-for="item in bands" :key="item.index">
                            <option :value="item.index" :selected="band === item.index" x-text="item.label + bandNote(item)"></option>
                        </template>
                    </select>
                    <button type="button" class="rf-icon-btn rf-nav__arrow" @click="band++" :disabled="band >= bands.length - 1" aria-label="{{t:raffle.band_next}}"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
                </div>
            </div>
            <p class="rf-search__msg" x-show="searchMessage" x-cloak role="status" aria-live="polite">
                <span x-text="searchMessage"></span>
                <button type="button" class="rf-link" x-show="suggestion" @click="takeSuggestion()">{{t:raffle.take_suggestion}} <span x-text="suggestion ? label(suggestion) : ''"></span></button>
            </p>
            <p class="rf-nav__low" x-show="lowNote" x-cloak x-text="lowNote"></p>

            <div class="rf-gridbar">
                <button type="button" class="rf-switch" role="switch" :aria-checked="onlyFree" @click="onlyFree = !onlyFree">
                    <span class="rf-switch__track" aria-hidden="true"><span class="rf-switch__thumb"></span></span>
                    <span>{{t:raffle.only_free}} <small class="rf-switch__count" x-text="'(' + freeNumbers.length + ')'"></small></span>
                </button>
                <ul class="rf-legend" aria-label="{{t:raffle.legend}}" x-show="!onlyFree">
                    <li><span class="rf-num rf-num--R" aria-hidden="true"><i class="bi bi-hourglass-split"></i></span> {{t:raffle.legend_reserved}}</li>
                    <li><span class="rf-num rf-num--U" aria-hidden="true"><i class="bi bi-lock-fill"></i></span> {{t:raffle.legend_paid}}</li>
                </ul>
            </div>

            <div class="rf-grid rf-grid--skeleton" x-show="!ready" aria-hidden="true">
                <span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                <span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                <span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span>
            </div>
            <div class="rf-grid" x-ref="grid" role="group" aria-label="{{t:raffle.grid_aria}}">
                <template x-for="n in visible" :key="n">
                    <button type="button" class="rf-num" :id="'rf-n-' + n"
                        :class="['rf-num--' + state(n), { 'is-highlight': highlight === n }]"
                        :aria-label="ariaLabel(n)" :aria-pressed="state(n) === 'S'"
                        :disabled="!['D', 'S'].includes(state(n))"
                        @click="pick(n, $el)">
                        <span x-text="label(n)"></span>
                        <i class="bi bi-check-lg rf-num__icon" x-show="state(n) === 'S'" aria-hidden="true"></i>
                    </button>
                </template>
            </div>
            <p class="rf-panel__hint" x-show="onlyFree && freeNumbers.length === 0" x-cloak><strong>{{t:raffle_js.random_none}}</strong></p>
            <button type="button" class="rf-btn rf-btn--ghost rf-btn--block rf-more" x-show="onlyFree && freeRemaining > 0" x-cloak @click="showMoreFree()">
                {{t:raffle.show_more}} <span x-text="'(' + freeRemaining + ')'"></span>
            </button>
        </div>
