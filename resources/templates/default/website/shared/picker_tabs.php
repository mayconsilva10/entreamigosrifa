        <!-- Dois modos em abas: só um aparece por vez -->
        <div class="rf-tabs" role="tablist" aria-label="{{t:raffle.pick_modes_aria}}">
            <button type="button" role="tab" id="rf-tab-pick" class="rf-tab" :class="{ 'is-active': mode === 'pick' }" :aria-selected="mode === 'pick'" aria-controls="rf-panel-pick" @click="mode = 'pick'">
                <span aria-hidden="true">👆</span> {{t:raffle.tab_pick}}
            </button>
            <button type="button" role="tab" id="rf-tab-lucky" class="rf-tab rf-tab--lucky" :class="{ 'is-active': mode === 'lucky' }" :aria-selected="mode === 'lucky'" aria-controls="rf-panel-lucky" @click="mode = 'lucky'">
                <span aria-hidden="true">🎲</span> {{t:raffle.tab_lucky}}
            </button>
        </div>
