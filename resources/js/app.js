import pbChart from "./pbChart.js";
import { translate, localizeSelect } from './i18n.js';
window.pbChart = pbChart;
window.localizeSelect = localizeSelect;

window.accountEmailChallenge = (seconds) => ({
    remaining: Number(seconds) || 0,
    timer: null,
    hashHandler: null,
    async init() {
        this.timer = setInterval(() => { this.remaining = Math.max(0, this.remaining - 1); }, 1000);
        this.hashHandler = () => this.prepareLinkFromHash();
        window.addEventListener('hashchange', this.hashHandler);
        await this.prepareLinkFromHash();
    },
    async prepareLinkFromHash() {
        const token = new URLSearchParams(window.location.hash.slice(1)).get('token');
        if (token) {
            window.history.replaceState(null, '', window.location.pathname);
            await this.$wire.prepareLink(token);
        }
    },
    destroy() {
        clearInterval(this.timer);
        window.removeEventListener('hashchange', this.hashHandler);
    },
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
        .title(translate('Copied to clipboard'))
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
    let refreshingExpiredSession = false;
    Livewire.on('ui-locale-changed', async ({ locale }) => {
        if (! ['pl', 'en'].includes(locale)) return;
        document.documentElement.lang = locale;
        document.documentElement.setAttribute('aria-busy', 'true');
        try {
            // Native commits preserve component IDs, dirty form values and table state.
            // Do not navigate: a new page would remount forms and discard unsaved input.
            await Promise.all(Livewire.all().map((component) => {
                const wire = typeof component.$refresh === 'function' ? component : component.$wire;
                return wire.$refresh();
            }));
            const heading = document.querySelector('.fi-header-heading, .fi-simple-header-heading, #hero-title');
            if (heading) document.title = `${heading.textContent.trim()} — ${document.querySelector('[data-app-name]')?.dataset.appName ?? ''}`.replace(/ — $/, '');
            window.dispatchEvent(new CustomEvent('ui-locale-updated', { detail: { locale } }));
        } finally {
            document.documentElement.removeAttribute('aria-busy');
        }
    });
    Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (status === 401 || status === 419) {
                preventDefault();
                if (! refreshingExpiredSession) {
                    refreshingExpiredSession = true;
                    window.location.reload();
                }
                return;
            }
            if (status < 500 && status !== 429) return;
            preventDefault();
            if (! window.FilamentNotification) return;
            const limited = status === 429;
            const notification = new window.FilamentNotification()
                .title(translate(limited ? 'Too many requests' : 'The operation could not be completed'))
                .body(translate('Please try again shortly.'))
                .duration(5000);
            (limited ? notification.warning() : notification.danger()).send();
        });
    });
});
