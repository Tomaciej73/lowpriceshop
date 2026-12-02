import pbChart from "./pbChart.js";
window.pbChart = pbChart;

window.accountEmailChallenge = (seconds) => ({
    remaining: Number(seconds) || 0,
    timer: null,
    async init() {
        this.timer = setInterval(() => { this.remaining = Math.max(0, this.remaining - 1); }, 1000);
        const token = new URLSearchParams(window.location.hash.slice(1)).get('token');
        if (token) {
            window.history.replaceState(null, '', window.location.pathname);
            await this.$wire.prepareLink(token);
        }
    },
    destroy() { clearInterval(this.timer); },
});

const clipboard = window.ClipboardJS ? new window.ClipboardJS('.copy-to-clipboard') : null;

clipboard?.on('success', (event) => {
    // ClipboardJS selects the target to run execCommand('copy'); clear the
    // highlight once the copy has completed.
    event.clearSelection?.();

    if (! event.trigger?.hasAttribute('data-copy-notify') || ! window.FilamentNotification) {
        return;
    }

    new window.FilamentNotification()
        .title(document.documentElement.lang === 'pl' ? 'Skopiowano do schowka' : 'Copied to clipboard')
        .success()
        .send();
});

window.copyToClipboard = function (id) {
    document.getElementById(id).select();
    document.execCommand('copy');
}

/**
 * On a touch screen a drag starts only after a long press.
 *
 * Without the delay, a finger that scrolls the dashboard over a card drags
 * the card. Filament's `x-sortable` directive takes no options, so this sets
 * defaults on `Sortable.create`, which the directive calls. Mouse drags start
 * at once, as before. If the finger moves during the long press, Sortable
 * cancels the drag and the page scrolls.
 */
const TOUCH_DRAG_DELAY_MS = 300;

function delaySortableTouchDrags() {
    const Sortable = window.Sortable;

    if (! Sortable || Sortable.pbTouchDelay) {
        return;
    }

    const create = Sortable.create;

    Sortable.create = (el, options = {}) => create.call(Sortable, el, {
        delay: TOUCH_DRAG_DELAY_MS,
        delayOnTouchOnly: true,
        ...options,
    });
    Sortable.pbTouchDelay = true;
}

// Patch now if Filament has set `window.Sortable`. Otherwise patch at
// `alpine:init`, before Alpine runs the `x-sortable` directives.
delaySortableTouchDrags();
document.addEventListener('alpine:init', delaySortableTouchDrags);

document.addEventListener('livewire:init', () => {
    Livewire.on('ui-locale-changed', () => Livewire.navigate(window.location.href));
    Livewire.hook('request', ({ respond, fail }) => {
        let reference = null;
        respond(({ response }) => { reference = response.headers.get('X-Request-ID'); });
        fail(({ status, preventDefault }) => {
            if (status < 500 && status !== 429) return;
            preventDefault();
            if (! window.FilamentNotification) return;
            const polish = document.documentElement.lang === 'pl';
            const limited = status === 429;
            const notification = new window.FilamentNotification()
                .title(limited ? (polish ? 'Przekroczono limit żądań' : 'Too many requests') : (polish ? 'Nie udało się wykonać operacji' : 'The operation could not be completed'))
                .body((polish ? 'Spróbuj ponownie za chwilę.' : 'Please try again shortly.') +
                    (reference && /^[a-f0-9-]{36}$/i.test(reference) ? ` ${polish ? 'Identyfikator zgłoszenia' : 'Reference'}: ${reference}` : ''));
            (limited ? notification.warning() : notification.danger()).send();
        });
    });
});
