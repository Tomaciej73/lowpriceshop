import polish from '../../lang/pl.json';

export function translate(key, parameters = {}) {
    const text = document.documentElement.lang === 'pl' ? (polish[key] ?? key) : key;
    return text.replace(/:([a-zA-Z_][a-zA-Z_0-9]*)/g, (match, name) => String(parameters[name] ?? match));
}

const localizedSelects = new WeakSet();

// The Choices version bundled with Filament 3 embeds its remove-button text
// in the item template. Extend that template locally, preserving native state.
export function localizeSelect(select) {
    if (! select?._templates?.item) return;
    if (! localizedSelects.has(select)) {
        const itemTemplate = select._templates.item;
        select._templates.item = (...args) => {
            const item = itemTemplate(...args);
            // Selected chips are values, not options in the popup listbox.
            if (item.getAttribute('role') !== 'option') item.removeAttribute('aria-selected');
            const button = item.querySelector('button[data-button]');
            if (button) {
                const label = Array.from(item.childNodes)
                    .filter((node) => node !== button)
                    .map((node) => node.textContent).join('').trim();
                button.textContent = translate('Remove item');
                button.setAttribute('aria-label', translate('Remove item: :item', { item: label }));
            }
            return item;
        };
        localizedSelects.add(select);
    }
    select._renderItems();
    const input = select.input?.element;
    if (input?.type === 'search' && input.getAttribute('role') === 'textbox') {
        input.removeAttribute('role');
        input.removeAttribute('aria-autocomplete');
    }
}
