(() => {
    'use strict';

    const menu = document.querySelector('[data-account-menu]');
    if (!(menu instanceof HTMLDetailsElement)) {
        return;
    }

    const summary = menu.querySelector('summary');
    const close = (restoreFocus = false) => {
        if (!menu.open) {
            return;
        }
        menu.open = false;
        summary?.setAttribute('aria-label', '打开账户菜单');
        if (restoreFocus && summary instanceof HTMLElement) {
            summary.focus();
        }
    };

    menu.addEventListener('toggle', () => {
        summary?.setAttribute('aria-label', menu.open ? '关闭账户菜单' : '打开账户菜单');
    });
    document.addEventListener('pointerdown', (event) => {
        if (menu.open && event.target instanceof Node && !menu.contains(event.target)) {
            close();
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.open) {
            event.preventDefault();
            close(true);
        }
    });
})();

(() => {
    const links = document.querySelector('.merchant-commerce-links');
    const current = links?.querySelector('a[aria-current="page"]');
    if (!(links instanceof HTMLElement) || !(current instanceof HTMLElement) || links.scrollWidth <= links.clientWidth) return;
    links.scrollLeft = current.offsetLeft - links.offsetLeft - (links.clientWidth - current.offsetWidth) / 2;
})();
