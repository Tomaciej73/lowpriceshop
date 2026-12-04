import pbChart from "./pbChart.js";
import { translate, localizeSelect } from './i18n.js';
import { labelTableHeaders } from './tableAccessibility.js';
window.pbChart = pbChart;
window.localizeSelect = localizeSelect;

const globalSearchPlaceholders = new WeakMap();
const narrowSearch = window.matchMedia('(max-width: 639px)');
function adaptGlobalSearch() {
    for (const input of document.querySelectorAll('.fi-global-search-field input')) {
        const locale = document.documentElement.lang;
        const full = globalSearchPlaceholders.get(input) ?? {};
        if (input.placeholder !== translate('Search…')) full[locale] = input.placeholder;
        globalSearchPlaceholders.set(input, full);
        if (!input.hasAttribute('aria-label') && full[locale]) input.setAttribute('aria-label', full[locale]);
        input.placeholder = narrowSearch.matches ? translate('Search…') : (full[locale] ?? input.placeholder);
    }
}
narrowSearch.addEventListener('change', adaptGlobalSearch);
document.addEventListener('DOMContentLoaded', adaptGlobalSearch);
document.addEventListener('ui-locale-updated', adaptGlobalSearch);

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

// A new phone session should show the page, with navigation available on demand.
// Do this once per full page load; locale commits preserve the user's menu state.
document.addEventListener('alpine:initialized', () => {
    labelTableHeaders();
    if (window.matchMedia('(max-width: 1023px)').matches) window.Alpine.store('sidebar')?.close();
});
document.addEventListener('DOMContentLoaded', () => labelTableHeaders());

document.addEventListener('livewire:init', () => {
    let headerLabelsPending = false;
    Livewire.hook('morph.updated', () => {
        if (headerLabelsPending) return;
        headerLabelsPending = true;
        requestAnimationFrame(() => { headerLabelsPending = false; labelTableHeaders(); adaptGlobalSearch(); });
    });
    let refreshingExpiredSession = false;
    let pendingLocale = null;
    let refreshingLocale = false;
    Livewire.on('ui-locale-changed', async ({ locale }) => {
        if (! ['pl', 'en'].includes(locale)) return;
        document.documentElement.lang = locale;
        pendingLocale = locale;
        if (refreshingLocale) return;
        refreshingLocale = true;
        const localeRegion = document.querySelector('main') ?? document.querySelector('[role="main"]');
        localeRegion?.setAttribute('aria-busy', 'true');
        try {
            while (pendingLocale) {
                const appliedLocale = pendingLocale;
                pendingLocale = null;
                // Native commits preserve component IDs, dirty form values and table state.
                // Finish one refresh batch before applying a newer language choice.
                await Promise.all(Livewire.all().map((component) => {
                    const wire = typeof component.$refresh === 'function' ? component : component.$wire;
                    // Hidden lazy widgets have not mounted yet. They will use the
                    // current account language when opened, without a premature commit.
                    const instance = typeof wire.__instance === 'function' ? wire.__instance() : wire.__instance;
                    if (instance.snapshot.memo.lazyLoaded === false) return;
                    return wire.$refresh();
                }));
                const heading = document.querySelector('.fi-header-heading, .fi-simple-header-heading, #hero-title');
                if (heading) document.title = `${heading.textContent.trim()} - ${document.querySelector('[data-app-name]')?.dataset.appName ?? ''}`.replace(/ - $/, '');
                document.dispatchEvent(new CustomEvent('ui-locale-updated', { detail: { locale: appliedLocale }, bubbles: true }));
            }
        } finally {
            localeRegion?.removeAttribute('aria-busy');
            refreshingLocale = false;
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
                .body(translate('Please try again shortly.'));
            (limited ? notification.warning() : notification.danger()).send();
        });
    });
});
