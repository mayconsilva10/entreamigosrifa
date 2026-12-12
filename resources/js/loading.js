/**
 * Indicador global de carregamento (painel /admin e página da rifa).
 *
 * Objetivo: o usuário sempre vê que algo está sendo processado, nunca fica achando que o sistema travou.
 *
 *  - Barra de progresso fina no topo (.app-progress) enquanto houver:
 *      · requisição fetch em andamento (exceto as marcadas com { background: true }, ex.: polling);
 *      · navegação para outra página (clique em link, envio de formulário, form.submit()); para location.assign() chame appLoading.navigate().
 *    Aparece só após um pequeno atraso, para não piscar em respostas instantâneas.
 *  - Formulário enviado (não interceptado por JS): o botão de envio ganha spinner (.is-loading) e o
 *    formulário fica bloqueado contra duplo envio. Para desligar num formulário: data-no-loading.
 *  - window.appLoading.start() / .done() / .track(promise) para outros processamentos manuais.
 *  - Voltar pelo histórico (bfcache) limpa tudo (pageshow).
 */

const SHOW_DELAY_MS = 150;

let pending = 0;
let navigating = false;
let showTimer = null;
let bar = null;

function ensureBar() {
    if (bar?.isConnected) {
        return bar;
    }
    bar = document.createElement('div');
    bar.className = 'app-progress';
    bar.setAttribute('role', 'progressbar');
    bar.setAttribute('aria-hidden', 'true');
    bar.innerHTML = '<div class="app-progress__bar"></div>';
    document.body.appendChild(bar);

    return bar;
}

function render() {
    const busy = pending > 0 || navigating;
    document.documentElement.toggleAttribute('data-loading', busy);
    document.body?.setAttribute('aria-busy', busy ? 'true' : 'false');

    if (busy) {
        if (!showTimer && !bar?.classList.contains('is-active')) {
            showTimer = setTimeout(() => {
                showTimer = null;
                if (pending > 0 || navigating) {
                    const element = ensureBar();
                    element.classList.remove('is-done');
                    element.classList.add('is-active');
                }
            }, SHOW_DELAY_MS);
        }
        return;
    }

    clearTimeout(showTimer);
    showTimer = null;
    if (bar?.classList.contains('is-active')) {
        bar.classList.add('is-done');
        bar.classList.remove('is-active');
        setTimeout(() => bar?.classList.remove('is-done'), 400);
    }
}

export const appLoading = {
    start() {
        pending++;
        render();
    },
    done() {
        pending = Math.max(0, pending - 1);
        render();
    },
    /** Mantém a barra enquanto a promise não termina; devolve a própria promise. */
    track(promise) {
        this.start();
        return Promise.resolve(promise).finally(() => this.done());
    },
    /** Saindo da página: fica ativa até a próxima página carregar (ou o pageshow do bfcache). */
    navigate() {
        navigating = true;
        render();
    },
    reset() {
        navigating = false;
        pending = 0;
        render();
    },
};

/* ---------- fetch ---------- */
const nativeFetch = window.fetch.bind(window);
window.fetch = (input, init = {}) => {
    if (init?.background) {
        const { background, ...rest } = init;
        return nativeFetch(input, rest);
    }
    return appLoading.track(nativeFetch(input, init));
};

/* ---------- Navegação ---------- */
function isPageNavigation(link, event) {
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return false;
    }
    if (link.hasAttribute('download') || link.hasAttribute('data-no-loading') || (link.target && link.target !== '_self')) {
        return false;
    }
    const href = link.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('javascript:')) {
        return false;
    }
    let url;
    try {
        url = new URL(link.href, window.location.href);
    } catch {
        return false;
    }
    if (url.origin !== window.location.origin) {
        return false;
    }
    // Só troca de âncora na mesma página: não há carregamento.
    return !(url.pathname === window.location.pathname && url.search === window.location.search && url.hash !== '');
}

// Bolha no document: roda depois dos handlers dos elementos, então defaultPrevented já está definido.
document.addEventListener('click', (event) => {
    if (isPageNavigation(event.target.closest?.('a[href]'), event)) {
        appLoading.navigate();
    }
});

function markSubmitting(form, submitter) {
    const buttons = submitter ? [submitter] : [...form.querySelectorAll('button[type=submit], button:not([type])')].slice(0, 1);
    buttons.forEach((button) => {
        button.classList.add('is-loading');
        button.setAttribute('aria-disabled', 'true');
    });
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.hasAttribute('data-no-loading')) {
        return;
    }
    if (form.dataset.submitting === '1') {
        event.preventDefault();
        return;
    }
    form.dataset.submitting = '1';
    markSubmitting(form, event.submitter);
    if (form.target && form.target !== '_self') {
        // Abre em outra aba: libera de novo logo em seguida.
        setTimeout(() => clearSubmitting(form), 1500);
        return;
    }
    appLoading.navigate();
});

// form.submit() não dispara o evento "submit".
const nativeSubmit = HTMLFormElement.prototype.submit;
HTMLFormElement.prototype.submit = function submit() {
    if (!this.hasAttribute('data-no-loading') && (!this.target || this.target === '_self')) {
        appLoading.navigate();
    }
    return nativeSubmit.call(this);
};

function clearSubmitting(form) {
    delete form.dataset.submitting;
    form.querySelectorAll('.is-loading[aria-disabled="true"]').forEach((button) => {
        button.classList.remove('is-loading');
        button.removeAttribute('aria-disabled');
    });
}

window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-submitting]').forEach(clearSubmitting);
    appLoading.reset();
});

window.appLoading = appLoading;
