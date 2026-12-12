<!-- Barra fixa + drawer de checkout -->
<div x-data="raffleCheckout" @rf-checkout.window="start($event.detail)" @keydown.escape.window="close()">
    <div class="rf-bar" x-show="visible" x-transition:enter="rf-bar--anim" x-transition:enter-start="rf-bar--from" x-transition:leave="rf-bar--anim" x-transition:leave-end="rf-bar--from" x-cloak role="region" aria-label="{{t:raffle.cart_aria}}">
        <div class="rf-bar__inner">
            <button type="button" class="rf-bar__summary" :class="{ 'rf-bar__summary--mine': cart.count === 0 }" @click="listable ? (expanded = !expanded) : (cart.count === 0 && start('lookup'))" :aria-expanded="listable ? expanded : null" :aria-controls="listable ? 'rf-bar-chips' : null" :aria-haspopup="cart.count > 0 ? null : 'dialog'">
                <template x-if="cart.count > 0">
                    <span><strong class="rf-bump-target" x-ref="count" x-text="countLabel"></strong> <span x-text="$tc('numbers_word', cart.count)"></span></span>
                </template>
                <template x-if="cart.count === 0">
                    <span class="rf-bar__mine">
                        <span class="rf-bar__mine-icon" aria-hidden="true"><i class="bi bi-hourglass-split"></i><span class="rf-bar__mine-badge" x-text="cart.myReserved.length"></span></span>
                        <span class="rf-bar__mine-text">
                            <strong x-text="$tc('reserved_count', cart.myReserved.length)"></strong>
                            <small>{{t:raffle.bar_view_mine}} <i class="bi bi-arrow-right" aria-hidden="true"></i></small>
                        </span>
                    </span>
                </template>
                <i class="bi" :class="expanded ? 'bi-chevron-down' : 'bi-chevron-up'" aria-hidden="true" x-show="listable"></i>
            </button>
            <button type="button" class="rf-bar__clear" x-show="cart.count > 0" @click="cart.clear()" aria-label="{{t:raffle.clear_aria}}">{{t:raffle.clear}}</button>
            <div class="rf-bar__total">
                <small>{{t:raffle.total}}</small>
                <strong class="rf-bump-target" x-ref="total" x-text="shownTotalLabel" aria-hidden="true"></strong>
                <span class="rf-sr-only" aria-live="polite" aria-atomic="true" x-text="liveSummary"></span>
            </div>
            <button type="button" class="rf-btn rf-btn--primary rf-bar__pay" :class="{ 'is-ready': canPay }" :disabled="!canPay" @click="start('pay')">
                <i class="bi bi-bag-check" aria-hidden="true" x-show="canPay"></i> <span x-text="payLabel">{{t:raffle_js.pick_at_least_one}}</span>
            </button>
        </div>
        <div id="rf-bar-chips" class="rf-bar__chips" x-show="expanded && listable" x-collapse>
            <template x-for="n in sorted" :key="n">
                <button type="button" class="rf-chip rf-chip--selected" @click="cart.remove(n)" :aria-label="$t('remove_number', { number: label(n) })">
                    <span x-text="label(n)"></span> <i class="bi bi-x" aria-hidden="true"></i>
                </button>
            </template>
        </div>
    </div>

    <div class="rf-overlay" x-show="open" x-transition.opacity x-cloak @click="close()"></div>
    <div class="rf-drawer" x-show="open" x-cloak x-transition:enter="rf-drawer--enter" x-transition:enter-start="rf-drawer--from" x-transition:leave="rf-drawer--enter" x-transition:leave-end="rf-drawer--from"
        role="dialog" aria-modal="true" aria-labelledby="rf-drawer-title">
        <div class="rf-drawer__head">
            <h2 id="rf-drawer-title" x-text="mode === 'lookup' ? $t('drawer_lookup') : $t('drawer_pay')">{{t:raffle_js.drawer_pay}}</h2>
            <button type="button" class="rf-icon-btn" @click="close()" aria-label="{{t:raffle.close}}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>

        <div class="rf-drawer__body">
            <p class="rf-alert rf-alert--warning" x-ref="notice" x-show="notice" x-text="notice" role="alert"></p>

            <!-- Identificação -->
            <form x-show="step === 'phone' || step === 'name'" @submit.prevent="identify()" novalidate>
                <p class="rf-drawer__lead" x-show="mode !== 'lookup'">{{t:raffle.checkout_lead}}</p>
                <p class="rf-muted" x-show="mode !== 'lookup'">
                    <strong x-text="cart.count"></strong> <span x-text="$tc('numbers_word', cart.count)"></span> · <strong x-text="totalLabel"></strong>
                </p>
                <p class="rf-muted rf-small" x-show="mode !== 'lookup' && holdLabel" x-cloak><i class="bi bi-clock" aria-hidden="true"></i> <span x-text="$t('reservation_hold', { time: holdLabel })"></span></p>
                <p class="rf-drawer__lead" x-show="mode === 'lookup'">{{t:raffle.lookup_lead}}</p>
                <label for="rf-phone" class="rf-label">{{t:raffle.phone_label}}</label>
                <input id="rf-phone" type="tel" inputmode="tel" autocomplete="tel" class="rf-input" x-model="phone" x-mask="{{t:raffle.phone_mask}}" placeholder="{{t:raffle.phone_placeholder}}" :readonly="step === 'name'" aria-describedby="rf-phone-help" :aria-invalid="error ? 'true' : 'false'" required>
                <p id="rf-phone-help" class="rf-muted rf-small">{{t:raffle.phone_help}}</p>
                <template x-if="step === 'name'">
                    <div>
                        <label for="rf-name" class="rf-label">{{t:raffle.name_label}}</label>
                        <input id="rf-name" type="text" autocomplete="name" class="rf-input" x-model="name" placeholder="{{t:raffle.name_placeholder}}" required>
                        <template x-if="requireEmail && mode !== 'lookup'">
                            <div>
                                <label for="rf-name-email" class="rf-label">{{t:raffle.email_label}}</label>
                                <input id="rf-name-email" type="email" inputmode="email" autocomplete="email" class="rf-input" x-model="email" placeholder="{{t:raffle.email_placeholder}}" aria-describedby="rf-name-email-help" required>
                                <p id="rf-name-email-help" class="rf-muted rf-small">{{t:raffle.email_help}}</p>
                            </div>
                        </template>
                    </div>
                </template>
                <p class="rf-error" x-show="error" x-text="error" role="alert"></p>
                <button type="submit" class="rf-btn rf-btn--primary rf-btn--block" :disabled="loading">
                    <span x-show="!loading" x-text="mode === 'lookup' ? $t('btn_lookup') : $t('btn_continue')">{{t:raffle_js.btn_continue}}</span>
                    <span x-show="loading">{{t:raffle.wait}}</span>
                </button>
            </form>

            <!-- E-mail exigido pela rifa (a reserva respondeu needs_email) -->
            <form x-show="step === 'email'" x-cloak @submit.prevent="submitEmail()" novalidate>
                <p class="rf-drawer__lead">{{t:raffle.email_lead}}</p>
                <template x-if="emailNeedsPhone">
                    <div>
                        <label for="rf-email-phone" class="rf-label">{{t:raffle.phone_label}}</label>
                        <input id="rf-email-phone" type="tel" inputmode="tel" autocomplete="tel" class="rf-input" x-model="phone" x-mask="{{t:raffle.phone_mask}}" placeholder="{{t:raffle.phone_placeholder}}" required>
                    </div>
                </template>
                <label for="rf-email" class="rf-label">{{t:raffle.email_label}}</label>
                <input id="rf-email" type="email" inputmode="email" autocomplete="email" class="rf-input" x-model="email" placeholder="{{t:raffle.email_placeholder}}" aria-describedby="rf-email-help" :aria-invalid="error ? 'true' : 'false'" required>
                <p id="rf-email-help" class="rf-muted rf-small">{{t:raffle.email_help}}</p>
                <p class="rf-error" x-show="error" x-text="error" role="alert"></p>
                <button type="submit" class="rf-btn rf-btn--primary rf-btn--block" :disabled="loading">
                    <span x-show="!loading">{{t:raffle.email_submit}}</span>
                    <span x-show="loading">{{t:raffle.wait}}</span>
                </button>
            </form>

            <!-- Reservando -->
            <div x-show="step === 'reserving'" class="rf-center" role="status">
                <div class="rf-spinner" aria-hidden="true"></div>
                <p>{{t:raffle.reserving}}</p>
            </div>

            <!-- Buscando meus números -->
            <div x-show="step === 'loading'" class="rf-center" role="status">
                <div class="rf-spinner" aria-hidden="true"></div>
                <p>{{t:raffle.mine_loading}}</p>
            </div>

            <!-- Meus números -->
            <div x-show="step === 'mine'" class="rf-mine">
                <template x-if="mine.unknownPhone">
                    <div class="rf-mine__empty">
                        <i class="bi bi-tag" aria-hidden="true"></i>
                        <p class="rf-mine__empty-title">{{t:raffle.mine_unknown_title}}</p>
                        <p class="rf-muted"><span x-text="phone"></span> · {{t:raffle.mine_unknown_text}}</p>
                    </div>
                </template>
                <template x-if="!mine.unknownPhone && mineCount === 0">
                    <div class="rf-mine__empty">
                        <i class="bi bi-tag" aria-hidden="true"></i>
                        <p class="rf-mine__empty-title" x-text="$t('mine_hello', { name: cart.customer?.name ?? '' })"></p>
                        <p class="rf-muted">{{t:raffle.mine_empty}}</p>
                    </div>
                </template>

                <template x-if="!mine.unknownPhone && mineCount > 0">
                    <div>
                        <p class="rf-drawer__lead" x-text="$t('mine_hello', { name: cart.customer?.name ?? '' })"></p>
                        <p class="rf-muted" x-text="$tc('mine_summary', mineCount)"></p>

                        <section class="rf-mine__group rf-mine__group--paid" x-show="mine.paid.length" aria-labelledby="rf-mine-paid">
                            <h3 id="rf-mine-paid" class="rf-mine__title"><i class="bi bi-patch-check-fill" aria-hidden="true"></i> {{t:raffle.mine_paid}} <span class="rf-mine__count" x-text="mine.paid.length"></span></h3>
                            <p class="rf-muted rf-small">{{t:raffle.mine_paid_help}}</p>
                            <ul class="rf-mine__list">
                                <template x-for="n in mine.paid" :key="'p' + n"><li class="rf-ticket rf-ticket--paid" x-text="label(n)"></li></template>
                            </ul>
                        </section>

                        <section class="rf-mine__group rf-mine__group--reserved" x-show="mine.reserved.length" aria-labelledby="rf-mine-reserved">
                            <h3 id="rf-mine-reserved" class="rf-mine__title"><i class="bi bi-hourglass-split" aria-hidden="true"></i> {{t:raffle.mine_reserved}} <span class="rf-mine__count" x-text="mine.reserved.length"></span></h3>
                            <p class="rf-muted rf-small">{{t:raffle.mine_reserved_help}}</p>
                            <p class="rf-timer rf-small" x-show="mineDeadline" x-cloak><i class="bi bi-clock" aria-hidden="true"></i> <span x-text="$t('reservation_until', { time: mineDeadline })"></span></p>
                            <ul class="rf-mine__list">
                                <template x-for="n in mine.reserved" :key="'r' + n"><li class="rf-ticket rf-ticket--reserved" x-text="label(n)"></li></template>
                            </ul>
                            <p class="rf-alert rf-alert--info" x-show="mineInReview" role="status"><i class="bi bi-hourglass-split" aria-hidden="true"></i> {{t:raffle.mine_in_review}}</p>
                            <p class="rf-muted rf-small" x-show="minePendingPix"><i class="bi bi-qr-code" aria-hidden="true"></i> {{t:raffle.mine_pending_pix}}</p>
                            <button type="button" class="rf-btn rf-btn--primary rf-btn--block" x-show="!mineInReview" @click="payReserved()">
                                <i class="bi" :class="minePendingPix ? 'bi-qr-code' : 'bi-wallet2'" aria-hidden="true"></i>
                                <span x-show="minePendingPix">{{t:raffle.mine_back_to_pix}}</span>
                                <span x-show="!minePendingPix" x-text="$t('mine_pay', { total: mine.total_pay_label })"></span>
                            </button>
                        </section>
                    </div>
                </template>

                <button type="button" class="rf-btn rf-btn--outline rf-btn--block" @click="close()">{{t:raffle.mine_pick_more}}</button>
                <button type="button" class="rf-link rf-mine__switch" @click="switchPhone()">{{t:raffle.mine_switch_phone}}</button>
            </div>

            <!-- Erro -->
            <div x-show="step === 'error'">
                <p class="rf-error" x-text="error" role="alert"></p>
                <button type="button" class="rf-btn rf-btn--outline rf-btn--block" @click="close()">{{t:raffle.back_to_pick}}</button>
            </div>

            <!-- Pagamento -->
            <div x-show="step === 'pay'">
                <div class="rf-reserved">
                    <p><i class="bi bi-check-circle-fill" aria-hidden="true"></i> {{t:raffle.reserved_numbers}} <strong x-text="payNumbers"></strong></p>
                    <p class="rf-reserved__total">{{t:raffle.total_colon}} <strong x-text="payTotalLabel"></strong></p>
                    <p class="rf-timer" :class="{ 'is-urgent': urgent }" x-show="remaining">{{t!:raffle.timer}}</p>
                    <p class="rf-muted rf-small" x-show="remaining && holdLabel && deadline" x-cloak x-text="$t('reservation_until', { time: deadline })"></p>
                    <p class="rf-alert rf-alert--warning" x-show="reservationExpired" x-cloak role="alert">{{t:raffle.reservation_expired}}</p>
                </div>

                <!-- Pix na conta do dono no gateway ativo: confirmação automática -->
                <template x-if="pixEndpoint">
                    <div class="rf-pix rf-pix--auto" role="group" aria-labelledby="rf-pix-title">
                        <p class="rf-label" id="rf-pix-title">{{t:raffle.pay_pix}} <span class="rf-pix__auto"><i class="bi bi-lightning-charge-fill" aria-hidden="true"></i> {{t:raffle.pix_auto}}</span></p>
                        <div class="rf-pix__loading" x-show="pix.state === 'loading'" role="status">
                            <span class="rf-spinner" aria-hidden="true"></span>
                            <span x-text="$t('pix_generating')"></span>
                        </div>
                        <template x-if="pix.state === 'ready'">
                            <div>
                                <img class="rf-pix__qr" :src="'data:image/png;base64,' + pix.qrImage" alt="{{t:raffle.pix_qr_alt}}" width="240" height="240">
                                <label for="codeQrCode" class="rf-sr-only">{{t:raffle.pix_code_label}}</label>
                                <input type="text" id="codeQrCode" :value="pix.code" readonly>
                                <button type="button" class="rf-btn rf-btn--primary rf-btn--block" onclick="copyCodeQrCode()"><i class="bi bi-copy" aria-hidden="true"></i> {{t:raffle.pix_copy}}</button>
                                <p class="rf-pix__waiting rf-muted rf-small" role="status"><span class="rf-pix__pulse" aria-hidden="true"></span> <span x-text="$t('pix_waiting')"></span></p>
                                <p class="rf-pix__expires rf-small" x-show="pixRemaining"><i class="bi bi-clock" aria-hidden="true"></i> <span role="timer" x-text="$t('pix_expires_in', { time: pixRemaining })"></span></p>
                                <p class="rf-muted rf-small">{{t:raffle.pix_release_notice}}</p>
                            </div>
                        </template>
                        <!-- Gateway que exige o CPF do comprador para gerar o Pix (ex.: Asaas); o CPF não é guardado -->
                        <template x-if="pix.state === 'document'">
                            <form class="rf-pix__document" @submit.prevent="submitPixDocument()" novalidate>
                                <label for="rf-pix-document" class="rf-label">{{t:raffle.pix_document_label}}</label>
                                <input id="rf-pix-document" type="text" inputmode="numeric" autocomplete="off" class="rf-input" x-model="pixDocument" x-mask="999.999.999-99" placeholder="000.000.000-00" aria-describedby="rf-pix-document-help" :aria-invalid="pix.message ? 'true' : 'false'" required>
                                <p id="rf-pix-document-help" class="rf-muted rf-small">{{t:raffle.pix_document_help}}</p>
                                <p class="rf-error" x-show="pix.message" x-text="pix.message" role="alert"></p>
                                <button type="submit" class="rf-btn rf-btn--primary rf-btn--block"><i class="bi bi-qr-code" aria-hidden="true"></i> {{t:raffle.pix_document_submit}}</button>
                            </form>
                        </template>
                        <template x-if="['error', 'expired', 'rejected', 'superseded', 'refunded'].includes(pix.state)">
                            <div>
                                <p class="rf-error" role="alert" x-text="pix.message"></p>
                                <button type="button" class="rf-btn rf-btn--primary rf-btn--block" x-show="cart.myReserved.length && !pix.inReview" @click="loadPix()"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> {{t:raffle.pix_new}}</button>
                                <button type="button" class="rf-btn rf-btn--outline rf-btn--block" x-show="!cart.myReserved.length" @click="close()">{{t:raffle.back_to_pick}}</button>
                            </div>
                        </template>
                    </div>
                </template>
                <template x-if="mercadoPago">
                    <a :href="mercadoPago" class="rf-btn rf-btn--outline rf-btn--block rf-pay-card"><i class="bi bi-credit-card" aria-hidden="true"></i> {{t:raffle.pay_card}}</a>
                </template>

                <!-- Pix manual pela chave do dono (conferência feita por ele no painel) -->
                <template x-if="!pixEndpoint">
                    <div class="rf-pix" role="group" aria-labelledby="rf-pix-title">
                        <p class="rf-label" id="rf-pix-title">{{t:raffle.pay_pix}}</p>
                        <div x-html="pixHtml"></div>
                        <a :href="finishUrl" class="rf-btn rf-btn--outline rf-btn--block">{{t:raffle.already_paid}}</a>
                    </div>
                </template>
            </div>

            <!-- Pagamento confirmado (Pix automático) -->
            <div x-show="step === 'paid'" class="rf-paid" role="status">
                <p class="rf-paid__icon" :class="{ 'rf-paid__icon--issue': paidIssue }" aria-hidden="true"><i class="bi" :class="paidIssue ? 'bi-exclamation-circle-fill' : 'bi-patch-check-fill'"></i></p>
                <p class="rf-drawer__lead" x-show="!paidIssue">{{t:raffle.paid_title}}</p>
                <p class="rf-drawer__lead" x-show="paidIssue">{{t:raffle.paid_received_title}}</p>
                <p class="rf-alert rf-alert--warning" x-show="paidIssue" x-text="paidIssue"></p>
                <p class="rf-muted" x-show="paidNumbers"><span>{{t:raffle.paid_numbers}}</span> <strong x-text="paidNumbers"></strong></p>
                <button type="button" class="rf-btn rf-btn--primary rf-btn--block" @click="close()">{{t:raffle.paid_close}}</button>
            </div>
        </div>
    </div>

    <template x-ref="initialPix">{{pagePaymentPix}}</template>
</div>

<!-- Toast -->
<div x-data="raffleToast" @rf-toast.document="show($event.detail)" class="rf-toast" x-show="message" x-transition.opacity x-cloak role="status" aria-live="polite">
    <span x-text="message"></span>
</div>

<a class="rf-whats" :class="{ 'rf-whats--raised': $store.cart.count > 0 || $store.cart.myReserved.length > 0 }" x-data
    href="https://wa.me/{{phone_whatsapp}}?text={{t:raffle.whatsapp_float_message}}" target="_blank" rel="noopener" aria-label="{{t:raffle.whatsapp_float_aria}}">
    <i class="bi bi-whatsapp" aria-hidden="true"></i>
</a>

<script>window.__RAFFLE__ = {{raffleData}};</script>
