/**
 * Landing (/) — simulador "monte sua rifa" + animações da página. Alpine, sem jQuery.
 *
 * Contrato com o servidor (HomeController::landingData), em <script type="application/json" id="st-data">:
 *   { locale, currency, decimal, thousands, fee, feeMinimum, feeCapPercent, feeCurrency, numbersMax, createUrl, i18n }
 * i18n = lang/{locale}/site_js.php. Nos templates: $t('chave', { param }).
 *
 * Fluxo: prêmio → meta (sugere 3 formatos de quantidade × preço) → revisão.
 * "Criar minha rifa" abre /admin/sortition/create?title=&numbers=&price= (preço com ponto decimal);
 * sem login, o painel pede cadastro e devolve a pessoa ao formulário já preenchido.
 *
 * Componentes: landing (estado do simulador, na raiz) e phone(source) — prévia da página da rifa,
 * 'demo' no hero (vende sozinha em loop) ou 'builder' (lê o estado do simulador e simula vendas sob demanda).
 */
import Alpine from 'alpinejs';
import { parseMoney } from './admin/raffle-form.js';
import { releaseFee } from './admin/release-fee.js';

const data = (() => {
    try {
        return JSON.parse(document.getElementById('st-data')?.textContent || '{}');
    } catch {
        return {};
    }
})();

const messages = data.i18n ?? {};
const locale = data.locale || document.documentElement.lang || 'pt-BR';
const currency = data.currency || 'BRL';
const fee = Number(data.fee) || 0;
const feeMinimum = Number(data.feeMinimum) || 0;
// Teto em % do valor total só vale na moeda da tarifa (sem câmbio), como em PlatformSetting::releaseFee().
const feeCapPercent = currency === (data.feeCurrency || 'BRL') ? Number(data.feeCapPercent) || 0 : 0;
const numbersMax = Number(data.numbersMax) || 100000;
const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

const integerFormat = new Intl.NumberFormat(locale, { maximumFractionDigits: 0 });
const percentFormat = new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 0 });
const feeCapLabel = new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 2 }).format(feeCapPercent / 100);
const moneyFormats = {};

function money(value, digits = 2) {
    moneyFormats[digits] ??= new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: digits, maximumFractionDigits: digits });
    return moneyFormats[digits].format(Number(value) || 0);
}

const currencySymbol = (() => {
    try {
        return new Intl.NumberFormat(locale, { style: 'currency', currency }).formatToParts(0).find((part) => part.type === 'currency')?.value ?? currency;
    } catch {
        return currency;
    }
})();

/** Valor no formato do idioma, sem símbolo (ex.: "10,00"), para os campos de texto. */
function decimalText(value) {
    return new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: false }).format(value);
}

/** Substitui :param (mais longos primeiro). Chave ausente = a própria chave. */
function t(key, params = {}) {
    const text = typeof messages[key] === 'string' ? messages[key] : key;
    return Object.keys(params)
        .sort((a, b) => b.length - a.length)
        .reduce((result, name) => result.split(`:${name}`).join(String(params[name])), text);
}

/* ---------------------------------------------------------------------------
 * Sugestões de formato (o "especialista"): para uma meta, 3 combinações de
 * quantidade × preço com quantidades e preços redondos, que somadas cobrem a meta.
 * ------------------------------------------------------------------------- */
const NICE_COUNTS = [10, 20, 25, 50, 100, 150, 200, 250, 300, 500, 1000, 1500, 2000, 2500, 3000, 5000, 10000, 20000, 50000, 100000];
const NICE_PRICES = [0.5, 1, 1.5, 2, 2.5, 3, 4, 5, 6, 7, 8, 10, 12, 15, 20, 25, 30, 35, 40, 50, 60, 70, 80, 100, 120, 150, 200, 250, 300, 400, 500];

function snapCount(value) {
    return NICE_COUNTS.reduce((best, count) => (Math.abs(count - value) < Math.abs(best - value) ? count : best), NICE_COUNTS[0]);
}

function nicePrice(value) {
    const found = NICE_PRICES.find((price) => price >= value - 1e-9);
    return found ?? Math.ceil(value / 50) * 50;
}

/** Preço-alvo: a meta dividida em 100 números (rápido), R$ 10 (equilíbrio) e R$ 2 (popular). */
export function suggestStrategies(goal) {
    if (!(goal > 0)) {
        return [];
    }
    const options = [goal / 100, 10, 2]
        .map((targetPrice) => {
            const count = Math.min(numbersMax, snapCount(goal / targetPrice));
            return { count, price: nicePrice(goal / count) };
        })
        .filter((option, index, list) => list.findIndex((other) => other.count === option.count) === index)
        .sort((a, b) => a.count - b.count);

    const kinds = options.length === 3 ? ['fast', 'balanced', 'cheap'] : options.length === 2 ? ['fast', 'balanced'] : ['balanced'];
    const icons = { fast: 'bi-lightning-charge-fill', balanced: 'bi-gem', cheap: 'bi-people-fill' };

    return options.map((option, index) => ({
        ...option,
        key: kinds[index],
        icon: icons[kinds[index]],
        name: t(`strategy_${kinds[index]}`),
        text: t(`strategy_${kinds[index]}_text`),
    }));
}

function scrollToId(id) {
    document.getElementById(id)?.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
}

/* ---------------------------------------------------------------------------
 * Componente raiz: simulador
 * ------------------------------------------------------------------------- */
Alpine.magic('t', () => t);

Alpine.data('landing', () => ({
    ideas: Array.isArray(messages.ideas) ? messages.ideas : [],
    goalPresets: Array.isArray(messages.goal_presets) ? messages.goal_presets : [],
    numbersMax,
    symbol: currencySymbol,
    title: '',
    goalText: '',
    numbers: 0,
    priceText: '',
    strategy: 'balanced',
    step: 1,
    error: null,
    menuOpen: false,
    scrolled: false,
    simulated: false,
    customOpen: false,

    init() {
        const onScroll = () => {
            this.scrolled = window.scrollY > 8;
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });

        // Meta nova recalcula o formato escolhido (a menos que a pessoa tenha ajustado à mão).
        this.$watch('goalText', () => {
            if (this.error === 'goal' && this.goal > 0) {
                this.error = null;
            }
            if (this.strategy !== null) {
                const option = this.strategies.find((item) => item.key === this.strategy) ?? this.strategies.find((item) => item.key === 'balanced');
                if (option) {
                    this.applyStrategy(option);
                }
            }
        });
        this.$watch('title', (value) => {
            if (this.error === 'title' && value.trim() !== '') {
                this.error = null;
            }
        });
    },

    money,
    int(value) {
        return integerFormat.format(Number(value) || 0);
    },
    percentLabel(value) {
        return percentFormat.format(Math.min(1, Math.max(0, Number(value) || 0)));
    },

    get goal() {
        return parseMoney(this.goalText);
    },
    get price() {
        return parseMoney(this.priceText);
    },
    get strategies() {
        return suggestStrategies(this.goal);
    },
    get potential() {
        return Math.round(this.numbers * this.price * 100) / 100;
    },
    /** Mesma regra de PlatformSetting::releaseFee() (release-fee.js); o teto já foi zerado acima se a moeda for outra. */
    get releaseCost() {
        return releaseFee({ fee, feeMinimum, feeCapPercent, feeCurrency: currency }, this.numbers, this.price, currency);
    },
    /** Explica quando o mínimo ou o teto mudaram a conta "números × tarifa". */
    get feeNote() {
        const base = Math.round(this.numbers * fee * 100) / 100;
        if (this.numbers <= 0 || Math.abs(this.releaseCost - base) < 0.005) {
            return '';
        }
        return this.releaseCost > base
            ? t('fee_minimum_applied', { minimum: money(feeMinimum) })
            : t('fee_cap_applied', { percent: feeCapLabel });
    },
    get belowGoal() {
        return this.goal > 0 && this.numbers > 0 && this.price > 0 && this.potential + 1e-9 < this.goal;
    },
    /** Números que precisam ser vendidos para bater a meta. */
    get toGoal() {
        return this.price > 0 ? Math.min(this.numbers, Math.ceil(this.goal / this.price - 1e-9)) : 0;
    },
    get createHref() {
        const params = new URLSearchParams();
        if (this.title.trim()) {
            params.set('title', this.title.trim().slice(0, 255));
        }
        if (this.numbers > 0) {
            params.set('numbers', String(this.numbers));
        }
        if (this.price > 0) {
            params.set('price', this.price.toFixed(2));
        }
        const query = params.toString();
        return `${data.createUrl || '/admin/sortition/create'}${query ? `?${query}` : ''}`;
    },

    setGoal(value) {
        this.goalText = decimalText(value).replace(/[.,]00$/, '');
    },
    pickIdea(idea, fromHero = false) {
        this.title = idea.title;
        if (idea.goal) {
            this.strategy = 'balanced';
            this.setGoal(idea.goal);
        }
        if (fromHero) {
            this.goTo(2, true);
        }
    },
    applyStrategy(option) {
        this.numbers = option.count;
        this.priceText = decimalText(option.price);
    },
    pickStrategy(option) {
        this.strategy = option.key;
        this.applyStrategy(option);
        this.error = null;
    },
    setNumbers(value) {
        this.strategy = null;
        this.numbers = Math.max(0, Math.floor(Number(value) || 0));
    },
    setPrice(value) {
        this.strategy = null;
        this.priceText = value;
    },

    /** Valida a etapa atual; devolve a etapa com erro (ou null). */
    invalidStep(upTo) {
        if (upTo >= 1 && this.title.trim() === '') {
            this.error = 'title';
            return 1;
        }
        if (upTo >= 2) {
            if (!(this.goal > 0) && !(this.numbers > 0 && this.price > 0)) {
                this.error = 'goal';
                return 2;
            }
            if (!(this.numbers >= 1 && this.numbers <= numbersMax)) {
                this.error = 'numbers';
                return 2;
            }
            if (!(this.price > 0)) {
                this.error = 'price';
                return 2;
            }
        }
        this.error = null;
        return null;
    },
    goTo(target, scroll = false) {
        let step = target;
        if (target > this.step || scroll) {
            const failed = this.invalidStep(target - 1);
            if (failed !== null) {
                step = failed;
            }
        }
        this.step = step;
        if (scroll) {
            scrollToId('st-wizard');
        }
        this.$nextTick(() => this.focusStep());
        if (this.step === 3 && !this.error) {
            setTimeout(() => window.dispatchEvent(new CustomEvent('st-simulate')), reducedMotion ? 0 : 450);
        }
    },
    focusStep() {
        const target = this.error
            ? this.$root.querySelector('.st-wizard [aria-invalid="true"]')
            : this.step === 1 ? this.$refs.title : this.step === 2 ? this.$refs.goal : this.$root.querySelector('.st-wizard .st-btn--cta');
        target?.focus({ preventScroll: true });
    },
    next() {
        this.goTo(Math.min(3, this.step + 1));
    },
    back() {
        this.error = null;
        this.step = Math.max(1, this.step - 1);
        this.$nextTick(() => this.focusStep());
    },
    startFromHero() {
        this.goTo(this.title.trim() ? 2 : 1, true);
    },
}));

/* ---------------------------------------------------------------------------
 * Páginas internas (termos, privacidade, encontrar rifa): cabeçalho/menu e
 * índice que acompanha a leitura (destaca a seção visível).
 * ------------------------------------------------------------------------- */
const WIDE_QUERY = window.matchMedia?.('(min-width: 1024px)');

Alpine.data('page', () => ({
    menuOpen: false,
    scrolled: false,

    init() {
        const onScroll = () => {
            this.scrolled = window.scrollY > 8;
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        this.initToc();
    },
    initToc() {
        const toc = this.$refs.toc;
        if (!toc) {
            return;
        }
        // No celular o índice começa fechado para não empurrar o texto para baixo.
        const syncOpen = () => {
            toc.open = WIDE_QUERY ? WIDE_QUERY.matches : true;
        };
        syncOpen();
        WIDE_QUERY?.addEventListener?.('change', syncOpen);

        const links = new Map([...toc.querySelectorAll('[data-toc-link]')].map((link) => [link.dataset.tocLink, link]));
        const sections = [...document.querySelectorAll('[data-toc-section]')];
        if (!sections.length) {
            return;
        }
        const setActive = (currentId) => {
            links.forEach((link, id) => {
                const active = currentId === id;
                link.classList.toggle('is-active', active);
                if (active) {
                    link.setAttribute('aria-current', 'location');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
        };

        // Seção atual = a última cujo título já passou da linha logo abaixo do cabeçalho
        // (a mesma altura do scroll-margin-top usado ao clicar no índice).
        let locked = null;
        const update = () => {
            if (locked) {
                return;
            }
            const header = document.querySelector('.st-header')?.offsetHeight ?? 0;
            const line = header + 40;
            let current = null;
            sections.forEach((section) => {
                if (section.getBoundingClientRect().top <= line) {
                    current = section.id;
                }
            });
            const atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
            setActive(atBottom ? sections[sections.length - 1].id : current);
        };

        let frame = 0;
        window.addEventListener(
            'scroll',
            () => {
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(update);
            },
            { passive: true },
        );

        // Clique no índice: marca na hora o item escolhido e segura até a rolagem suave terminar
        // (senão, perto do fim da página, uma seção curta nunca chegaria à linha).
        let release = 0;
        links.forEach((link, id) => {
            link.addEventListener('click', () => {
                setActive(id);
                locked = id;
                clearTimeout(release);
                release = setTimeout(() => {
                    locked = null;
                }, 900);
            });
        });
        window.addEventListener('wheel', () => (locked = null), { passive: true });
        window.addEventListener('touchstart', () => (locked = null), { passive: true });

        update();
    },
    closeTocOnMobile() {
        if (this.$refs.toc && !(WIDE_QUERY?.matches ?? true)) {
            this.$refs.toc.open = false;
        }
    },
}));

/* ---------------------------------------------------------------------------
 * Prévia no celular
 * ------------------------------------------------------------------------- */
const DEMO = { total: 100, price: 10 };
const GRID_CELLS = 40;
let toastSeq = 0;

function shuffled(length) {
    const list = Array.from({ length }, (_, index) => index);
    for (let i = list.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [list[i], list[j]] = [list[j], list[i]];
    }
    return list;
}

Alpine.data('phone', (source) => ({
    soldCount: 0,
    soldOut: false,
    toasts: [],
    order: [],
    timer: null,
    visible: false,

    init() {
        this.order = shuffled(GRID_CELLS);
        if (source === 'demo') {
            this.initDemo();
            return;
        }
        window.addEventListener('st-simulate', () => this.run());
        this.$watch('total', () => this.stop(true));
        this.$watch('screenPrice', () => this.stop(true));
    },
    destroy() {
        this.stop();
    },

    initDemo() {
        if (reducedMotion) {
            this.soldCount = Math.round(DEMO.total * 0.68);
            return;
        }
        const start = () => {
            if (!this.timer && !this.soldOut) {
                this.run();
            }
        };
        if (!('IntersectionObserver' in window)) {
            start();
            return;
        }
        new IntersectionObserver(([entry]) => {
            this.visible = entry.isIntersecting;
            if (entry.isIntersecting) {
                start();
            } else {
                this.stop();
            }
        }).observe(this.$el);
    },

    get total() {
        return source === 'demo' ? DEMO.total : Math.max(0, Number(this.numbers) || 0);
    },
    get screenPrice() {
        return source === 'demo' ? DEMO.price : this.price;
    },
    get screenTitle() {
        return source === 'demo' ? t('demo_title') : this.title.trim() || t('preview_title');
    },
    get coverIcon() {
        if (source === 'demo') {
            return 'bi-gift';
        }
        return this.ideas.find((idea) => idea.title === this.title)?.icon ?? 'bi-gift';
    },
    get percent() {
        return this.total > 0 ? Math.min(100, Math.round((this.soldCount / this.total) * 100)) : 0;
    },
    get raised() {
        return this.soldCount * (Number(this.screenPrice) || 0);
    },
    get shown() {
        return Math.min(this.total || GRID_CELLS, GRID_CELLS);
    },
    get hidden() {
        return Math.max(0, this.total - this.shown);
    },
    get moreLabel() {
        return t('more_numbers', { count: integerFormat.format(this.hidden) });
    },
    get cells() {
        const shown = this.total > 0 ? this.shown : GRID_CELLS;
        const digits = Math.min(3, String(Math.max(this.total, 10)).length);
        const soldShown = this.total > 0 ? Math.round((this.soldCount / this.total) * shown) : 0;
        const sold = new Set(this.order.filter((index) => index < shown).slice(0, soldShown));
        return Array.from({ length: shown }, (_, index) => ({
            n: index,
            label: String(index + 1).padStart(digits, '0'),
            sold: sold.has(index),
        }));
    },

    stop(reset = false) {
        clearInterval(this.timer);
        this.timer = null;
        if (reset) {
            this.soldCount = 0;
            this.soldOut = false;
            this.toasts = [];
        }
    },

    run() {
        if (this.total <= 0) {
            return;
        }
        this.stop(true);
        this.order = shuffled(GRID_CELLS);
        if (source === 'builder') {
            this.simulated = true;
        }
        if (reducedMotion) {
            this.soldCount = this.total;
            this.finish();
            return;
        }
        const buyers = Array.isArray(messages.demo_buyers) ? messages.demo_buyers : ['Ana'];
        const ticks = source === 'demo' ? 26 : 18;

        this.timer = setInterval(() => {
            const step = Math.max(1, Math.round((this.total / ticks) * (0.6 + Math.random() * 0.8)));
            this.soldCount = Math.min(this.total, this.soldCount + step);

            const name = buyers[Math.floor(Math.random() * buyers.length)];
            const number = String(1 + Math.floor(Math.random() * this.total)).padStart(2, '0');
            const toast = { id: ++toastSeq, text: t('bought', { name, number }) };
            this.toasts = [...this.toasts.slice(-1), toast];
            setTimeout(() => {
                this.toasts = this.toasts.filter((item) => item.id !== toast.id);
            }, 1800);

            if (this.soldCount >= this.total) {
                this.finish();
            }
        }, source === 'demo' ? 700 : 420);
    },

    finish() {
        clearInterval(this.timer);
        this.timer = null;
        this.soldOut = true;
        if (source === 'demo') {
            if (!reducedMotion) {
                setTimeout(() => {
                    this.soldOut = false;
                    this.soldCount = 0;
                    if (this.visible) {
                        this.run();
                    }
                }, 3200);
            }
            return;
        }
        if (!reducedMotion) {
            const rect = this.$el.getBoundingClientRect();
            import('canvas-confetti').then(({ default: confetti }) => {
                confetti({
                    particleCount: 90,
                    spread: 70,
                    startVelocity: 38,
                    origin: { x: (rect.left + rect.width / 2) / window.innerWidth, y: (rect.top + rect.height * 0.35) / window.innerHeight },
                    colors: ['#820ad1', '#00a859', '#ffb020', '#ff7a45'],
                    disableForReducedMotion: true,
                });
            });
        }
    },
}));

/* ---------------------------------------------------------------------------
 * Animações de rolagem, seletor de idioma
 * ------------------------------------------------------------------------- */
function initReveal() {
    const items = document.querySelectorAll('[data-reveal]');
    if (reducedMotion || !('IntersectionObserver' in window)) {
        items.forEach((item) => item.classList.add('is-visible'));
        return;
    }
    const observer = new IntersectionObserver(
        (entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                }
            });
        },
        { rootMargin: '0px 0px -10% 0px', threshold: 0.12 },
    );
    items.forEach((item) => observer.observe(item));
}

document.documentElement.classList.add('st-js');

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

window.Alpine = Alpine;
Alpine.start();
initReveal();
