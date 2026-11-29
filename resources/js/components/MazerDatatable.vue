<template>
    <div class="dataTable-wrapper datatable-table" :class="wrapperClasses">
        <!-- Export: sits in the page's list toolbar when there is one, else in its own bar. -->
        <Teleport v-if="exportable && exportTarget" :to="exportTarget">
            <ExportMenu :get-sheet="buildExportSheet" :disabled="busy" />
        </Teleport>
        <div v-else-if="exportable && exportFallback" class="dt-export-bar">
            <ExportMenu :get-sheet="buildExportSheet" :disabled="busy" />
        </div>
        <div class="table-responsive" v-if="responsive">
            <table class="table dataTable-table" :class="tableClasses">
                <thead :class="headVariant ? 'table-' + headVariant : ''">
                    <tr>
                        <th v-for="field in normalizedFields" :key="field.key"
                            :class="[field.thClass, field.class, sortHeaderClass(field)]"
                            :style="field.thStyle"
                            @click="field.sortable !== false ? doSort(field.key) : null">
                            <slot :name="`head(${field.key})`" :field="field">{{ field.label }}</slot>
                            <component v-if="field.sortable !== false"
                                       :is="sortIcon(field)"
                                       class="dt-sort-icon"
                                       :class="{ 'is-active': internalSortBy === field.key }" />
                        </th>
                    </tr>
                </thead>
                <tbody v-if="busy">
                    <slot name="table-busy">
                        <tr v-for="r in skeletonRows" :key="'skrow-' + r" class="skel-tr">
                            <td :colspan="normalizedFields.length">
                                <span class="skel skel-row"></span>
                            </td>
                        </tr>
                    </slot>
                </tbody>
                <tbody v-else-if="paginatedItems.length === 0 && showEmpty && seenData">
                    <tr>
                        <td :colspan="normalizedFields.length">
                            <slot name="empty">
                                <div class="dt-empty">
                                    <component :is="icons.empty" :size="30" />
                                    <span>{{ emptyText || __('no_records_matching_your_request') || 'There are no records to show' }}</span>
                                </div>
                            </slot>
                        </td>
                    </tr>
                </tbody>
                <tbody v-else>
                    <template v-for="(item, idx) in paginatedItems" :key="absoluteIndex(idx)">
                        <tr :class="resolveRowClass(item, idx)">
                            <td v-for="field in normalizedFields" :key="field.key"
                                :class="[field.tdClass, field.class]">
                                <slot :name="`cell(${field.key})`"
                                      :item="item"
                                      :index="idx"
                                      :field="field"
                                      :value="item[field.key]"
                                      :detailsShowing="isExpanded(absoluteIndex(idx))"
                                      :toggleDetails="() => toggleDetails(absoluteIndex(idx))">
                                    {{ formatCell(field, item) }}
                                </slot>
                            </td>
                        </tr>
                        <tr v-if="showDetails && isExpanded(absoluteIndex(idx))"
                            :class="['b-table-details', detailsTdClass]">
                            <td :colspan="normalizedFields.length" :class="detailsTdClass">
                                <slot name="row-details"
                                      :item="item"
                                      :detailsShowing="true"
                                      :toggleDetails="() => toggleDetails(absoluteIndex(idx))" />
                            </td>
                        </tr>
                    </template>
                </tbody>
                <tfoot v-if="footClone">
                    <tr>
                        <th v-for="field in normalizedFields" :key="field.key">
                            <slot :name="`foot(${field.key})`" :data="{ items: sortedItems, field }">
                                <slot :name="`head(${field.key})`" :field="field">{{ field.label }}</slot>
                            </slot>
                        </th>
                    </tr>
                </tfoot>
            </table>
        </div>
        <table v-else class="table dataTable-table" :class="tableClasses">
            <thead :class="headVariant ? 'table-' + headVariant : ''">
                <tr>
                    <th v-for="field in normalizedFields" :key="field.key"
                        :class="[field.thClass, field.class, sortHeaderClass(field)]"
                        :style="field.thStyle"
                        @click="field.sortable !== false ? doSort(field.key) : null">
                        <slot :name="`head(${field.key})`" :field="field">{{ field.label }}</slot>
                        <component v-if="field.sortable !== false"
                                   :is="sortIcon(field)"
                                   class="dt-sort-icon"
                                   :class="{ 'is-active': internalSortBy === field.key }" />
                    </th>
                </tr>
            </thead>
            <tbody v-if="busy">
                <slot name="table-busy">
                    <tr v-for="r in skeletonRows" :key="'skrow2-' + r" class="skel-tr">
                        <td :colspan="normalizedFields.length">
                            <span class="skel skel-row"></span>
                        </td>
                    </tr>
                </slot>
            </tbody>
            <tbody v-else-if="paginatedItems.length === 0 && showEmpty && seenData">
                <tr>
                    <td :colspan="normalizedFields.length">
                        <slot name="empty">
                            <div class="dt-empty">
                                <component :is="icons.empty" :size="30" />
                                <span>{{ emptyText || __('no_records_matching_your_request') || 'There are no records to show' }}</span>
                            </div>
                        </slot>
                    </td>
                </tr>
            </tbody>
            <tbody v-else>
                <template v-for="(item, idx) in paginatedItems" :key="absoluteIndex(idx)">
                    <tr :class="resolveRowClass(item, idx)">
                        <td v-for="field in normalizedFields" :key="field.key"
                            :class="[field.tdClass, field.class]">
                            <slot :name="`cell(${field.key})`"
                                  :item="item"
                                  :index="idx"
                                  :field="field"
                                  :value="item[field.key]"
                                  :detailsShowing="isExpanded(absoluteIndex(idx))"
                                  :toggleDetails="() => toggleDetails(absoluteIndex(idx))">
                                {{ formatCell(field, item) }}
                            </slot>
                        </td>
                    </tr>
                    <tr v-if="showDetails && isExpanded(absoluteIndex(idx))"
                        :class="['b-table-details', detailsTdClass]">
                        <td :colspan="normalizedFields.length" :class="detailsTdClass">
                            <slot name="row-details"
                                  :item="item"
                                  :detailsShowing="true"
                                  :toggleDetails="() => toggleDetails(absoluteIndex(idx))" />
                        </td>
                    </tr>
                </template>
            </tbody>
            <tfoot v-if="footClone">
                <tr>
                    <th v-for="field in normalizedFields" :key="field.key">
                        <slot :name="`foot(${field.key})`" :data="{ items: sortedItems, field }">
                            <slot :name="`head(${field.key})`" :field="field">{{ field.label }}</slot>
                        </slot>
                    </th>
                </tr>
            </tfoot>
        </table>
        <!-- Export stage: the rows being exported, rendered through the page's own cell
             templates and read back as text. Never shown. -->
        <div v-if="exportChunk" class="dt-export-stage" aria-hidden="true">
            <table>
                <tbody ref="exportBody">
                    <tr v-for="(item, j) in exportChunk" :key="'xp-' + (exportOffset + j)">
                        <td v-for="field in exportFields" :key="field.key">
                            <slot :name="`cell(${field.key})`"
                                  :item="item"
                                  :index="exportOffset + j"
                                  :field="field"
                                  :value="item[field.key]"
                                  :detailsShowing="false"
                                  :toggleDetails="() => {}">
                                {{ formatCell(field, item) }}
                            </slot>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>

<script>
import { markRaw } from 'vue';
import { ChevronsUpDown, ChevronUp, ChevronDown, Inbox } from 'lucide-vue-next';
import ExportMenu from './ExportMenu.vue';

/* Columns that are controls, not data: never exported. */
const EXPORT_SKIP_KEYS = ['select', 'selected', 'checkbox', 'check', 'actions', 'action', 'operate', 'operations', 'operation', 'edit', 'delete', 'drag', 'handle', 'sort_handle'];
const EXPORT_CHUNK = 250;
const BLOCK_TAGS = new Set(['DIV', 'P', 'LI', 'UL', 'OL', 'TR', 'TABLE', 'SECTION', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6']);
const SKIP_TAGS = new Set(['SCRIPT', 'STYLE', 'TEMPLATE', 'SVG', 'svg', 'NOSCRIPT']);

/*
 * The text a person reads in a cell, line by line. Icons, hidden menus and controls are
 * left out; a switch reads as Yes / No, a select as its chosen option, and an image with
 * nothing else in the cell (a login-type logo, say) by its alt text.
 */
function cellText(td) {
    const lines = [];
    let line = '';
    const alts = [];
    const buttons = [];
    const flush = () => { if (line.trim()) lines.push(line.replace(/\s+/g, ' ').trim()); line = ''; };
    const walk = (node) => {
        if (node.nodeType === 3) { line += node.nodeValue; return; }
        if (node.nodeType !== 1) return;
        const el = node;
        const tag = el.tagName;
        if (SKIP_TAGS.has(tag) || el.hasAttribute('data-export-skip')
            || el.classList.contains('dropdown-menu') || el.classList.contains('visually-hidden')
            || el.classList.contains('tooltip')) return;
        if (tag === 'BR') { flush(); return; }
        if (tag === 'IMG') { const a = el.getAttribute('alt'); if (a) alts.push(a); return; }
        if (tag === 'BUTTON') { const t = (el.textContent || '').replace(/\s+/g, ' ').trim(); if (t) buttons.push(t); return; }
        if (tag === 'INPUT') {
            const type = (el.getAttribute('type') || 'text').toLowerCase();
            if (type === 'checkbox' || type === 'radio') line += (el.checked ? (__('yes') || 'Yes') : (__('no') || 'No'));
            else if (type !== 'hidden' && type !== 'file') line += el.value || '';
            return;
        }
        if (tag === 'SELECT') { const o = el.options[el.selectedIndex]; line += o ? o.text : ''; return; }
        // The element's real display decides the line break, so a name and the phone
        // number set under it read as two lines, and anything the page hides is skipped.
        const exportOnly = el.hasAttribute('data-export-only');
        const display = exportOnly ? 'block' : window.getComputedStyle(el).display;
        if (display === 'none') return;
        const block = BLOCK_TAGS.has(tag) || (display && !display.startsWith('inline') && display !== 'contents');
        if (block) flush();
        el.childNodes.forEach(walk);
        if (block) flush();
    };
    td.childNodes.forEach(walk);
    flush();
    if (lines.length) return lines.join('\n');
    // Nothing but a button (a name shown as a link-button) or an image: use those.
    if (buttons.length) return buttons.join(' ');
    return alts.join(', ');
}

export default {
    name: 'MazerDatatable',
    components: { ExportMenu },
    props: {
        /* Export (Excel, CSV, PDF, print, copy) of every row matching the filters. */
        exportable: { type: Boolean, default: true },
        /* Title of the file and the printout; defaults to the page heading. */
        exportTitle: { type: String, default: '' },
        /* For a list the server pages: answers every matching row (a Promise of an array).
           Without it the rows already in the browser are exported. */
        exportFetch: { type: Function, default: null },
        /* Column keys to leave out, on top of checkboxes and actions. */
        exportExclude: { type: Array, default: () => [] },
        items: { type: Array, default: () => [] },
        fields: { type: Array, default: () => [] },
        busy: { type: Boolean, default: false },
        filter: { type: [String, Object, Function], default: '' },
        filterIncludedFields: { type: Array, default: null },
        showEmpty: { type: Boolean, default: false },
        emptyText: { type: String, default: '' },
        bordered: { type: Boolean, default: false },
        striped: { type: Boolean, default: true },
        hover: { type: Boolean, default: false },
        small: { type: Boolean, default: false },
        stacked: { type: [Boolean, String], default: false },
        responsive: { type: [Boolean, String], default: false },
        currentPage: { type: Number, default: 1 },
        perPage: { type: Number, default: 0 },
        totalRows: { type: Number, default: null },
        sortBy: { type: String, default: '' },
        sortDesc: { type: Boolean, default: false },
        sortDirection: { type: String, default: 'asc' },
        showDetails: { type: Boolean, default: false },
        footClone: { type: Boolean, default: false },
        noFooterSorting: { type: Boolean, default: false },
        noBorderCollapse: { type: Boolean, default: false },
        tbodyTrClass: { type: [String, Function, Array], default: '' },
        detailsTdClass: { type: [String, Array], default: '' },
        stickyHeader: { type: [Boolean, String], default: false },
        primaryKey: { type: String, default: '' },
        headVariant: { type: String, default: 'light' },
    },
    emits: [
        'update:currentPage',
        'update:perPage',
        'update:sortBy',
        'update:sortDesc',
        'row-clicked',
        'sort-changed',
        'filtered',
    ],
    data() {
        return {
            internalSortBy: this.sortBy,
            internalSortDesc: this.sortDesc,
            expandedRows: new Set(),
            // Suppress the "no records" empty state until a real load has finished,
            // so it never flashes before the skeleton on first mount.
            seenData: false,
            exportTarget: null,
            exportFallback: false,
            exportChunk: null,
            exportOffset: 0,
            icons: {
                unsorted: markRaw(ChevronsUpDown),
                asc: markRaw(ChevronUp),
                desc: markRaw(ChevronDown),
                empty: markRaw(Inbox),
            },
        };
    },
    computed: {
        exportFields() {
            const skip = new Set([...EXPORT_SKIP_KEYS, ...(this.exportExclude || [])]);
            return this.normalizedFields.filter(f => f.exportable !== false && !skip.has(f.key)
                && !(f.label === '' && f.exportable !== true));
        },
        // Fixed 10 placeholder rows while busy.
        skeletonRows() {
            return 10;
        },
        normalizedFields() {
            const list = (this.fields || []).map(f => {
                if (typeof f === 'string') {
                    return { key: f, label: this.prettify(f), sortable: true };
                }
                return {
                    sortable: true,
                    ...f,
                    label: f.label !== undefined ? f.label : this.prettify(f.key),
                };
            });
            return list;
        },
        filteredItems() {
            const items = Array.isArray(this.items) ? this.items : [];
            const f = this.filter;
            if (!f || (typeof f === 'string' && !f.trim())) {
                return items;
            }
            if (typeof f === 'function') {
                return items.filter(item => f(item));
            }
            const needle = String(f).toLowerCase();
            const keys = (this.filterIncludedFields && this.filterIncludedFields.length)
                ? this.filterIncludedFields
                : this.normalizedFields.map(x => x.key);
            return items.filter(item => {
                for (const k of keys) {
                    const v = item?.[k];
                    if (v == null) continue;
                    if (String(v).toLowerCase().includes(needle)) return true;
                }
                return false;
            });
        },
        sortedItems() {
            const items = [...this.filteredItems];
            const key = this.internalSortBy;
            if (!key) return items;
            const desc = this.internalSortDesc;
            items.sort((a, b) => {
                const av = a?.[key];
                const bv = b?.[key];
                if (av == null && bv == null) return 0;
                if (av == null) return 1;
                if (bv == null) return -1;
                if (typeof av === 'number' && typeof bv === 'number') {
                    return desc ? bv - av : av - bv;
                }
                const as = String(av).toLowerCase();
                const bs = String(bv).toLowerCase();
                if (as < bs) return desc ? 1 : -1;
                if (as > bs) return desc ? -1 : 1;
                return 0;
            });
            return items;
        },
        paginatedItems() {
            const per = Number(this.perPage) || 0;
            if (per <= 0) return this.sortedItems;
            const page = Math.max(1, Number(this.currentPage) || 1);
            const start = (page - 1) * per;
            return this.sortedItems.slice(start, start + per);
        },
        wrapperClasses() {
            return {
                'table-responsive': this.responsive && typeof this.responsive !== 'string',
                [`table-responsive-${this.responsive}`]: typeof this.responsive === 'string' && this.responsive,
                'b-table-sticky-header': !!this.stickyHeader,
            };
        },
        tableClasses() {
            return {
                'table-bordered': this.bordered,
                'table-striped': this.striped,
                'table-hover': this.hover,
                'table-sm': this.small,
                [`b-table-stacked-${this.stacked}`]: typeof this.stacked === 'string' && this.stacked,
                'b-table-stacked': this.stacked === true,
            };
        },
    },
    watch: {
        sortBy(v) { this.internalSortBy = v; },
        sortDesc(v) { this.internalSortDesc = v; },
        internalSortBy(v) { this.$emit('update:sortBy', v); this.$emit('sort-changed', { sortBy: v, sortDesc: this.internalSortDesc }); },
        internalSortDesc(v) { this.$emit('update:sortDesc', v); this.$emit('sort-changed', { sortBy: this.internalSortBy, sortDesc: v }); },
        filteredItems(v) {
            this.$emit('filtered', v, v.length);
            this.syncPager();
        },

        filter(v, old) {
            if (String(v ?? '') !== String(old ?? '')) this.setPage(1);
        },
        // Suppress the "no records" empty state until a real load finishes, so it
        // never flashes before the skeleton on first mount.
        busy: {
            immediate: true,
            handler(v) {
                if (!v && (this._wasBusy || (this.items && this.items.length))) this.seenData = true;
                if (v) this._wasBusy = true;
                if (!v) this.$nextTick(this.syncPager);
            },
        },
        items(v) {
            if (v && v.length) this.seenData = true;
        },
    },
    mounted() {
        this.installStickyHead();
        if (!this.exportable) return;
        // One Export per toolbar: a page with two tables keeps the second one's in its own bar.
        const surface = this.$el.closest('.list-surface');
        const bar = surface && Array.from(surface.querySelectorAll('.list-toolbar'))
            .find(el => !el.closest('.modal') && !el.dataset.exportClaimed);
        if (bar && !this.$el.closest('.modal')) {
            bar.dataset.exportClaimed = '1';
            this.exportTarget = bar;
        } else {
            this.exportFallback = !this.$el.closest('.modal');
        }
    },
    updated() {
        // New rows change the table's height, so the header's stop point moves too.
        if (this._onHeadScroll) {
            this._floatDirty = true;
            this.placeHead();
        }
    },
    beforeUnmount() {
        if (this.exportTarget) delete this.exportTarget.dataset.exportClaimed;
        if (this._onHeadScroll) {
            document.removeEventListener('scroll', this._onHeadScroll, true);
            window.removeEventListener('resize', this._onHeadScroll);
        }
    },
    methods: {
        installStickyHead() {
            if (this.$el.closest('.modal')) return; // modals scroll on their own
            this._onHeadScroll = () => this.placeHead();
            document.addEventListener('scroll', this._onHeadScroll, { capture: true, passive: true });
            window.addEventListener('resize', this._onHeadScroll, { passive: true });
        },
        headParts() {
            const table = this.$el.querySelector(':scope > .table-responsive > table.dataTable-table, :scope > table.dataTable-table');
            const head = table && table.tHead;
            if (!head) return null;
            return { table, head, scroller: table.parentElement.classList.contains('table-responsive') ? table.parentElement : null };
        },
        hideFloatHead() {
            if (this._floatHead) this._floatHead.style.display = 'none';
            this._floatShown = false;
        },
        buildFloatHead(parts) {
            let box = this._floatHead;
            if (!box) {
                box = document.createElement('div');
                box.className = 'dt-float-head';
                box.setAttribute('aria-hidden', 'true');
                box.addEventListener('click', e => this.forwardHeadClick(e));
                this.$el.appendChild(box);
                this._floatHead = box;
            }
            const table = parts.table.cloneNode(false);
            table.removeAttribute('id');
            const head = parts.head.cloneNode(true);
            const src = parts.head.rows[0] ? parts.head.rows[0].cells : [];
            const dst = head.rows[0] ? head.rows[0].cells : [];
            for (let i = 0; i < src.length && i < dst.length; i++) {
                const w = src[i].getBoundingClientRect().width + 'px';
                dst[i].style.width = w;
                dst[i].style.minWidth = w;
                dst[i].style.maxWidth = w;
            }
            table.style.width = parts.table.offsetWidth + 'px';
            table.style.tableLayout = 'fixed';
            table.style.margin = '0';
            table.appendChild(head);
            box.replaceChildren(table);
            this._floatTable = table;
        },
        placeHead() {
            const parts = this.headParts();
            const headH = parts ? parts.head.offsetHeight : 0; // 0 when a stacked (phone) table hides it
            if (!headH) return this.hideFloatHead();
            const bar = document.querySelector('.app-header');
            const top = bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0;
            const rect = parts.table.getBoundingClientRect();
            const body = parts.table.tBodies[0];
            const lastRow = body && body.rows.length ? body.rows[body.rows.length - 1] : null;
            // Shown once the real header has gone under the app header, until the table's
            // end: then it slides up with the last row instead of covering it.
            const end = rect.bottom - (lastRow ? lastRow.offsetHeight : 0) - headH;
            if (rect.top >= top || end <= top - headH) return this.hideFloatHead();

            if (!this._floatShown || this._floatDirty) {
                this.buildFloatHead(parts);
                this._floatDirty = false;
            }
            const view = (parts.scroller || parts.table).getBoundingClientRect();
            const box = this._floatHead;
            box.style.display = 'block';
            box.style.top = Math.min(top, end) + 'px';
            box.style.left = view.left + 'px';
            box.style.width = view.width + 'px';
            const x = parts.scroller ? parts.scroller.scrollLeft : 0;
            this._floatTable.style.transform = x ? `translateX(${-x}px)` : '';
            this._floatShown = true;
        },
        /** A click on the pinned copy acts on the matching element of the real header. */
        forwardHeadClick(e) {
            const parts = this.headParts();
            if (!parts || !this._floatTable) return;
            const path = [];
            for (let el = e.target; el && el !== this._floatTable; el = el.parentElement) {
                if (!el.parentElement) return;
                path.unshift(Array.prototype.indexOf.call(el.parentElement.children, el));
            }
            let real = parts.table;
            for (const i of path) {
                real = real && real.children[i];
            }
            if (!real) return;
            e.preventDefault();
            // A sort icon is SVG, which has no click() of its own.
            if (typeof real.click === 'function') real.click();
            else real.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
            this._floatDirty = true;
            this.$nextTick(() => this.placeHead());
        },
        pagerOwner() {
            let p = this.$parent;
            for (let i = 0; p && i < 4; i++, p = p.$parent) {
                if (p.$data && Object.prototype.hasOwnProperty.call(p.$data, 'currentPage')) return p;
            }
            return null;
        },
        setPage(n) {
            if (Number(this.currentPage) === n) return;
            this.$emit('update:currentPage', n);
            const owner = this.pagerOwner();
            if (owner && Number(owner.currentPage) !== n) owner.currentPage = n;
        },

        syncPager() {
            const per = Number(this.perPage) || 0;
            const loaded = Array.isArray(this.items) ? this.items.length : 0;
            if (per <= 0 || this.busy || !loaded) return;
            const shown = this.filteredItems.length;
            const owner = this.pagerOwner();

            if (owner && Object.prototype.hasOwnProperty.call(owner.$data, 'totalRows')) {
                const total = Number(owner.totalRows) || 0;
                const ours = this._syncedTotal !== undefined && this._syncedTotal === total;
                if (ours || loaded >= total) {
                    if (total !== shown) owner.totalRows = shown;
                    this._syncedTotal = shown;
                }
            }

            const last = Math.max(1, Math.ceil(shown / per));
            if ((Number(this.currentPage) || 1) > last) this.setPage(last);
        },
        defaultExportTitle() {
            const page = this.$el.closest('.list-page, .page-content, .page-heading') || document;
            const head = page.querySelector('.page-head-title, .page-heading h3, h3');
            return (head && head.textContent.trim()) || document.title || 'export';
        },
        /* Every matching row, through the page's cell templates, as plain text. */
        async buildExportSheet() {
            const items = this.exportFetch ? (await this.exportFetch()) || [] : this.sortedItems;
            const fields = this.exportFields;
            const rows = [];
            try {
                for (let i = 0; i < items.length; i += EXPORT_CHUNK) {
                    this.exportOffset = i;
                    this.exportChunk = items.slice(i, i + EXPORT_CHUNK);
                    await this.$nextTick();
                    const body = this.$refs.exportBody;
                    if (!body) break;
                    body.querySelectorAll(':scope > tr').forEach(tr => {
                        rows.push(Array.from(tr.children).map(td => cellText(td)));
                    });
                }
            } finally {
                this.exportChunk = null;
            }
            // A column that is empty in every row (an image column, say) says nothing.
            const keep = fields.map((f, c) => rows.some(r => r[c] !== '' && r[c] !== '—' && r[c] !== '-'));
            return {
                title: this.exportTitle || this.defaultExportTitle(),
                headers: fields.filter((f, c) => keep[c]).map(f => String(f.label ?? f.key)),
                rows: rows.map(r => r.filter((v, c) => keep[c])),
            };
        },
        prettify(key) {
            if (!key) return '';
            return String(key).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
        },
        absoluteIndex(idx) {
            const per = Number(this.perPage) || 0;
            const page = Math.max(1, Number(this.currentPage) || 1);
            return per > 0 ? (page - 1) * per + idx : idx;
        },
        isExpanded(absIdx) {
            return this.expandedRows.has(absIdx);
        },
        toggleDetails(absIdx) {
            const s = new Set(this.expandedRows);
            if (s.has(absIdx)) s.delete(absIdx);
            else s.add(absIdx);
            this.expandedRows = s;
        },
        doSort(key) {
            if (this.internalSortBy !== key) {
                this.internalSortBy = key;
                this.internalSortDesc = this.sortDirection === 'desc';
                return;
            }
            if (!this.internalSortDesc) {
                this.internalSortDesc = true;
            } else {
                this.internalSortBy = '';
                this.internalSortDesc = false;
            }
        },
        // Unsorted columns show a neutral up/down affordance; the active one shows
        // the direction actually applied.
        sortIcon(field) {
            if (this.internalSortBy !== field.key) return this.icons.unsorted;
            return this.internalSortDesc ? this.icons.desc : this.icons.asc;
        },
        sortHeaderClass(field) {
            if (field.sortable === false) return '';
            return 'sortable-header';
        },
        formatCell(field, item) {
            const v = item?.[field.key];
            if (typeof field.formatter === 'function') {
                return field.formatter(v, field.key, item);
            }
            return v == null ? '' : v;
        },
        resolveRowClass(item, idx) {
            const c = this.tbodyTrClass;
            if (typeof c === 'function') return c(item, idx) || '';
            return c || '';
        },
        refresh() {
            // no-op: client-side, items are reactive
        },
    },
};
</script>

<style>
.dt-float-head {
    position: fixed;
    z-index: 15; /* under the app header (20) and its menus */
    overflow: hidden;
    display: none;
    background: var(--app-surface, #fff);
    box-shadow: 0 6px 10px -8px rgba(15, 23, 42, .25);
    pointer-events: auto;
}
.dt-float-head > table {
    background: var(--app-surface, #fff);
}

/* Content a page adds for the export only (see cellText). */
[data-export-only] {
    display: none !important;
}
</style>

<style scoped>
.dt-export-bar {
    display: flex;
    justify-content: flex-end;
    padding: .5rem .75rem;
}

.dt-export-stage {
    display: none;
}

.sortable-header {
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
}
/* Header label keeps its own colour on hover — only the sort icon reacts. */

/* Sort affordance: dim until the column is the one actually sorted. */
.dt-sort-icon {
    /* style.css sets a global `svg { display: block }`, which would drop the icon
       onto its own line under the column label. */
    display: inline-block !important;
    width: 14px;
    height: 14px;
    margin-inline-start: 5px;
    vertical-align: -3px;
    stroke-width: 2.25px;
    opacity: 0.55;
    transition: opacity 0.15s ease, color 0.15s ease;
}
.sortable-header:hover .dt-sort-icon {
    opacity: 0.9;
}
.dt-sort-icon.is-active {
    opacity: 1;
    color: var(--bs-primary);
}

.dt-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 0.5rem;
    padding: 2.5rem 1rem;
    color: var(--app-muted);
    font-size: 0.8125rem;
}
.dt-empty svg {
    opacity: 0.45;
}

.b-table-details > td {
    padding: 0.5rem 0.75rem;
}
</style>
