/**
 * Tab bars across the panel — b-tabs and hand-built `.nav-tabs` alike.
 *
 * 1. Sliding underline. The bar is the tab list's own ::after (common.css); this only
 *    tells it where the active tab is, through CSS variables. Nothing is added to the DOM
 *    and no class is touched, so Vue's rendering of the tabs is never disturbed.
 * 2. Mouse scrolling for a tab bar wider than its box (the customer page's ten tabs):
 *    the wheel scrolls it sideways, it can be dragged, and the edge with more tabs fades.
 *    A bar that fits is left alone, so the page scrolls as usual over it.
 *
 * One MutationObserver notices a tab becoming active or a tab list appearing; a
 * ResizeObserver per list notices labels changing width or a hidden tab list (a modal,
 * a collapsed card) becoming visible. Work is batched to one pass per animation frame.
 */

const lists = new WeakSet();
// The tab last seen active in each list, to tell a newly chosen tab from a re-measure.
const lastActive = new WeakMap();
let resizeObserver = null;
let queued = false;

const overflows = nav => nav.scrollWidth - nav.clientWidth > 1;
// Right-to-left bars scroll with a negative scrollLeft (0 at the start, the right edge).
const isRtl = nav => getComputedStyle(nav).direction === 'rtl';
const scrolled = nav => Math.abs(nav.scrollLeft);

/* Which edges still have tabs past them: drives the fade in common.css. */
function markEdges(nav) {
    if (!overflows(nav)) {
        delete nav.dataset.edges;
        return;
    }
    const start = scrolled(nav) > 1;
    const end = scrolled(nav) < nav.scrollWidth - nav.clientWidth - 1;
    nav.dataset.edges = (start && end && 'both') || (start && 'start') || (end && 'end') || 'none';
}

function place(nav) {
    markEdges(nav);
    // Vertical tab lists keep the per-tab marker.
    if (nav.classList.contains('flex-column')) return;
    const active = nav.querySelector(':scope > .nav-item > .nav-link.active, :scope > .nav-link.active, :scope > li > a.active');
    if (!active) {
        nav.style.setProperty('--ink-w', '0px');
        return;
    }
    const n = nav.getBoundingClientRect();
    const a = active.getBoundingClientRect();
    // Hidden (display:none somewhere above): measure again when it shows.
    if (!n.width || !a.width) return;

    // In the list's own scroll space, so a horizontally scrolling tab bar keeps the bar
    // under its tab; top as well, so a list that wraps onto two lines still works.
    const x = a.left - n.left + nav.scrollLeft - nav.clientLeft;
    const y = a.bottom - n.top + nav.scrollTop - nav.clientTop;
    nav.style.setProperty('--ink-x', x + 'px');
    nav.style.setProperty('--ink-y', y + 'px');
    nav.style.setProperty('--ink-w', a.width + 'px');

    const first = nav.dataset.ink === undefined;
    if (first) {
        // First placement: appear in place, start sliding only from the next change.
        nav.dataset.ink = '';
        requestAnimationFrame(() => requestAnimationFrame(() => { nav.dataset.ink = 'ready'; }));
    }

    const previous = lastActive.get(nav);
    lastActive.set(nav, active);
    // A tab opened by the URL or a default can sit off-screen: bring it in, no animation.
    if (first) revealNeighbours(nav, active, 'auto');
    else if (previous !== active) revealNeighbours(nav, active, 'smooth');
}

/* Fully inside the bar's visible box (a few pixels of the edge fade allowed). */
function fullyVisible(el, box) {
    const r = el.getBoundingClientRect();
    return r.left >= box.left - 1 && r.right <= box.right + 1;
}

/* After a tab is chosen in a bar that scrolls: if the tab, or the one beside it on either
   side, is cut off at the edge, slide the bar so the chosen tab sits in the middle and its
   neighbours show. A tab chosen in the middle with both neighbours in view stays put. */
function revealNeighbours(nav, active, behavior) {
    if (!overflows(nav)) return;
    const item = active.closest('.nav-item') || active;
    const linkOf = li => li && (li.matches('.nav-link') ? li : li.querySelector('.nav-link'));
    const prev = linkOf(item.previousElementSibling);
    const next = linkOf(item.nextElementSibling);
    const box = nav.getBoundingClientRect();
    if ([active, prev, next].every(el => !el || fullyVisible(el, box))) return;

    const a = active.getBoundingClientRect();
    // A physical pixel shift, so it is the same sum for right-to-left bars.
    const shift = (a.left + a.width / 2) - (box.left + box.width / 2);
    nav.scrollBy({ left: shift, behavior });
}

/* Wheel: an up/down wheel scrolls an overflowing tab bar sideways. At either end the
   event is left alone, so the page carries on scrolling instead of getting stuck. */
function onWheel(e) {
    const nav = e.currentTarget;
    if (!overflows(nav) || e.ctrlKey) return;
    // A trackpad's own sideways swipe already scrolls it.
    if (Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;
    const max = nav.scrollWidth - nav.clientWidth;
    // Wheel down moves toward the end of the tabs: right in LTR, left in RTL.
    const delta = e.deltaMode === 1 ? e.deltaY * 32 : e.deltaY;
    if ((delta < 0 && scrolled(nav) <= 0) || (delta > 0 && scrolled(nav) >= max - 1)) return;
    e.preventDefault();
    nav.scrollLeft += isRtl(nav) ? -delta : delta;
}

/* Drag with the mouse. A drag of a few pixels does not count as a click on the tab
   it started on. */
function onPointerDown(e) {
    const nav = e.currentTarget;
    if (e.pointerType !== 'mouse' || e.button !== 0 || !overflows(nav)) return;
    const startX = e.clientX;
    const startScroll = nav.scrollLeft;
    let dragged = false;

    const move = ev => {
        const dx = ev.clientX - startX;
        if (!dragged && Math.abs(dx) < 5) return;
        if (!dragged) {
            dragged = true;
            nav.dataset.dragging = '';
        }
        nav.scrollLeft = startScroll - dx;
    };
    const up = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
        window.removeEventListener('pointercancel', up);
        delete nav.dataset.dragging;
        if (dragged) {
            const swallow = ev => { ev.preventDefault(); ev.stopPropagation(); };
            nav.addEventListener('click', swallow, { capture: true, once: true });
            // No click follows if the mouse was released off the tabs.
            setTimeout(() => nav.removeEventListener('click', swallow, { capture: true }), 0);
        }
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
}

function register(nav) {
    lists.add(nav);
    resizeObserver?.observe(nav);
    nav.addEventListener('wheel', onWheel, { passive: false });
    nav.addEventListener('pointerdown', onPointerDown);
    nav.addEventListener('scroll', () => markEdges(nav), { passive: true });
    // A link dragged by the browser would cancel the scroll-drag.
    nav.addEventListener('dragstart', e => { if (overflows(nav)) e.preventDefault(); });
}

function run() {
    queued = false;
    document.querySelectorAll('.nav-tabs').forEach(nav => {
        if (!lists.has(nav)) register(nav);
        place(nav);
    });
}

function schedule() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(run);
}

/* Does this mutation concern a tab: one switching on or off, or a tab list arriving? */
function touchesTabs(m) {
    if (m.type === 'attributes') return Boolean(m.target.classList?.contains('nav-link'));
    for (const node of m.addedNodes) {
        if (node.nodeType === 1 && (node.matches('.nav-tabs, .nav-link') || node.querySelector('.nav-tabs'))) return true;
    }
    return false;
}

export function installTabInk() {
    if (typeof window === 'undefined' || window.__tabInkInstalled) return;
    window.__tabInkInstalled = true;

    if ('ResizeObserver' in window) {
        resizeObserver = new ResizeObserver(entries => entries.forEach(e => place(e.target)));
    }

    new MutationObserver(mutations => {
        if (mutations.some(touchesTabs)) schedule();
    }).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });

    window.addEventListener('resize', schedule);
    // Web fonts change label widths after the first paint.
    document.fonts?.ready.then(schedule).catch(() => {});
    schedule();
}
