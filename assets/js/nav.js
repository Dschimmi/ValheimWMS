/**
 * Valheim WMS - Barrierefreie Steuerung der mehrstufigen Navigations-Dropdowns (v0.7.3.2).
 *
 * 100 % CSP-konform (kein innerHTML, keine Inline-Styles).
 */
(() => {
    'use strict';

    document.addEventListener('DOMContentLoaded', () => {
        const dropdowns = Array.from(document.querySelectorAll('[data-nav-dropdown]'))
            .filter((el) => el instanceof HTMLElement);

        if (dropdowns.length === 0) {
            return;
        }

        /**
         * @param {HTMLElement} container
         * @param {boolean} restoreFocus
         */
        function closeDropdown(container, restoreFocus) {
            const toggle = container.querySelector('[data-nav-dropdown-toggle]');
            const menu = container.querySelector('[data-nav-dropdown-menu]');

            container.classList.remove('is-open');
            if (menu instanceof HTMLElement) {
                menu.hidden = true;
            }
            if (toggle instanceof HTMLButtonElement) {
                toggle.setAttribute('aria-expanded', 'false');
                if (restoreFocus) {
                    toggle.focus();
                }
            }
        }

        /**
         * @param {HTMLElement|null} exceptContainer
         */
        function closeAll(exceptContainer) {
            dropdowns.forEach((container) => {
                if (container !== exceptContainer) {
                    closeDropdown(container, false);
                }
            });
        }

        /**
         * @param {HTMLElement} container
         */
        function openDropdown(container) {
            closeAll(container);
            const toggle = container.querySelector('[data-nav-dropdown-toggle]');
            const menu = container.querySelector('[data-nav-dropdown-menu]');

            container.classList.add('is-open');
            if (menu instanceof HTMLElement) {
                menu.hidden = false;
            }
            if (toggle instanceof HTMLButtonElement) {
                toggle.setAttribute('aria-expanded', 'true');
            }
        }

        dropdowns.forEach((container) => {
            const toggle = container.querySelector('[data-nav-dropdown-toggle]');
            const menu = container.querySelector('[data-nav-dropdown-menu]');

            if (!(toggle instanceof HTMLButtonElement) || !(menu instanceof HTMLElement)) {
                return;
            }

            const links = () => Array.from(menu.querySelectorAll('a'))
                .filter((el) => el instanceof HTMLAnchorElement);

            toggle.addEventListener('click', (event) => {
                event.stopPropagation();
                const isCurrentlyOpen = !menu.hidden;
                if (isCurrentlyOpen) {
                    closeDropdown(container, false);
                } else {
                    openDropdown(container);
                }
            });

            toggle.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    if (menu.hidden) {
                        openDropdown(container);
                    }
                    const items = links();
                    if (items[0]) {
                        items[0].focus();
                    }
                } else if (event.key === 'Escape' && !menu.hidden) {
                    event.preventDefault();
                    closeDropdown(container, true);
                }
            });

            menu.addEventListener('keydown', (event) => {
                const items = links();
                if (items.length === 0) {
                    return;
                }

                const currentIndex = items.indexOf(document.activeElement);

                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeDropdown(container, true);
                    return;
                }

                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    const nextIndex = currentIndex < 0 ? 0 : (currentIndex + 1) % items.length;
                    items[nextIndex].focus();
                    return;
                }

                if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    const prevIndex = currentIndex <= 0 ? items.length - 1 : currentIndex - 1;
                    items[prevIndex].focus();
                }
            });

            container.addEventListener('focusout', () => {
                window.setTimeout(() => {
                    if (!container.contains(document.activeElement)) {
                        closeDropdown(container, false);
                    }
                }, 0);
            });
        });

        document.addEventListener('click', (event) => {
            if (!(event.target instanceof Node)) {
                return;
            }

            dropdowns.forEach((container) => {
                if (!container.contains(event.target)) {
                    closeDropdown(container, false);
                }
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                dropdowns.forEach((container) => {
                    const menu = container.querySelector('[data-nav-dropdown-menu]');
                    if (menu instanceof HTMLElement && !menu.hidden) {
                        closeDropdown(container, container.contains(document.activeElement));
                    }
                });
            }
        });
    });
})();