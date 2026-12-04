/** Filament 3 leaves action headers empty even when it supplies an aria-label. */
export function labelTableHeaders(root = document) {
    const headers = [...root.querySelectorAll('th[aria-label]')];
    if (root.matches?.('th[aria-label]')) headers.push(root);
    for (const header of headers) {
        if (header.textContent.trim() || !header.getAttribute('aria-label')) continue;
        const label = document.createElement('span');
        label.className = 'sr-only';
        label.textContent = header.getAttribute('aria-label');
        header.append(label);
    }
}
