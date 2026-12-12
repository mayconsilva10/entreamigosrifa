/**
 * Página da rifa (/share/{codigo}) — Alpine.
 *
 * Contrato com o servidor: window.__RAFFLE__ (SharedController::raffleData)
 *   { shareCode, price, currency, locale, i18n, total, status: "DRU...", mine: { reserved: [], paid: [] },
 *     customer: { id, name, hasEmail } | null, reservationMinutes (prazo da reserva manual; null = sem expiração),
 *     reservationExpiresAt (ISO do prazo da reserva já existente | null),
 *     mode: 'pick' | 'random', allowRandom, minPerOrder, maxPerOrder (soma o que o colaborador já tem reservado),
 *     requireEmail, showProgress,
 *     endpoints: { reserve, reserveRandom, register, mercadoPago, pix, finish, myNumbers, mine } }
 *   mode 'random': o carrinho guarda só a quantidade e o checkout chama reserveRandom (o servidor sorteia os números).
 *   Reserva pode responder 422 needs_email: o checkout pede o e-mail (cadastro rápido) e tenta de novo.
 *   pix != null: o dono tem um gateway conectado; o Pix é gerado na conta dele e a página acompanha o status (baixa automática).
 *   POST pix pode responder 422 code document_required|document_invalid: o gateway pede o CPF (enviado em { document }).
 *
 * Textos: i18n vem de lang/{locale}/raffle_js.php. t('chave', {param}) e tc('chave', n, {param});
 * nos templates Alpine: $t(...) e $tc(...).
 *
 * Store "cart": seleção só no cliente (sessionStorage); nada é reservado ao clicar.
 * A reserva acontece em lote no checkout: Alpine.store('cart').reserve().
 * Componentes: raffleGrid (seletor de números) e raffleCheckout (barra fixa + drawer).
 */
import './loading.js';
import Alpine from 'alpinejs';
import mask from '@alpinejs/mask';
import collapse from '@alpinejs/collapse';

const raffle = window.__RAFFLE__ ?? null;
const messages = raffle?.i18n ?? {};
const locale = raffle?.locale ?? document.documentElement.lang ?? 'pt-BR';
const currency = raffle?.currency ?? 'BRL';

/** Substitui :param (mais longos primeiro: ":numbers" antes de ":number"). */
function fill(text, params) {
    return Object.keys(params)
        .sort((a, b) => b.length - a.length)
        .reduce((result, name) => result.split(`:${name}`).join(String(params[name])), text);
}

/** Tradução com placeholders no estilo Laravel (:param). Chave ausente = a própria chave. */
function t(key, params = {}) {
    return fill(messages[key] ?? key, params);
}

/** Plural "singular|plural" (1 = singular; 0 e demais = plural). :count é preenchido automaticamente. */
function tc(key, count, params = {}) {
    const forms = (messages[key] ?? key).split('|');
    return fill(count === 1 || forms.length === 1 ? forms[0] : forms[1], { count, ...params });
}

const storageKey = raffle ? `raffle-cart:${raffle.shareCode}` : null;
const randomMode = raffle?.mode === 'random';
const minPerOrder = Math.max(1, Number(raffle?.minPerOrder) || 1);
const maxPerOrder = Math.max(1, Number(raffle?.maxPerOrder) || 500);

/** "30 minutos", "1 hora", "2 horas e 30 minutos" (prazo configurado da reserva). */
function durationLabel(minutes) {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;
    if (!hours) {
        return tc('duration_minutes', rest);
    }
    return rest ? `${tc('duration_hours', hours)} ${t('and')} ${tc('duration_minutes', rest)}` : tc('duration_hours', hours);
}

/** Horário-limite da reserva: "14:30" hoje, "02/12 14:30" em outro dia. */
function deadlineLabel(date) {
    if (!date) {
        return '';
    }
    const sameDay = date.toDateString() === new Date().toDateString();
    const options = sameDay ? { hour: '2-digit', minute: '2-digit' } : { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' };
    try {
        return new Intl.DateTimeFormat(locale, options).format(date);
    } catch {
        return date.toLocaleString();
    }
}

const storage = {
    read() {
        try {
            const value = JSON.parse(sessionStorage.getItem(storageKey) ?? '[]');
            return Array.isArray(value) ? value.filter(Number.isInteger) : [];
        } catch {
            return [];
        }
    },
    write(numbers) {
        try {
            sessionStorage.setItem(storageKey, JSON.stringify(numbers));
        } catch {
            // sessionStorage indisponível (aba privada etc.): o carrinho segue só em memória
        }
    },
};

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

async function postJson(url, body) {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    return { ok: response.ok, status: response.status, data };
}

/** Rótulo padronizado igual a Raffle::label(): zeros à esquerda com o nº de dígitos do total. */
async function getJson(url) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await response.json().catch(() => ({}));

    return { ok: response.ok, status: response.status, data };
}

const digits = String(raffle?.total ?? 0).length;
const label = (number) => String(number).padStart(digits, '0');
/** "01", "01 e 02", "01, 02 e 03" (conjunção traduzida). */
const listLabel = (numbers) => {
    const labels = [...numbers].sort((a, b) => a - b).map(label);
    return labels.length > 1 ? `${labels.slice(0, -1).join(', ')} ${t('and')} ${labels.at(-1)}` : (labels[0] ?? '');
};
const moneyFormat = (() => {
    try {
        return new Intl.NumberFormat(locale, { style: 'currency', currency });
    } catch {
        return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
    }
})();
const money = (value) => moneyFormat.format(Number(value) || 0);

function validEmail(value) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value).trim());
}

function toast(message) {
    document.dispatchEvent(new CustomEvent('rf-toast', { detail: message }));
}

/* ---------- Microinterações (só transform/opacity; desligadas em prefers-reduced-motion) ---------- */
const motionQuery = window.matchMedia?.('(prefers-reduced-motion: reduce)');
const reducedMotion = () => Boolean(motionQuery?.matches);

/** Reinicia uma animação CSS por classe; não bloqueia cliques (nada de pointer-events/await). */
function replay(element, className, delay = 0) {
    if (!element || reducedMotion()) {
        return;
    }
    element.classList.remove(className);
    element.style.animationDelay = delay ? `${delay}ms` : '';
    void element.offsetWidth; // força reflow para a animação recomeçar
    element.classList.add(className);
    element.addEventListener(
        'animationend',
        () => {
            element.classList.remove(className);
            element.style.animationDelay = '';
        },
        { once: true },
    );
}

function haptic() {
    try {
        navigator.vibrate?.(10);
    } catch {
        // sem suporte
    }
}

function isOnScreen(element) {
    const rect = element.getBoundingClientRect();
    return rect.bottom > 0 && rect.top < window.innerHeight;
}

/** Feedback "✓ copiado" no próprio botão por 2 s. */
function flashCopied(button, text) {
    if (!button) {
        toast(text);
        return;
    }
    button.dataset.rfOriginal ??= button.innerHTML;
    clearTimeout(Number(button.dataset.rfTimer));
    button.innerHTML = `<i class="bi bi-check-lg" aria-hidden="true"></i> ${text}`;
    button.classList.add('is-copied');
    button.dataset.rfTimer = String(
        setTimeout(() => {
            button.innerHTML = button.dataset.rfOriginal;
            button.classList.remove('is-copied');
            delete button.dataset.rfOriginal;
            delete button.dataset.rfTimer;
        }, 2000),
    );
}

async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        return false;
    }
}

/**
 * Tween numérico do motion (animateValue = núcleo do `animate`; o `animate` completo estoura o orçamento de 35 kB).
 * Carregado em segundo plano quando o navegador fica ocioso; até lá os valores mudam sem tween.
 */
let motionLib = null;
const loadMotion = () =>
    import('./raffle-tween.js')
        .then((module) => (motionLib = module))
        .catch(() => {});
if (!reducedMotion()) {
    (window.requestIdleCallback ?? ((callback) => setTimeout(callback, 1500)))(loadMotion);
}

/** Confetti só em pagamento confirmado; a biblioteca é carregada sob demanda. */
async function celebrate() {
    if (reducedMotion()) {
        return;
    }
    try {
        const { default: confetti } = await import('canvas-confetti');
        confetti({ particleCount: 120, spread: 75, origin: { y: 0.7 }, zIndex: 1070, disableForReducedMotion: true });
    } catch {
        // falha ao carregar o chunk: sem confetti, sem problema
    }
}

/**
 * Pagamento confirmado = o servidor passou a listar mais números pagos deste cliente do que na última visita
 * (o retorno do MP e a baixa manual do Pix acontecem fora desta página).
 */
const paidKey = (customer) => `raffle-paid:${raffle.shareCode}:${customer.id}`;

function rememberPaid(customer) {
    if (!raffle || !customer) {
        return null;
    }
    try {
        const previous = localStorage.getItem(paidKey(customer));
        localStorage.setItem(paidKey(customer), String(raffle.mine.paid.length));
        return previous;
    } catch {
        return null;
    }
}

function checkPaymentConfirmed() {
    const previous = rememberPaid(raffle?.customer);
    if (previous !== null && raffle.mine.paid.length > Number(previous)) {
        toast(t('payment_confirmed', { numbers: listLabel(raffle.mine.paid), date: raffle.drawDate }));
        celebrate();
    }
}

const cart = {
    numbers: [],
    /** Modo random: quantidade pedida (o servidor escolhe os números na reserva). */
    quantity: 0,
    randomMode,
    minPerOrder,
    maxPerOrder,
    /** Um caractere por número (1-based): 'D' | 'R' | 'U'. Reativo: a grade se atualiza após reservas/conflitos. */
    status: raffle?.status ?? '',
    customer: raffle?.customer ?? null,
    myReserved: raffle?.mine.reserved ?? [],
    /** Prazo real da reserva (ISO) vindo do servidor; null = sem expiração automática. */
    expiresAt: raffle?.reservationExpiresAt ?? null,
    busy: false,
    lastResult: null,

    init() {
        // Descarta da sessão números que deixaram de estar disponíveis (ou que passam do máximo) desde a última visita
        this.numbers = randomMode ? [] : storage.read().filter((number) => this.statusOf(number) === 'D').slice(0, this.limit);
        storage.write(this.numbers);
    },

    get count() {
        return randomMode ? this.quantity : this.numbers.length;
    },

    /** Quantos números este pedido ainda pode ter (o máximo soma o que o colaborador já reservou). */
    get limit() {
        return Math.max(0, maxPerOrder - this.myReserved.length);
    },

    /** Vagas que sobram no carrinho até o máximo. */
    get room() {
        return Math.max(0, this.limit - this.count);
    },

    /** Carrinho com números, mas abaixo do mínimo por reserva. */
    get belowMin() {
        return this.count > 0 && this.count < minPerOrder;
    },

    /** Estimativa local; o valor oficial vem do servidor na reserva. */
    get total() {
        return Math.round(this.count * (raffle?.price ?? 0) * 100) / 100;
    },

    statusOf(number) {
        return this.status.charAt(number - 1) || 'U';
    },

    /** Marca números com um status (ex.: conflitos viram 'R'). */
    markStatus(numbers, code) {
        if (!numbers.length) {
            return;
        }
        const chars = this.status.split('');
        numbers.forEach((number) => {
            if (number >= 1 && number <= chars.length) {
                chars[number - 1] = code;
            }
        });
        this.status = chars.join('');
    },

    has(number) {
        return this.numbers.includes(number);
    },

    isAvailable(number) {
        return this.statusOf(number) === 'D';
    },

    isMine(number) {
        return this.myReserved.includes(number);
    },

    toggle(number) {
        if (this.has(number)) {
            this.remove(number);
        } else if (this.isAvailable(number)) {
            if (this.room === 0) {
                this.warnMax();
                return;
            }
            this.numbers.push(number);
            storage.write(this.numbers);
        }
    },

    /** Adiciona vários números (ignora indisponíveis e repetidos; corta no máximo por reserva). Retorna os adicionados. */
    addMany(numbers) {
        const set = new Set(this.numbers);
        const added = [];
        numbers.forEach((number) => {
            if (this.isAvailable(number) && !set.has(number) && set.size < this.limit) {
                set.add(number);
                added.push(number);
            }
        });
        if (added.length < numbers.length && set.size >= this.limit) {
            this.warnMax();
        }
        this.numbers = [...set];
        storage.write(this.numbers);
        return added;
    },

    /** Modo random: define a quantidade do pedido (até o máximo por reserva). */
    setQuantity(amount) {
        this.quantity = Math.min(Math.max(parseInt(amount, 10) || 0, 0), this.limit);
    },

    /** Toast do máximo: carrinho cheio ou máximo já atingido com as reservas anteriores. */
    warnMax() {
        toast(this.limit > 0 ? tc('max_reached', maxPerOrder, { max: maxPerOrder }) : tc('max_reserved', maxPerOrder, { max: maxPerOrder }));
    },

    remove(number) {
        this.numbers = this.numbers.filter((item) => item !== number);
        storage.write(this.numbers);
    },

    clear() {
        this.numbers = [];
        this.quantity = 0;
        storage.write(this.numbers);
    },

    /** Identificação no checkout: telefone -> (se novo) nome [+ e-mail quando a rifa exige]. Retorna { ok, needsName, data }. */
    async register(phone, name = '', email = '') {
        const body = { phone, username: name, codeShare: raffle.shareCode };
        if (email) {
            body.email = email;
        }
        const { ok, data } = await postJson(raffle.endpoints.register, body);

        if (ok) {
            // hasEmail desconhecido (undefined) para quem só informou o telefone: a reserva avisa com needs_email
            this.customer = { ...data.customer, hasEmail: email ? true : undefined };
            if (data.csrf_token) {
                document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', data.csrf_token);
            }
        }

        return { ok, needsName: Boolean(data.needs_name), data };
    },

    /**
     * Reserva em lote (números escolhidos) ou por quantidade (modo random: o servidor sorteia).
     * Retorna { ok, needsRegister, needsEmail, data: { reserved, conflicts, total_pay, expires_at, pix_html } }.
     */
    async reserve() {
        if (this.busy || this.count === 0) {
            return { ok: false, needsRegister: false, needsEmail: false, data: null };
        }

        this.busy = true;
        try {
            const { ok, status, data } = randomMode
                ? await postJson(raffle.endpoints.reserveRandom, { quantity: this.quantity })
                : await postJson(raffle.endpoints.reserve, { numbers: this.numbers });

            if (ok) {
                this.myReserved = data.my_reserved ?? this.myReserved;
                this.expiresAt = data.expires_at ?? null;
                this.lastResult = data;
                this.markStatus([...data.reserved, ...data.conflicts], 'R');
                if (randomMode) {
                    this.quantity = 0;
                } else {
                    this.numbers = this.numbers.filter((number) => !data.reserved.includes(number) && !data.conflicts.includes(number));
                    storage.write(this.numbers);
                }
            }

            return { ok, needsRegister: status === 401, needsEmail: status === 422 && Boolean(data.needs_email), data };
        } finally {
            this.busy = false;
        }
    },
};

const BAND = 100;
const PACKS = [1, 5, 10, 20]; // quantidades sugeridas na Surpresinha (preço proporcional, sem desconto)
const POPULAR_PACK = 5;
const LOW_FREE = 10; // faixa "quase cheia": mostra quantos livres restam
const FREE_PAGE = 100; // filtro "só disponíveis": quantos livres mostrar por vez

/**
 * Contagens por status e livres por faixa numa única varredura, memorizadas pela string de status
 * (só muda após reserva/conflito). Evita varrer 100k números em cada efeito que lê counts/bands.
 */
let scanCache = { status: null, counts: null, bands: null, free: [] };
function scanStatus(status, total) {
    if (scanCache.status === status && scanCache.total === total) {
        return scanCache;
    }
    const counts = { D: 0, R: 0, U: 0, all: total };
    const bands = [];
    const freeList = [];
    for (let start = 1; start <= total; start += BAND) {
        const end = Math.min(start + BAND - 1, total);
        let free = 0;
        for (let n = start; n <= end; n++) {
            const code = status[n - 1];
            if (code in counts) {
                counts[code]++;
            }
            if (code === 'D') {
                free++;
                freeList.push(n);
            }
        }
        bands.push({ index: bands.length, label: `${label(start)}–${label(end)}`, free });
    }
    scanCache = { status, total, counts, bands, free: freeList };
    return scanCache;
}

/** Seletor de números: abas (escolher / surpresinha), faixas de 100 com setas, busca e atalhos. */
function raffleGrid() {
    return {
        mode: 'pick',
        qty: POPULAR_PACK,
        popularPack: POPULAR_PACK,
        band: 0,
        onlyFree: true,
        freeLimit: FREE_PAGE,
        query: '',
        highlight: null,
        highlightTimer: null,
        searchMessage: '',
        suggestion: null,
        ready: false,
        label,

        init() {
            this.mode = randomMode ? 'lucky' : 'pick';
            this.setQty(this.qty);
            // Skeleton some quando a grade real já está montada; troca de faixa = fade/slide curto
            this.$nextTick(() => (this.ready = true));
            this.$watch('band', () => this.$nextTick(() => replay(this.$refs.grid, 'rf-swap')));
            this.$watch('onlyFree', () => {
                this.freeLimit = FREE_PAGE;
                this.$nextTick(() => replay(this.$refs.grid, 'rf-swap'));
            });
        },

        get total() {
            return raffle?.total ?? 0;
        },

        /** Menor pedido possível no painel: no modo random é o pedido inteiro (mínimo da rifa). */
        get minQty() {
            return randomMode ? minPerOrder : 1;
        },

        /** Maior quantidade que o painel aceita agora (livres x máximo por reserva). */
        get cap() {
            return Math.min(this.available, randomMode ? this.$store.cart.limit : this.$store.cart.room);
        },

        get canLucky() {
            return this.cap >= this.minQty;
        },

        get luckyEmpty() {
            if (this.available < this.minQty) {
                return t('random_none');
            }
            return randomMode || this.$store.cart.count === 0
                ? tc('max_reserved', maxPerOrder, { max: maxPerOrder })
                : tc('max_reached', maxPerOrder, { max: maxPerOrder });
        },

        get luckyLabel() {
            const total = this.price(this.qty);
            return randomMode ? tc('random_set', this.qty, { total }) : tc('lucky_go', this.qty, { total });
        },

        get counts() {
            return scanStatus(this.$store.cart.status, this.total).counts;
        },

        /** Faixas com quantidade de livres (para o seletor de faixa). */
        get bands() {
            return scanStatus(this.$store.cart.status, this.total).bands;
        },

        /** Livres que ainda podem ser sorteados (fora do carrinho; no modo random o carrinho não tem números). */
        get available() {
            return Math.max(0, this.counts.D - this.$store.cart.numbers.length);
        },

        /** Pacotes da Surpresinha dentro do mínimo/máximo e do que ainda está livre. */
        get packs() {
            return [...new Set([this.minQty, ...PACKS])].filter((size) => size >= this.minQty && size <= this.cap).sort((a, b) => a - b);
        },

        price(amount) {
            return money(amount * (raffle?.price ?? 0));
        },

        setQty(value) {
            const amount = parseInt(value, 10) || this.minQty;
            this.qty = Math.min(Math.max(amount, this.minQty), Math.max(this.cap, this.minQty));
        },

        /** Botão do painel: modo random guarda a quantidade no carrinho; modo pick sorteia números livres no cliente. */
        takeLucky() {
            if (!randomMode) {
                this.addRandom(this.qty);
                return;
            }
            this.$store.cart.setQuantity(this.qty);
            haptic();
            toast(tc('random_set_done', this.$store.cart.quantity));
        },

        /** Todos os livres da rifa (inclui os que já estão no carrinho, para poder desmarcar). */
        get freeNumbers() {
            return scanStatus(this.$store.cart.status, this.total).free;
        },

        /** Livres ainda não exibidos no filtro "só disponíveis". */
        get freeRemaining() {
            return Math.max(0, this.freeNumbers.length - this.freeLimit);
        },

        showMoreFree() {
            this.freeLimit += FREE_PAGE;
        },

        /** Números exibidos: livres (filtro ligado) ou a faixa atual. */
        get visible() {
            if (this.onlyFree) {
                return this.freeNumbers.slice(0, this.freeLimit);
            }
            const start = this.band * BAND + 1;
            const end = Math.min(start + BAND - 1, this.total);
            const list = [];
            for (let n = start; n <= end; n++) {
                list.push(n);
            }
            return list;
        },

        /** Sufixo da opção da faixa: só avisa quando está quase cheia. */
        bandNote(item) {
            if (item.free === 0) {
                return ` · ${t('band_sold_out')}`;
            }
            return item.free <= LOW_FREE ? ` · ${tc('band_free', item.free)}` : '';
        },

        /** Aviso abaixo da navegação quando a faixa atual está quase cheia. */
        get lowNote() {
            const item = this.bands[this.band];
            if (this.onlyFree || this.bands.length < 2 || !item || item.free > LOW_FREE) {
                return '';
            }
            return item.free ? tc('band_low', item.free) : t('band_empty');
        },

        /** Estado visual: S selecionado, M meu reservado, senão D/R/U. */
        state(number) {
            const store = this.$store.cart;
            if (store.has(number)) {
                return 'S';
            }
            if (store.isMine(number)) {
                return 'M';
            }
            return store.statusOf(number);
        },

        ariaLabel(number) {
            return t('number_aria', { number: label(number), state: t(`state_${this.state(number)}`) });
        },

        pick(number, element) {
            const store = this.$store.cart;
            const adding = !store.has(number);
            store.toggle(number);
            if (adding && store.has(number)) {
                haptic();
            }
            replay(element, 'rf-pop');
        },

        /** Stagger de 40 ms nos números escolhidos visíveis; a navegação de faixas pulsa para os que estão fora da tela. */
        animateAdded(numbers) {
            this.$nextTick(() => {
                let outside = false;
                let delay = 0;
                [...numbers]
                    .sort((a, b) => a - b)
                    .forEach((number) => {
                        const element = document.getElementById(`rf-n-${number}`);
                        if (element && isOnScreen(element)) {
                            replay(element, 'rf-pop', delay);
                            delay += 40;
                        } else {
                            outside = true;
                        }
                    });
                if (outside) {
                    replay(this.$refs.nav, 'rf-ping');
                }
            });
        },

        goTo(number) {
            this.mode = 'pick';
            const freeIndex = this.onlyFree ? this.freeNumbers.indexOf(number) : -1;
            if (freeIndex >= 0) {
                this.freeLimit = Math.max(this.freeLimit, Math.ceil((freeIndex + 1) / FREE_PAGE) * FREE_PAGE);
            } else {
                this.onlyFree = false; // número ocupado: mostra na faixa dele
            }
            this.band = Math.floor((number - 1) / BAND);
            this.highlight = number;
            this.$nextTick(() => {
                document.getElementById(`rf-n-${number}`)?.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
            });
            clearTimeout(this.highlightTimer);
            this.highlightTimer = setTimeout(() => (this.highlight = null), 2500);
        },

        nextFree(from) {
            const status = this.$store.cart.status;
            for (let step = 0; step < this.total; step++) {
                const n = ((from - 1 + step) % this.total) + 1;
                if (status[n - 1] === 'D' && !this.$store.cart.has(n)) {
                    return n;
                }
            }
            return null;
        },

        search() {
            const number = parseInt(this.query, 10);
            this.suggestion = null;
            this.searchMessage = '';
            if (!number || number < 1 || number > this.total) {
                this.searchMessage = t('search_range', { from: label(1), to: label(this.total) });
                return;
            }
            this.goTo(number);
            if (!this.$store.cart.isAvailable(number) && !this.$store.cart.has(number)) {
                this.suggestion = this.nextFree(number);
                this.searchMessage = this.suggestion
                    ? t('search_taken_suggest', { number: label(number), suggestion: label(this.suggestion) })
                    : t('search_taken_none', { number: label(number) });
            }
        },

        takeSuggestion() {
            if (this.suggestion) {
                this.$store.cart.toggle(this.suggestion);
                this.goTo(this.suggestion);
                this.suggestion = null;
                this.searchMessage = '';
            }
        },

        /** Sorteia `amount` números livres que ainda não estão no carrinho. */
        randomFree(amount) {
            const status = this.$store.cart.status;
            const inCart = new Set(this.$store.cart.numbers);
            const pool = [];
            for (let n = 1; n <= status.length; n++) {
                if (status[n - 1] === 'D' && !inCart.has(n)) {
                    pool.push(n);
                }
            }
            for (let i = pool.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1));
                [pool[i], pool[j]] = [pool[j], pool[i]];
            }
            return pool.slice(0, amount);
        },

        addRandom(amount) {
            const numbers = this.$store.cart.addMany(this.randomFree(amount));
            this.animateAdded(numbers);
            this.setQty(this.qty); // mantém a quantidade dentro do que sobrou livre
            if (numbers.length) {
                haptic();
            }
            toast(numbers.length ? tc('random_done', numbers.length) : t('random_none'));
        },
    };
}

/** Barra fixa + drawer de checkout: telefone -> (se novo) nome -> reserva -> pagamento. */
function raffleCheckout() {
    const tweens = {}; // controles do motion fora do proxy reativo do Alpine

    return {
        open: false,
        expanded: false,
        mode: 'pay',
        step: 'phone',
        phone: '',
        name: '',
        email: '',
        /** Passo do e-mail sem telefone conhecido nesta aba (sessão anterior): pede o telefone junto. */
        emailNeedsPhone: false,
        requireEmail: Boolean(raffle?.requireEmail),
        /** O prazo da reserva acabou com o drawer aberto. */
        reservationExpired: false,
        error: '',
        notice: '',
        loading: false,
        result: null,
        expiresAt: null,
        remaining: '',
        urgent: false,
        timer: null,
        pixHtml: '',
        mine: { reserved: [], paid: [], total_pay_label: '', pending_payment: null, unknownPhone: false },
        shownCount: 0,
        shownTotal: 0,
        mercadoPago: raffle?.endpoints.mercadoPago ?? null,
        /** Pix na conta Mercado Pago do dono (baixa automática); null = Pix manual pela chave do dono. */
        pixEndpoint: raffle?.endpoints.pix ?? null,
        pix: { state: 'idle', code: '', qrImage: '', message: '', statusUrl: null },
        pixDocument: '', // CPF pedido por alguns gateways (ex.: Asaas); só em memória, nunca salvo no navegador
        pixPoll: null,
        /** Contador regressivo do Pix (vencimento do QR Code no Mercado Pago). */
        pixExpiresAt: null,
        pixRemaining: '',
        pixTimer: null,
        paidNumbers: '',
        /** Pagamento recebido com ocorrência (o dono resolve): texto mostrado no lugar da celebração. */
        paidIssue: '',
        finishUrl: raffle?.endpoints.finish ?? '#',
        label,

        init() {
            this.pixHtml = this.$refs.initialPix?.innerHTML.trim() ?? '';
            this.shownCount = this.cart.count;
            this.shownTotal = this.totalValue;
            this.$watch('cart.count', (value) => this.tween('shownCount', value, this.$refs.count));
            this.$watch('totalValue', (value) => this.tween('shownTotal', value, this.$refs.total));
            // Fora do passo de pagamento não há Pix a acompanhar; ao voltar, showPayment() gera/reaproveita e retoma
            this.$watch('step', (step) => step !== 'pay' && this.stopPixPoll());
            document.addEventListener('visibilitychange', () => this.onVisible());
        },

        /** De volta à aba: confere o Pix na hora (o pagamento costuma ser feito no app do banco, fora da página). */
        onVisible() {
            if (document.hidden || this.step !== 'pay' || !this.pixPoll) {
                return;
            }
            this.pixTick();
            this.checkPix();
        },

        /** Tween numérico (motion) + pulse no valor da barra; instantâneo em reduced-motion. */
        tween(key, to, element) {
            tweens[key]?.stop();
            if (reducedMotion() || !this.visible || !motionLib) {
                this[key] = to;
                return;
            }
            tweens[key] = motionLib.animateValue({
                keyframes: [this[key], to],
                duration: 350,
                ease: 'easeOut',
                onUpdate: (value) => (this[key] = value),
            });
            replay(element, 'rf-bump');
        },

        get countLabel() {
            return Math.round(this.shownCount);
        },

        get shownTotalLabel() {
            return money(this.shownTotal);
        },

        get cart() {
            return this.$store.cart;
        },

        get visible() {
            return this.cart.count > 0 || this.cart.myReserved.length > 0;
        },

        get sorted() {
            return [...this.cart.numbers].sort((a, b) => a - b);
        },

        get totalValue() {
            return this.cart.count > 0 ? this.cart.total : this.cart.myReserved.length * (raffle?.price ?? 0);
        },

        get totalLabel() {
            return money(this.totalValue);
        },

        get canPay() {
            return (this.cart.count > 0 && !this.cart.belowMin) || (this.cart.count === 0 && this.cart.myReserved.length > 0);
        },

        get payLabel() {
            if (this.cart.belowMin) {
                return tc('min_hint', minPerOrder, { min: minPerOrder });
            }
            return this.canPay ? t('pay_label', { total: this.totalLabel }) : t('pick_at_least_one');
        },

        /** Lista de números escolhidos na barra (no modo random ainda não há números). */
        get listable() {
            return this.cart.count > 0 && !randomMode;
        },

        /** Prazo configurado da reserva ("30 minutos"); vazio = sem expiração automática. */
        get holdLabel() {
            const minutes = Number(raffle?.reservationMinutes) || 0;
            return minutes > 0 ? durationLabel(minutes) : '';
        },

        /** Horário-limite da reserva atual. */
        get deadline() {
            return deadlineLabel(this.expiresAt);
        },

        /** "Meus números": horário-limite dos reservados (quando a rifa tem expiração). */
        get mineDeadline() {
            return this.mine.expires_at ? deadlineLabel(new Date(this.mine.expires_at)) : '';
        },

        /** Texto final (sem tween) anunciado pelo leitor de tela quando o carrinho muda. */
        get liveSummary() {
            const count = this.cart.count;
            return count > 0 ? tc('live_summary', count, { total: this.totalLabel }) : '';
        },

        get mineCount() {
            return this.mine.reserved.length + this.mine.paid.length;
        },

        get payTotalLabel() {
            return this.result?.total_pay_label ?? money(this.cart.myReserved.length * (raffle?.price ?? 0));
        },

        get payNumbers() {
            return [...this.cart.myReserved].sort((a, b) => a - b).map(label).join(', ');
        },

        /** "Meus números": há um Pix gerado esperando pagamento (o botão volta a ele, sem cobrar de novo). */
        get minePendingPix() {
            return this.mine.pending_payment?.method === 'pix';
        },

        /** "Meus números": pagamento com cartão em análise; outro pagamento agora poderia cobrar em dobro. */
        get mineInReview() {
            return this.mine.pending_payment?.in_review === true;
        },

        /** Abre o checkout; mode 'lookup' identifica pelo telefone e mostra "meus números" no próprio drawer. */
        start(mode = 'pay') {
            this.mode = mode;
            this.error = '';
            this.notice = '';
            this.open = true;
            if (mode === 'lookup') {
                this.cart.customer ? this.loadMine() : this.askPhone();
                return;
            }
            if (!this.cart.customer) {
                this.step = 'phone';
                this.focus('rf-phone');
            } else if (this.cart.count > 0 && this.requireEmail && this.cart.customer.hasEmail === false) {
                this.askEmail();
            } else if (this.cart.count > 0) {
                this.reserve();
            } else {
                this.showPayment(null);
            }
        },

        close() {
            this.open = false;
            clearInterval(this.timer);
        },

        focus(id) {
            this.$nextTick(() => setTimeout(() => document.getElementById(id)?.focus(), 50));
        },

        async identify() {
            this.error = '';
            if (this.phone.replace(/\D/g, '').length < 10) {
                this.error = t('invalid_phone');
                return;
            }
            if (this.step === 'name' && this.name.trim().length < 2) {
                this.error = t('ask_name');
                return;
            }
            // Cadastro novo numa rifa que exige e-mail: o e-mail vai junto com o nome
            const withEmail = this.step === 'name' && this.requireEmail && this.mode !== 'lookup';
            if (withEmail && !validEmail(this.email)) {
                this.error = t('invalid_email');
                return;
            }
            this.loading = true;
            try {
                const { ok, needsName, data } = await this.cart.register(this.phone, this.step === 'name' ? this.name : '', withEmail ? this.email.trim() : '');
                if (ok) {
                    if (this.mode === 'lookup') {
                        await this.loadMine();
                        return;
                    }
                    await (this.cart.count > 0 ? this.reserve() : this.showPayment(null));
                } else if (needsName && this.mode === 'lookup') {
                    // Telefone sem cadastro: não há números a mostrar (nada de pedir nome só para consultar)
                    this.mine = { reserved: [], paid: [], total_pay_label: '', pending_payment: null, unknownPhone: true };
                    this.step = 'mine';
                } else if (needsName) {
                    this.step = 'name';
                    this.focus('rf-name');
                } else {
                    this.error = data.errors?.email?.[0] ?? data.message ?? t('generic_error');
                }
            } catch {
                this.error = t('offline');
            } finally {
                this.loading = false;
            }
        },

        /** A rifa exige e-mail e o colaborador ainda não tem: pede antes de reservar. */
        askEmail() {
            this.error = '';
            this.emailNeedsPhone = this.phone.replace(/\D/g, '').length < 10;
            this.step = 'email';
            this.focus(this.emailNeedsPhone ? 'rf-email-phone' : 'rf-email');
        },

        /** Grava o e-mail pelo cadastro rápido e tenta reservar de novo. */
        async submitEmail() {
            this.error = '';
            if (this.phone.replace(/\D/g, '').length < 10) {
                this.error = t('invalid_phone');
                return;
            }
            if (!validEmail(this.email)) {
                this.error = t('invalid_email');
                return;
            }
            this.loading = true;
            try {
                const { ok, needsName, data } = await this.cart.register(this.phone, this.name, this.email.trim());
                if (ok) {
                    await this.reserve();
                } else if (needsName) {
                    this.step = 'name';
                    this.focus('rf-name');
                } else {
                    this.error = data.errors?.email?.[0] ?? data.message ?? t('generic_error');
                }
            } catch {
                this.error = t('offline');
            } finally {
                this.loading = false;
            }
        },

        askPhone() {
            this.step = 'phone';
            this.name = '';
            this.focus('rf-phone');
        },

        /** Busca os números (pagos e reservados) do colaborador logado nesta rifa. */
        async loadMine() {
            this.step = 'loading';
            this.error = '';
            try {
                const { ok, status, data } = await getJson(raffle.endpoints.mine);
                if (status === 401) {
                    this.cart.customer = null;
                    this.askPhone();
                    return;
                }
                if (!ok) {
                    this.step = 'error';
                    this.error = data?.message ?? t('generic_error');
                    return;
                }
                this.cart.customer = { ...data.customer, hasEmail: this.cart.customer?.hasEmail };
                this.cart.myReserved = data.reserved;
                this.cart.expiresAt = data.expires_at ?? null;
                if (data.pix_html) {
                    this.pixHtml = data.pix_html;
                }
                this.mine = { ...data, unknownPhone: false };
                this.step = 'mine';
            } catch {
                this.step = 'error';
                this.error = t('offline');
            }
        },

        /** Da consulta para o pagamento dos números ainda reservados. */
        payReserved() {
            this.mode = 'pay';
            this.showPayment({ total_pay_label: this.mine.total_pay_label });
        },

        /** Consulta com outro telefone. */
        switchPhone() {
            this.phone = '';
            this.error = '';
            this.askPhone();
        },

        async reserve() {
            this.step = 'reserving';
            this.error = '';
            try {
                const { ok, needsRegister, needsEmail, data } = await this.cart.reserve();
                if (needsRegister) {
                    this.cart.customer = null;
                    this.step = 'phone';
                    this.focus('rf-phone');
                    return;
                }
                if (needsEmail) {
                    if (this.cart.customer) {
                        this.cart.customer.hasEmail = false;
                    }
                    this.askEmail();
                    return;
                }
                if (!ok) {
                    this.step = 'error';
                    this.error = data?.message ?? t('reserve_failed');
                    return;
                }
                const conflicts = data.conflicts;
                if (conflicts.length) {
                    this.notice = t('conflicts', { numbers: listLabel(conflicts) });
                    toast(this.notice);
                    this.$nextTick(() => {
                        replay(this.$refs.notice, 'rf-shake');
                        conflicts.forEach((number) => replay(document.getElementById(`rf-n-${number}`), 'rf-shake'));
                    });
                }
                if (!data.reserved.length && !this.cart.myReserved.length) {
                    this.step = 'error';
                    this.error = t('none_reserved');
                    return;
                }
                if (randomMode && data.reserved.length) {
                    toast(tc('random_reserved', data.reserved.length, { numbers: listLabel(data.reserved) }));
                }
                this.showPayment(data);
            } catch {
                this.step = 'error';
                this.error = t('offline');
            }
        },

        showPayment(data) {
            rememberPaid(this.cart.customer); // base para detectar o pagamento confirmado na próxima visita
            this.result = data;
            if (data?.pix_html) {
                this.pixHtml = data.pix_html;
            }
            // Prazo real da reserva: o da resposta ou o que o servidor mandou com a página / "meus números"
            const expiresAt = data?.expires_at ?? this.cart.expiresAt;
            this.expiresAt = expiresAt ? new Date(expiresAt) : null;
            this.reservationExpired = false;
            this.step = 'pay';
            this.startTimer();
            if (this.pixEndpoint && this.cart.myReserved.length) {
                this.loadPix();
            }
        },

        startTimer() {
            clearInterval(this.timer);
            this.tick();
            if (this.expiresAt) {
                this.timer = setInterval(() => this.tick(), 1000);
            }
        },

        /** Gera (ou reaproveita, no servidor) o Pix dos números reservados e passa a acompanhar o status. */
        async loadPix() {
            this.stopPixPoll();
            this.pix = { state: 'loading', code: '', qrImage: '', message: '', statusUrl: null };
            try {
                const body = this.pixDocument ? { document: this.pixDocument } : {};
                const { ok, status, data } = await postJson(this.pixEndpoint, body);
                if (status === 401) {
                    this.cart.customer = null;
                    this.askPhone();
                    return;
                }
                // O gateway do dono pede o CPF do comprador para gerar o Pix
                if (status === 422 && ['document_required', 'document_invalid'].includes(data?.code)) {
                    this.pix = { ...this.pix, state: 'document', message: data.code === 'document_invalid' ? data.message : '' };
                    return;
                }
                if (!ok || !data.qr_code) {
                    // 409 checkout_in_review: cartão em análise nesta rifa; gerar Pix de novo não adianta
                    this.pix = { ...this.pix, state: 'error', message: data?.message ?? t('pix_failed'), inReview: data?.code === 'checkout_in_review' };
                    return;
                }
                if (this.step !== 'pay') {
                    return; // saiu do pagamento enquanto o Pix era gerado: nada a acompanhar
                }
                this.pix = { state: 'ready', code: data.qr_code, qrImage: data.qr_code_base64, message: '', statusUrl: data.status_url };
                if (data.total_pay_label) {
                    this.result = { ...(this.result ?? {}), total_pay_label: data.total_pay_label };
                }
                if (data.expires_at && !this.expiresAt) {
                    this.expiresAt = new Date(data.expires_at);
                    this.startTimer();
                }
                this.startPixTimer(data.expires_at);
                this.pixPoll = setInterval(() => this.checkPix(), 5000);
            } catch {
                this.pix = { ...this.pix, state: 'error', message: t('offline') };
            }
        },

        /** Envia o CPF pedido pelo gateway e gera o Pix. */
        submitPixDocument() {
            if (this.pixDocument.replace(/\D/g, '').length !== 11) {
                this.pix = { ...this.pix, state: 'document', message: t('pix_document_invalid') };
                return;
            }
            this.loadPix();
        },

        stopPixPoll() {
            clearInterval(this.pixPoll);
            this.pixPoll = null;
            clearInterval(this.pixTimer);
            this.pixTimer = null;
        },

        startPixTimer(expiresAt) {
            clearInterval(this.pixTimer);
            this.pixExpiresAt = expiresAt ? new Date(expiresAt) : null;
            this.pixTick();
            if (this.pixExpiresAt) {
                this.pixTimer = setInterval(() => this.pixTick(), 1000);
            }
        },

        /**
         * Atualiza o "vence em mm:ss". No vencimento mostra "Pix expirado" com o botão de gerar outro,
         * mas continua consultando: um Pix pago no último segundo ainda é confirmado aqui.
         */
        pixTick() {
            if (!this.pixExpiresAt) {
                this.pixRemaining = '';
                return;
            }
            const seconds = Math.max(0, Math.floor((this.pixExpiresAt - Date.now()) / 1000));
            this.pixRemaining = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
            if (seconds === 0) {
                clearInterval(this.pixTimer);
                this.pixTimer = null;
                if (this.pix.state === 'ready') {
                    this.pix = { ...this.pix, state: 'expired', message: t('pix_expired') };
                }
            }
        },

        /** Polling do status (o servidor consulta o Mercado Pago no máximo a cada 15 s; o webhook costuma chegar antes). */
        async checkPix() {
            if (!this.pix.statusUrl || document.hidden) {
                return;
            }
            const statusUrl = this.pix.statusUrl;
            try {
                const { ok, data } = await getJson(statusUrl);
                if (!ok) {
                    return;
                }
                if (!this.pixPoll || statusUrl !== this.pix.statusUrl) {
                    return; // o colaborador saiu do pagamento ou gerou outro Pix enquanto a consulta estava no ar
                }
                if (data.status === 'approved') {
                    this.onPixPaid(data);
                } else if (data.status === 'pending') {
                    if (data.expires_at && new Date(data.expires_at).getTime() !== this.pixExpiresAt?.getTime()) {
                        this.startPixTimer(data.expires_at);
                    }
                } else if (['expired', 'rejected', 'superseded', 'refunded'].includes(data.status)) {
                    this.onPixClosed(data);
                }
            } catch {
                // sem conexão: tenta de novo no próximo ciclo
            }
        },

        /** Pix que não vale mais (vencido, recusado, substituído por outro ou estornado): o colaborador gera um novo. */
        onPixClosed(data) {
            this.stopPixPoll();
            this.syncMine(data);
            this.pixRemaining = '';
            this.pix = { ...this.pix, state: data.status, message: data.issue_message ?? t(`pix_${data.status}`) };
        },

        /** Grade e "meus números" a partir da resposta do servidor (estorno libera números; aprovação os marca como pagos). */
        syncMine(data) {
            const before = raffle.mine.paid ?? [];
            const newlyPaid = data.paid.filter((number) => !before.includes(number));
            const released = before.filter((number) => !data.paid.includes(number) && !data.reserved.includes(number));
            raffle.mine.paid = data.paid;
            this.cart.myReserved = data.reserved;
            this.cart.markStatus(newlyPaid, 'U');
            this.cart.markStatus(released, 'D');
            rememberPaid(this.cart.customer);
            return newlyPaid;
        },

        onPixPaid(data) {
            this.stopPixPoll();
            const newlyPaid = this.syncMine(data);
            const confirmed = data.confirmed?.length ? data.confirmed : newlyPaid;
            clearInterval(this.timer);
            this.remaining = '';
            this.pixRemaining = '';
            this.paidNumbers = listLabel(confirmed);
            this.paidIssue = data.issue_message ?? '';
            this.pix = { ...this.pix, state: 'paid' };
            this.open = true;
            this.step = 'paid';
            if (this.paidIssue) {
                toast(this.paidIssue);
                return;
            }
            toast(t('payment_confirmed', { numbers: this.paidNumbers, date: raffle.drawDate }));
            celebrate();
        },

        tick() {
            if (!this.expiresAt) {
                this.remaining = '';
                this.urgent = false;
                return;
            }
            const seconds = Math.max(0, Math.floor((this.expiresAt - Date.now()) / 1000));
            this.remaining = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
            this.urgent = seconds <= 120;
            if (seconds === 0) {
                clearInterval(this.timer);
                // Prazo da reserva acabou: os números voltam ao sorteio na próxima liberação (a cada 5 min)
                if (raffle?.reservationMinutes) {
                    this.remaining = '';
                    this.reservationExpired = true;
                }
            }
        },
    };
}

/** "agora", "há 5 minutos", "há 2 horas", "há 3 dias" no idioma da página. */
const relativeTime = (() => {
    let format;
    try {
        format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    } catch {
        format = new Intl.RelativeTimeFormat('pt-BR', { numeric: 'auto' });
    }

    return (isoDate) => {
        const minutes = Math.round((Date.now() - new Date(isoDate).getTime()) / 60000);
        if (!Number.isFinite(minutes) || minutes < 1) {
            return format.format(0, 'second');
        }
        if (minutes < 60) {
            return format.format(-minutes, 'minute');
        }
        const hours = Math.round(minutes / 60);

        return hours < 24 ? format.format(-hours, 'hour') : format.format(-Math.round(hours / 24), 'day');
    };
})();

/**
 * Avisos "Maria comprou o nº 036" sobre a foto do prêmio (opção show_purchase_alerts do dono).
 * Só compras pagas reais vindas do servidor; passa uma vez por elas (da mais antiga para a mais nova),
 * com no máximo 2 avisos visíveis, e para. Nada é inventado nem repetido.
 */
function rafflePurchaseAlerts() {
    const purchases = [...(raffle?.purchaseAlerts ?? [])].reverse();
    const visibleMax = 2;
    const firstDelay = 1200;
    const interval = 3500;

    return {
        alerts: [],
        timers: [],
        init() {
            if (purchases.length === 0) {
                return;
            }
            purchases.forEach((purchase, index) => {
                this.timers.push(setTimeout(() => this.push(purchase, index), firstDelay + index * interval));
            });
            this.timers.push(setTimeout(() => (this.alerts = []), firstDelay + purchases.length * interval + 2500));
        },
        destroy() {
            this.timers.forEach(clearTimeout);
        },
        push(purchase, index) {
            const text = purchase.count === 1
                ? t('purchase_one', { name: purchase.name, number: label(purchase.number) })
                : tc('purchase_many', purchase.count, { name: purchase.name });
            this.alerts = [...this.alerts, { id: index, text, ago: relativeTime(purchase.paidAt) }].slice(-visibleMax);
        },
    };
}

/** Avisos curtos (toast) disparados pelo evento "rf-toast". */
function raffleToast() {
    return {
        message: '',
        timer: null,
        show(message) {
            this.message = message;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => (this.message = ''), 2600);
        },
    };
}

/** Copiar o código Pix (substitui a função inline do template legado, que não roda via x-html). */
window.copyCodeQrCode = async function copyCodeQrCode() {
    const input = document.getElementById('codeQrCode');
    if (!input) {
        return;
    }
    if (!(await copyText(input.value))) {
        input.select();
        document.execCommand('copy');
    }
    haptic();
    flashCopied(document.querySelector('.rf-pix [onclick*="copyCodeQrCode"]'), t('pix_copied'));
};

/** Compartilhar a rifa (Web Share API, senão copia o link com "✓ Link copiado!" no botão). */
window.shareRaffle = async function shareRaffle(button = null) {
    const url = window.location.href.split('?')[0];
    if (navigator.share) {
        try {
            await navigator.share({ title: document.title, text: t('share_text'), url });
            return;
        } catch (error) {
            if (error?.name === 'AbortError') {
                return; // usuário cancelou
            }
        }
    }
    if (await copyText(url)) {
        flashCopied(button, t('link_copied'));
    } else {
        window.prompt(t('copy_link_prompt'), url);
    }
};

/** Galeria do prêmio: Swiper (já carregado pelo layout) com proporção 4:5 + zoom no GLightbox. */
function initGallery() {
    const element = document.querySelector('.rf-hero__swiper');
    if (!element || !window.Swiper || element.swiper) {
        return;
    }
    window.GLightbox?.({ selector: '.rf-hero__swiper .glightbox' });
    new window.Swiper(element, {
        loop: element.querySelectorAll('.swiper-slide').length > 1,
        speed: 400,
        pagination: { el: element.querySelector('.swiper-pagination'), clickable: true },
    });
}

/** Seletor de idioma (<details>): fecha ao clicar fora ou com Esc (devolvendo o foco ao botão). */
document.addEventListener('click', (event) => {
    document.querySelectorAll('.rf-locale[open]').forEach((menu) => {
        if (!menu.contains(event.target)) {
            menu.open = false;
        }
    });
});
document.addEventListener('keydown', (event) => {
    const menu = event.key === 'Escape' ? document.querySelector('.rf-locale[open]') : null;
    if (menu) {
        menu.open = false;
        menu.querySelector('summary')?.focus();
    }
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initGallery);
} else {
    initGallery();
}

window.Alpine = Alpine;
Alpine.plugin(mask);
Alpine.plugin(collapse);
Alpine.magic('t', () => t);
Alpine.magic('tc', () => tc);
Alpine.store('cart', cart);
Alpine.data('raffleGrid', raffleGrid);
Alpine.data('raffleCheckout', raffleCheckout);
Alpine.data('raffleToast', raffleToast);
Alpine.data('rafflePurchaseAlerts', rafflePurchaseAlerts);
Alpine.start();
checkPaymentConfirmed();
