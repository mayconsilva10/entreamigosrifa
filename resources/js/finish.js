/**
 * Página de finalização do pagamento (/checkoutFinish/{codigo}).
 * Pagamento confirmado ([data-celebrate]): confete em duas rajadas laterais, sincronizado com o ícone.
 * Uma vez por pagamento na sessão, para um F5 não repetir a festa.
 */
const card = document.querySelector('[data-celebrate]');
const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function alreadyCelebrated() {
    const key = `rf-finish-celebrated:${location.pathname}`;
    try {
        if (sessionStorage.getItem(key)) {
            return true;
        }
        sessionStorage.setItem(key, '1');
    } catch {
        // sem sessionStorage: comemora mesmo assim
    }

    return false;
}

async function celebrate() {
    try {
        const { default: confetti } = await import('canvas-confetti');
        const colors = ['#00a859', '#820ad1', '#f5b301', '#ff7a45', '#ffffff'];
        const shot = (originX, angle) =>
            confetti({ particleCount: 70, angle, spread: 60, startVelocity: 55, origin: { x: originX, y: 0.65 }, colors, disableForReducedMotion: true });

        shot(0, 60);
        shot(1, 120);
        setTimeout(() => confetti({ particleCount: 90, spread: 100, origin: { y: 0.35 }, colors, disableForReducedMotion: true }), 350);
    } catch {
        // falha ao carregar o chunk: sem confete, sem problema
    }
}

if (card && !reducedMotion && !alreadyCelebrated()) {
    // Espera o ícone de confirmação "estourar" (ver .rf-finish--success no raffle.css)
    setTimeout(celebrate, 650);
}
