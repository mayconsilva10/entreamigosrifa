    <!-- Seletor de números -->
    <section class="rf-picker" id="numeros" x-data="raffleGrid" aria-labelledby="rf-picker-title">
        <div class="rf-picker__head">
            <div>
                <h2 id="rf-picker-title">{{pickerTitle}}</h2>
                <p class="rf-picker__count" aria-live="polite">{{t!:raffle.available_summary}}</p>
            </div>
            <a href="#" class="rf-link rf-picker__lookup" @click.prevent="$dispatch('rf-checkout', 'lookup')">
                <i class="bi bi-search" aria-hidden="true"></i> {{t:raffle.lookup_link}}
            </a>
        </div>

        {{pickerTabs}}
        {{pickerLucky}}
        {{pickerGrid}}
    </section>

    <!-- Descrição e regulamento (fim da página) -->
    <section class="rf-rules {{rulesHidden}}" x-data="{ open: false }" aria-labelledby="rf-rules-title">
        <h2 id="rf-rules-title" class="rf-rules__title"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> {{t:raffle.rules_title}}</h2>
        <p class="rf-rules__summary">{{rulesSummary}}</p>
        <button type="button" class="rf-link" @click="open = !open" :aria-expanded="open" aria-controls="rf-rules-full">
            <span x-text="open ? $t('rules_hide') : $t('rules_show')">{{t:raffle_js.rules_show}}</span>
            <i class="bi" :class="open ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true"></i>
        </button>
        <div id="rf-rules-full" class="rf-rules__full" x-show="open" x-collapse x-cloak>
            <div>{{description}}</div>
            <div>{{draw_rules}}</div>
        </div>
    </section>
