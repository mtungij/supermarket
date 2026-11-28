/**
 * Application JavaScript. (resources/js/pos/ holds the online POS helpers.)
 *
 * Alpine.js is provided by Livewire 3, so it is not imported here.
 *
 * Offline POS code lives in resources/js/pos/offline/ and is loaded only by
 * the POS layout (online.js) and the offline shell (shell.js); see
 * docs/offline-pos-design.md.
 */

import { posScanner, printReceipt } from './pos/scanner';
import { posSearch } from './pos/search';
import './responsive-tables';

window.posScanner = posScanner;
window.posSearch = posSearch;
window.printReceipt = printReceipt;

const THEME_KEY = 'theme';

window.toggleTheme = function toggleTheme() {
    const dark = document.documentElement.classList.toggle('dark');

    try {
        localStorage.setItem(THEME_KEY, dark ? 'dark' : 'light');
    } catch (e) {
        // Storage may be unavailable (private mode); the toggle still works for this page.
    }

    return dark;
};
