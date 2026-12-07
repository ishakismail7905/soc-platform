// Self-hosted fonts (no external CDN, so CSP can stay 'self').
import '@fontsource/inter/400.css';
import '@fontsource/inter/500.css';
import '@fontsource/inter/600.css';
import '@fontsource/jetbrains-mono/400.css';

// Bootstrap's interactive components (modals, dropdowns, offcanvas) and Chart.js.
import * as bootstrap from 'bootstrap';
import Chart from 'chart.js/auto';

// Dashboard charts, drawn from JSON data blocks (no inline script).
import './charts';

import './idle';

window.bootstrap = bootstrap;
window.Chart = Chart;
// "Print" buttons (the case print page): no inline onclick, CSP allows only 'self' scripts.
document.querySelectorAll('[data-print]').forEach((button) => {
    button.addEventListener('click', () => window.print());
});

// A table that is wider than its box must be reachable with Tab, so the arrow keys can scroll it. Only while
// it is wider: an extra stop on every table would slow keyboard users down.
const markScrollBox = (box) => {
    const name = box.querySelector('table')?.getAttribute('aria-label');
    if (box.scrollWidth > box.clientWidth + 1) {
        box.tabIndex = 0;
        box.setAttribute('role', 'region');
        if (name) box.setAttribute('aria-label', `${name}, scrolls sideways`);
    } else {
        ['tabindex', 'role', 'aria-label'].forEach((attribute) => box.removeAttribute(attribute));
    }
};
// The table is watched too: it can grow (fonts arriving, a row opening) while its box stays the same size.
const scrollBoxes = new ResizeObserver((entries) => {
    new Set(entries.map(({ target }) => target.closest('.table-responsive'))).forEach(markScrollBox);
});
document.querySelectorAll('.table-responsive, .table-responsive > table').forEach((element) => scrollBoxes.observe(element));
