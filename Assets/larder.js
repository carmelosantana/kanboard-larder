// Restore keyboard focus and scroll position after the server confirms a shopping update.
document.addEventListener('submit', event => {
    const item = event.target.querySelector('.lr-shop [data-item]');
    if (item) {
        try {
            sessionStorage.setItem('larder-item', item.dataset.item);
        } catch (_) {}
    }
});
document.addEventListener('DOMContentLoaded', () => {
    try {
        const id = sessionStorage.getItem('larder-item');
        sessionStorage.removeItem('larder-item');
        if (/^\d+$/.test(id) && !document.querySelector('.larder [role=alert]')) {
            document.querySelector('.lr-shop [data-item="' + id + '"]')?.focus();
        }
    } catch (_) {}
});
