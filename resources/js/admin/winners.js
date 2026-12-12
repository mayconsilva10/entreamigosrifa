/**
 * Ganhadores e encerramento (/admin/sortition/{id}/winnerLottery).
 *
 * Dados: <script id="adm-winners-data">{ previewUrl, total, celebrate, pending }</script>.
 * Fluxo: digitar (lookup com debounce) ou pick(n) da Loteria → check() (GET previewUrl?number=n → comprador aparece)
 * → "Registrar ganhador" envia; se a prévia do número atual ainda não chegou, confere antes e envia em seguida.
 * Remover ganhador e encerrar a rifa passam por $store.confirm. Confetti (import dinâmico) após registrar um ganhador.
 */

function readData() {
    try {
        return JSON.parse(document.getElementById('adm-winners-data')?.textContent || '{}');
    } catch {
        return {};
    }
}

async function celebrate() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }
    try {
        const { default: confetti } = await import('canvas-confetti');
        confetti({ particleCount: 140, spread: 80, origin: { y: 0.6 }, zIndex: 1070, disableForReducedMotion: true });
    } catch {
        // sem confetti, sem problema
    }
}

export default function winners({ t, tc }) {
    return () => ({
        data: {},
        number: '',
        preview: null,
        error: '',
        loading: false,
        submitting: false,
        _checked: null,
        _timer: null,

        init() {
            this.data = readData();
            if (this.data.celebrate) {
                celebrate();
            }
        },

        pick(value) {
            this.number = value;
            this.check();
            this.$nextTick(() => {
                this.$refs.number?.scrollIntoView({ block: 'center', behavior: 'smooth' });
                document.getElementById('adm-winner-prize')?.focus({ preventScroll: true });
            });
        },

        reset() {
            this.preview = null;
            this.error = '';
            this._checked = null;
        },

        /** Digitação: limpa a prévia e busca o comprador após uma pausa. */
        lookup() {
            clearTimeout(this._timer);
            this.reset();
            if (this.number === '' || this.number === null) {
                return;
            }
            this._timer = setTimeout(() => this.check(), 400);
        },

        async check() {
            const value = parseInt(this.number, 10);
            this.reset();
            if (!value || value < 1) {
                this.error = t('winners_invalid');
                this.$refs.number?.focus();
                return false;
            }
            if (this.data.total && value > this.data.total) {
                this.error = t('winners_exceeded', { total: this.data.total });
                return false;
            }

            this.loading = true;
            try {
                const url = `${this.data.previewUrl}?number=${encodeURIComponent(value)}`;
                const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const body = await response.json().catch(() => ({}));
                if (value !== parseInt(this.number, 10)) {
                    return false; // resposta de um número que já foi trocado
                }
                if (!response.ok) {
                    this.error = body.message || t('error_generic');
                    return false;
                }
                this.preview = body;
                this._checked = value;
                return true;
            } catch {
                this.error = t('error_generic');
                return false;
            } finally {
                this.loading = false;
            }
        },

        /** "Registrar ganhador" (ou Enter): sem prévia do número atual, confere primeiro e envia se estiver tudo certo. */
        async submit(event) {
            if (this.submitting) {
                event.preventDefault();
                return;
            }
            if (this._checked === parseInt(this.number, 10) && this.preview) {
                this.submitting = true;
                return;
            }
            event.preventDefault();
            clearTimeout(this._timer);
            if (await this.check()) {
                this.submitting = true;
                this.$refs.form.submit();
            }
        },

        async confirmRemove(form) {
            const ok = await this.$store.confirm.ask({
                title: t('winners_remove_title', { number: form.dataset.label }),
                message: t('winners_remove_text'),
                confirmLabel: t('winners_remove_ok'),
                danger: true,
            });
            if (ok) {
                form.submit();
            }
        },

        async confirmFinish(form) {
            const pending = Number(this.data.pending) || 0;
            const message = [t('winners_finish_text'), pending > 0 ? tc('winners_finish_pending', pending, { count: pending }) : '']
                .filter(Boolean)
                .join(' ');
            const ok = await this.$store.confirm.ask({ title: t('winners_finish_title'), message, confirmLabel: t('winners_finish_ok') });
            if (ok) {
                form.querySelector('button[type=submit]')?.classList.add('is-loading');
                form.submit();
            }
        },
    });
}
