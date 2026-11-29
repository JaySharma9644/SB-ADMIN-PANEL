<template>
    <teleport to="body">
        <div v-if="open" class="gs-backdrop" @mousedown.self="close">
            <div class="gs-panel" role="dialog" aria-modal="true">
                <div class="gs-input-row">
                    <Search :size="18" class="gs-input-icon" />
                    <input ref="input" v-model="query" type="text" class="gs-input"
                        :placeholder="__('search_everything_placeholder')"
                        @keydown.down.prevent="move(1)"
                        @keydown.up.prevent="move(-1)"
                        @keydown.enter.prevent="go(flat[cursor])"
                        @keydown.esc.prevent="close" />
                    <kbd class="gs-kbd">esc</kbd>
                </div>

                <div ref="list" class="gs-results">
                    <template v-for="section in sections" :key="section.title">
                        <div class="gs-section">{{ section.title }}</div>
                        <button v-for="item in section.items" :key="item.type + item.to + item.title"
                            type="button" class="gs-item"
                            :class="{ 'is-active': flat[cursor] === item }"
                            @mousemove="cursor = flat.indexOf(item)"
                            @click="go(item)">
                            <span class="gs-item-icon" :class="{ 'has-img': item.image }">
                                <img v-if="item.image" :src="item.image" alt="" loading="lazy" @error="item.image = null">
                                <component v-else :is="item.icon || defaultIcon(item)" :size="16" />
                            </span>
                            <span class="gs-item-body">
                                <!-- eslint-disable-next-line vue/no-v-html -- escaped in highlight() -->
                                <span class="gs-item-title" v-html="highlight(item.title)"></span>
                                <span class="gs-item-sub">{{ item.group }}{{ item.desc ? ' — ' + item.desc : '' }}</span>
                            </span>
                            <span v-if="item.badge" class="gs-item-badge">{{ item.badge }}</span>
                            <ArrowRight :size="14" class="gs-item-go" />
                        </button>
                    </template>

                    <div v-if="searching && !flat.length" class="gs-empty">
                        <b-spinner small class="me-2" /> {{ __('searching') }}
                    </div>
                    <div v-else-if="!flat.length" class="gs-empty">
                        {{ __('no_records_found') }}
                    </div>
                    <div v-else-if="searching" class="gs-loading-line"></div>
                </div>

                <div class="gs-foot">
                    <span><kbd class="gs-kbd">↑</kbd><kbd class="gs-kbd">↓</kbd> {{ __('navigate') }}</span>
                    <span><kbd class="gs-kbd">↵</kbd> {{ __('open') }}</span>
                    <span class="gs-foot-tip">{{ __('global_search_tip') }}</span>
                    <span class="ms-auto">{{ shortcutLabel }}</span>
                </div>
            </div>
        </div>
    </teleport>
</template>

<script>
import { markRaw } from 'vue';
import { ArrowRight, Compass, Search, Settings2, Zap, ShoppingBag, User, Package, Bike, History } from 'lucide-vue-next';
import { menuEntries, settingsEntries, actionEntries } from '../utils/searchCatalog';

/** How many results a section shows before the rest are dropped. */
const SECTION_LIMIT = 6;
const RECENT_KEY = 'gs_recent';
const RECENT_MAX = 6;
const ICONS = {
    order: markRaw(ShoppingBag), customer: markRaw(User), product: markRaw(Package),
    rider: markRaw(Bike), recent: markRaw(History),
};

export default {
    name: 'GlobalSearch',
    components: { ArrowRight, Search },
    props: {
        // The sidebar tree, so the menu is defined in one place only.
        menu: { type: Array, default: () => [] },
    },
    data() {
        return {
            open: false,
            query: '',
            cursor: 0,
            // Records found on the server for the current query (orders, customers, …).
            records: [],
            searching: false,
            recent: [],
            searchTimer: null,
            searchSeq: 0,
        };
    },
    computed: {
        shortcutLabel() {
            return (navigator.platform || '').toLowerCase().includes('mac') ? '⌘K' : 'Ctrl K';
        },
        /** Everything searchable, minus whatever this admin may not open. */
        entries() {
            const allowed = (e) => {
                if (e.role) return this.$role('Super Admin');
                return (!e.permission || this.$can(e.permission)) && (!e.superOnly || this.$isSuperAdmin());
            };

            return [
                ...menuEntries(this.menu),
                ...settingsEntries(),
                ...actionEntries(),
            ].filter(e => e.to && allowed(e));
        },
        /**
         * Ranked matches. A title hit outranks a group hit, which outranks a keyword
         * hit, so typing "invoice" offers the Invoice Settings page before the pages
         * that merely mention invoices.
         */
        matches() {
            const q = this.query.trim().toLowerCase();
            if (!q) {
                // Nothing typed: what was opened lately, then the shortcuts people use most.
                return [...this.recent, ...this.entries.filter(e => e.type === 'action').slice(0, 8)];
            }

            const words = q.split(/\s+/).filter(Boolean);
            const scored = [];

            this.entries.forEach(e => {
                const title = (e.title || '').toLowerCase();
                const group = (e.group || '').toLowerCase();
                const rest = ((e.desc || '') + ' ' + (e.keywords || '')).toLowerCase();
                let score = 0;

                for (const w of words) {
                    if (title.startsWith(w)) score += 100;
                    else if (new RegExp('\\b' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).test(title)) score += 70;
                    else if (title.includes(w)) score += 50;
                    else if (group.includes(w)) score += 20;
                    else if (rest.includes(w)) score += 12;
                    else return; // every word has to land somewhere
                }

                // Shorter titles are the more precise answer for the same score.
                scored.push({ e, score: score - title.length * 0.1 });
            });

            return scored.sort((a, b) => b.score - a.score).map(s => s.e);
        },
        sections() {
            // "#1236" or a number is most likely an order: orders first. A word is more likely
            // a product or a person, so those come before orders found by customer name.
            const orderFirst = /^#?\s*[\w-]*\d[\w-]*$/.test(this.query.trim());
            const order = [
                { type: 'recent', title: __('recently_opened') },
                ...(orderFirst ? [{ type: 'order', title: __('orders') }] : []),
                { type: 'menu', title: __('menu') },
                { type: 'setting', title: __('settings') },
                ...(orderFirst ? [] : [{ type: 'product', title: __('products') }]),
                { type: 'customer', title: __('customers') },
                ...(orderFirst ? [{ type: 'product', title: __('products') }] : [{ type: 'order', title: __('orders') }]),
                { type: 'rider', title: __('delivery_boys') },
                { type: 'action', title: __('actions') },
            ];
            const all = [...this.matches, ...this.records];

            return order
                .map(s => ({ title: s.title, items: all.filter(m => m.type === s.type).slice(0, SECTION_LIMIT) }))
                .filter(s => s.items.length);
        },
        /** The sections flattened, which is what the arrow keys walk. */
        flat() {
            return this.sections.flatMap(s => s.items);
        },
    },
    watch: {
        matches() {
            this.cursor = 0;
        },
        query(q) {
            // Records are looked up on the server, a moment after typing stops.
            clearTimeout(this.searchTimer);
            const term = q.trim().replace(/^#/, '');
            if (term.length < 2) {
                this.records = [];
                this.searching = false;
                return;
            }
            this.searching = true;
            this.searchTimer = setTimeout(() => this.searchRecords(term), 250);
        },
    },
    mounted() {
        window.addEventListener('keydown', this.onKeydown);
    },
    beforeUnmount() {
        window.removeEventListener('keydown', this.onKeydown);
    },
    methods: {
        defaultIcon(item) {
            if (item.type === 'setting') return Settings2;
            if (item.type === 'action') return Zap;
            return Compass;
        },
        onKeydown(e) {
            const key = (e.key || '').toLowerCase();
            if ((e.metaKey || e.ctrlKey) && key === 'k') {
                e.preventDefault();
                this.open ? this.close() : this.show();
            }
        },
        show() {
            this.open = true;
            this.query = '';
            this.cursor = 0;
            this.records = [];
            this.recent = this.loadRecent();
            this.$nextTick(() => this.$refs.input && this.$refs.input.focus());
        },
        close() {
            this.open = false;
        },
        move(step) {
            if (!this.flat.length) return;
            this.cursor = (this.cursor + step + this.flat.length) % this.flat.length;
            this.$nextTick(() => {
                const el = this.$refs.list && this.$refs.list.querySelector('.gs-item.is-active');
                if (el) el.scrollIntoView({ block: 'nearest' });
            });
        },
        go(item) {
            if (!item) return;
            this.remember(item);
            this.close();

            if (item.orderId) {
                this.$eventBus.emit('open-order', item.orderId);
                return;
            }
            if (this.$route.fullPath !== item.to) this.$router.push(item.to);
        },
        searchRecords(term) {
            const seq = ++this.searchSeq;
            axios.get(this.$apiUrl + '/global_search', { params: { q: term } })
                .then(r => {
                    if (seq !== this.searchSeq) return; // a newer search has started
                    this.records = this.toRecords((r.data && r.data.data) || {});
                })
                .catch(() => { if (seq === this.searchSeq) this.records = []; })
                .finally(() => { if (seq === this.searchSeq) this.searching = false; });
        },
        /** Server hits as rows of the same shape as pages and settings. */
        toRecords(d) {
            const f = this.$filters || {};
            const money = (v, cur) => (cur || this.$currency || '') + Number(v || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
            const phone = (cc, m) => m ? ((cc ? cc + ' ' : '') + (f.mobileMask ? f.mobileMask(m) : m)) : '';
            const email = e => e ? (f.emailMask ? f.emailMask(e) : e) : '';
            const rows = [];
            (d.orders || []).forEach(o => rows.push({
                type: 'order', icon: ICONS.order, title: o.title, to: '/orders?order_id=' + o.id, orderId: o.id,
                group: __('order'),
                desc: [o.customer, money(o.total, o.currency), f.formatDateTime ? f.formatDateTime(o.created_at) : ''].filter(Boolean).join(' · '),
            }));
            (d.customers || []).forEach(c => rows.push({
                type: 'customer', icon: ICONS.customer, image: c.image, title: c.title || '—', to: '/users/view/' + c.id,
                group: __('customer'), desc: [email(c.email), phone(c.country_code, c.mobile)].filter(Boolean).join(' · '),
                badge: c.active ? '' : __('deactive'),
            }));
            (d.products || []).forEach(p => rows.push({
                type: 'product', icon: ICONS.product, image: p.image, title: p.title || '—', to: '/products/view/' + p.id,
                group: __('product'), desc: p.sku ? 'SKU ' + p.sku : '',
                badge: p.draft ? __('draft') : (p.active ? '' : __('deactive')),
            }));
            (d.delivery_boys || []).forEach(b => rows.push({
                type: 'rider', icon: ICONS.rider, image: b.image, title: b.title || '—', to: '/delivery_boys/view/' + b.id,
                group: __('delivery_boy'), desc: phone(b.country_code, b.mobile),
                badge: b.active ? '' : __('deactive'),
            }));
            return rows;
        },
        /** The query's words marked in the title; everything is escaped first. */
        highlight(text) {
            const escape = v => String(v || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const esc = escape(text);
            const words = this.query.trim().replace(/^#/, '').split(/\s+/)
                .map(w => escape(w).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).filter(Boolean);
            if (!words.length) return esc;
            return esc.replace(new RegExp('(' + words.join('|') + ')', 'gi'), '<mark>$1</mark>');
        },
        loadRecent() {
            try {
                const list = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
                return list.filter(r => r && r.to && r.title).map(r => ({ ...r, type: 'recent', icon: ICONS.recent, image: null }));
            } catch (e) {
                return [];
            }
        },
        /* The last few things opened, kept on this browser only, for the empty search box. */
        remember(item) {
            try {
                const entry = { title: item.title, to: item.to, group: item.group || '', orderId: item.orderId || null };
                const list = this.loadRecent().filter(r => r.to !== entry.to)
                    .map(({ title, to, group, orderId }) => ({ title, to, group, orderId: orderId || null }));
                localStorage.setItem(RECENT_KEY, JSON.stringify([entry, ...list].slice(0, RECENT_MAX)));
            } catch (e) {
                // Storage blocked: no recents, nothing else changes.
            }
        },
    },
};
</script>

<style scoped>
.gs-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1090; /* over the header (20) and the sidebar drawer (22) */
    background: rgba(16, 24, 40, .45);
    display: flex;
    justify-content: center;
    align-items: flex-start;
    padding: 8vh 1rem 1rem;
}
.gs-panel {
    width: min(640px, 100%);
    background: var(--app-card-bg, #fff);
    border: 1px solid var(--app-card-border);
    border-radius: .9rem;
    box-shadow: 0 24px 60px rgba(16, 24, 40, .28);
    overflow: hidden;
    display: flex;
    flex-direction: column;
    max-height: 70vh;
}
.gs-input-row {
    display: flex;
    align-items: center;
    gap: .6rem;
    padding: .8rem 1rem;
    border-bottom: 1px solid var(--app-border);
}
.gs-input-icon { color: var(--app-muted); flex-shrink: 0; }
.gs-input {
    flex: 1;
    border: 0;
    outline: none;
    background: transparent;
    font-size: .95rem;
    color: var(--app-ink);
}
.gs-results { overflow-y: auto; padding: .35rem 0 .5rem; }
.gs-section {
    font-size: .68rem;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
    color: var(--app-muted);
    padding: .6rem 1rem .25rem;
}
.gs-item {
    width: 100%;
    display: flex;
    align-items: center;
    gap: .65rem;
    padding: .5rem 1rem;
    border: 0;
    background: transparent;
    text-align: start;
    color: var(--app-ink);
}
.gs-item.is-active { background: rgba(var(--bs-primary-rgb), .1); }
.gs-item-icon {
    display: inline-flex;
    width: 28px;
    height: 28px;
    align-items: center;
    justify-content: center;
    border-radius: .5rem;
    background: var(--app-thead-bg);
    color: var(--bs-primary);
    flex-shrink: 0;
}
.gs-item-body { min-width: 0; display: flex; flex-direction: column; }
.gs-item-title { font-size: .875rem; font-weight: 600; }
.gs-item-sub {
    font-size: .74rem;
    color: var(--app-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.gs-item-go { margin-inline-start: auto; color: var(--app-muted); opacity: 0; flex-shrink: 0; }
.gs-item.is-active .gs-item-go { opacity: 1; }
.gs-empty { padding: 2rem 1rem; text-align: center; color: var(--app-muted); font-size: .85rem; }
.gs-foot {
    display: flex;
    align-items: center;
    gap: .9rem;
    padding: .5rem 1rem;
    border-top: 1px solid var(--app-border);
    font-size: .72rem;
    color: var(--app-muted);
}
.gs-kbd {
    background: var(--app-thead-bg);
    border: 1px solid var(--app-border);
    border-radius: .3rem;
    padding: 0 .3rem;
    font-size: .68rem;
    color: var(--app-muted);
    margin-inline-end: .15rem;
}
@media (max-width: 575.98px) {
    .gs-backdrop { padding: 4vh .6rem .6rem; }
    .gs-panel { max-height: 84vh; }
}
.gs-item-icon.has-img {
    padding: 0;
    overflow: hidden;
}

.gs-item-icon img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.gs-item-title :deep(mark) {
    background: rgba(var(--bs-primary-rgb), .16);
    color: inherit;
    padding: 0 1px;
    border-radius: 3px;
}

.gs-item-badge {
    flex-shrink: 0;
    font-size: .7rem;
    color: var(--app-muted);
    white-space: nowrap;
}

.gs-loading-line {
    height: 2px;
    margin: 0 1rem .4rem;
    background: linear-gradient(90deg, transparent, var(--bs-primary), transparent);
    background-size: 200% 100%;
    animation: gsLoad 1s linear infinite;
}

@keyframes gsLoad {
    from { background-position: 200% 0; }
    to { background-position: -200% 0; }
}

.gs-foot-tip {
    color: var(--app-muted);
}

@media (max-width: 575.98px) {
    .gs-foot-tip { display: none; }
}
</style>
