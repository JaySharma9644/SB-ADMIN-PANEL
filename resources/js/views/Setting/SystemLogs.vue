<template>
    <div class="list-page">
        <div class="page-head">
            <div>
                <h3 class="page-head-title">{{ __('system_logs') }}</h3>
                <div class="text-muted small">{{ __('system_logs_desc') }}</div>
            </div>
            <div class="ms-auto d-flex flex-wrap gap-2">
                <button class="btn btn-outline-primary d-inline-flex align-items-center gap-1"
                    :disabled="!files.length" @click="openBulk">
                    <CalendarRange :size="16" /> {{ __('export_or_delete_by_date') }}
                </button>
                <button class="btn btn-outline-secondary d-inline-flex align-items-center gap-1"
                    :disabled="!file || downloading" @click="download">
                    <b-spinner v-if="downloading" small /><Download v-else :size="16" /> {{ __('download') }}
                </button>
                <button v-if="$isSuperAdmin()" class="btn btn-outline-danger d-inline-flex align-items-center gap-1"
                    :disabled="!file || clearing" @click="clearFile">
                    <b-spinner v-if="clearing" small /><Trash2 v-else :size="16" /> {{ __('clear_logs') }}
                </button>
                <router-link to="/settings" class="btn btn-outline-secondary d-inline-flex align-items-center gap-1">
                    <ArrowLeft :size="16" /> {{ __('back') }}
                </router-link>
            </div>
        </div>

        <div class="sl-layout">
            <!-- Log files, newest first, grouped by kind. The open one is highlighted. -->
            <aside class="sl-files">
                <div class="sl-files-head">
                    <span>{{ __('log_files') }}</span>
                    <span class="sl-files-total">{{ files.length }} · {{ formatSize(totalSize) }}</span>
                </div>
                <div class="sl-files-list">
                    <template v-for="g in fileGroups" :key="g.key">
                        <div class="sl-files-group">{{ g.label }}</div>
                        <button v-for="f in g.files" :key="f.name" type="button" class="sl-file-item"
                            :class="{ 'is-active': f.name === file }" @click="openFile(f.name)">
                            <FileText :size="15" class="sl-file-ic" />
                            <span class="sl-file-text">
                                <span class="sl-file-name">{{ f.name }}</span>
                                <span class="sl-file-meta">{{ formatDay(f.date) }} · {{ formatSize(f.size) }}</span>
                            </span>
                        </button>
                    </template>
                    <div v-if="!files.length" class="sl-files-empty">{{ __('no_log_files') }}</div>
                </div>
            </aside>

        <div class="list-surface sl-main">
            <div class="list-toolbar flex-wrap gap-2">
                <div class="list-toolbar-start d-flex flex-wrap gap-2 align-items-center">
                    <span class="sl-open-name" v-if="file"><FileText :size="15" /> {{ file }}</span>

                    <!-- Levels present in this file, with how many of each. -->
                    <div class="sl-levels">
                        <button type="button" class="sl-level" :class="{ 'is-active': !level }" @click="setLevel('')">
                            {{ __('all') }} <span class="sl-level-n">{{ allCount }}</span>
                        </button>
                        <button v-for="l in levelChips" :key="l.key" type="button" class="sl-level"
                            :class="['lv-' + l.key, { 'is-active': level === l.key }]" @click="setLevel(l.key)">
                            {{ l.label }} <span class="sl-level-n">{{ l.count }}</span>
                        </button>
                    </div>
                </div>

                <div class="list-search">
                    <Search class="list-search-icon" />
                    <input v-model="search" type="search" class="form-control" :placeholder="__('search')"
                        @input="onSearch">
                </div>

                <!-- Live: re-reads the open file every 10 seconds, for watching a problem happen. -->
                <button type="button" class="sl-live" :class="{ 'is-on': live }" @click="toggleLive"
                    v-b-tooltip.hover :title="__('live_logs_hint')">
                    <span class="sl-live-dot"></span> {{ __('live') }}
                </button>

                <button class="list-icon-btn" v-b-tooltip.hover :title="__('refresh')" @click="refresh">
                    <RefreshCw :class="{ 'is-spinning': isLoading }" />
                </button>
            </div>

            <div v-if="meta.truncated" class="sl-note">
                <Info :size="15" />
                <span>{{ __('system_logs_truncated_note').replace(':size', formatSize(meta.size)) }}</span>
            </div>

            <MazerDatatable :items="entries" :fields="fields" :busy="isLoading" :exportable="false"
                show-details stacked="md" show-empty small :empty-text="__('no_log_entries')"
                :tbody-tr-class="rowClass">
                <template #cell(level)="row">
                    <span class="sl-badge" :class="'lv-' + row.item.level">{{ levelLabel(row.item.level) }}</span>
                </template>

                <template #cell(time)="row">
                    <span class="text-nowrap small">{{ row.item.time ? formatTime(row.item.time) : '—' }}</span>
                </template>

                <template #cell(message)="row">
                    <div class="sl-message" :class="{ 'is-clickable': row.item.details }"
                        @click="row.item.details && row.toggleDetails()">{{ row.item.message || '—' }}</div>
                </template>

                <template #cell(actions)="row">
                    <button v-if="row.item.details" type="button" class="list-action-btn"
                        v-b-tooltip.hover :title="row.detailsShowing ? __('hide_details') : __('details')"
                        @click="row.toggleDetails()">
                        <ChevronUp v-if="row.detailsShowing" :size="15" /><ChevronDown v-else :size="15" />
                    </button>
                    <button type="button" class="list-action-btn" v-b-tooltip.hover :title="__('copy')"
                        @click="copy(row.item)">
                        <Copy :size="15" />
                    </button>
                </template>

                <template #row-details="row">
                    <pre class="sl-details">{{ row.item.details }}</pre>
                </template>
            </MazerDatatable>

            <div class="list-footer">
                <div class="list-perpage">
                    <span>{{ __('per_page') }}</span>
                    <b-form-select v-model="perPage" :options="pageOptions" size="sm" class="form-select" />
                    <span class="list-range">{{ __('total_records') }} : {{ totalRows }}</span>
                </div>
                <b-pagination v-model="currentPage" :total-rows="totalRows" :per-page="perPage" size="sm"
                    class="mb-0 list-pagination" />
            </div>
        </div>
        </div>

        <!-- Export or delete several files at once, by the day they belong to. -->
        <b-modal v-model="bulk.open" :title="__('export_or_delete_by_date')" centered no-fade size="lg">
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label">{{ __('date_range') }}</label>
                    <date-range-picker v-model="bulk.range" :config="bulkPickerConfig" />
                    <div class="sl-quick mt-2">
                        <button v-for="q in quickRanges" :key="q.days" type="button" class="sl-level"
                            @click="setQuickRange(q.days)">{{ q.label }}</button>
                    </div>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label">{{ __('log_types') }}</label>
                    <div class="d-flex flex-column gap-1">
                        <label v-for="g in groupDefs" :key="g.key" class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" :value="g.key" v-model="bulk.groups">
                            <span class="form-check-label">{{ g.label }}</span>
                        </label>
                    </div>
                </div>
            </div>

            <div class="sl-bulk-summary mt-3">
                <strong>{{ bulkFiles.length }}</strong> {{ __('files') }} · <strong>{{ formatSize(bulkSize) }}</strong>
            </div>
            <div class="sl-bulk-list" v-if="bulkFiles.length">
                <div v-for="f in bulkFiles" :key="f.name" class="sl-bulk-row">
                    <span>{{ f.name }}</span>
                    <span class="text-muted">{{ formatSize(f.size) }}</span>
                </div>
            </div>
            <div v-else class="text-muted small mt-2">{{ __('no_log_files_in_range') }}</div>
            <p v-if="bulkHasToday" class="small text-muted mt-2 mb-0">{{ __('todays_log_is_emptied_note') }}</p>

            <template #footer>
                <b-button variant="secondary" @click="bulk.open = false">{{ __('cancel') }}</b-button>
                <b-button v-if="$isSuperAdmin()" variant="outline-danger" :disabled="!bulkFiles.length || !!bulk.busy"
                    @click="bulkDelete">
                    <b-spinner v-if="bulk.busy === 'delete'" small /> {{ __('delete') }}
                </b-button>
                <b-button variant="primary" :disabled="!bulkFiles.length || !!bulk.busy" @click="bulkDownload">
                    <b-spinner v-if="bulk.busy === 'download'" small /> {{ __('download_zip') }}
                </b-button>
            </template>
        </b-modal>
    </div>
</template>

<script>
import {
    ArrowLeft, RefreshCw, Search, Trash2, Download, Copy, ChevronDown, ChevronUp, Info, FileText, CalendarRange,
} from 'lucide-vue-next';
import DateRangePicker from '../../components/DateRangePicker.vue';
import { buildDateRangeConfig, toApiDate, getLastNDaysRange } from '../../utils/dateRange.js';

const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

/**
 * Settings → System Logs: the application's log files, newest entry first. Read-only,
 * apart from clearing a file (super admin). The server masks passwords and keys.
 */
export default {
    components: { ArrowLeft, RefreshCw, Search, Trash2, Download, Copy, ChevronDown, ChevronUp, Info, FileText, CalendarRange, DateRangePicker },
    data() {
        return {
            fields: [
                { key: 'level', label: __('level'), sortable: false, class: 'sl-col-start sl-col-fit' },
                { key: 'time', label: __('date'), sortable: false, class: 'sl-col-start sl-col-fit' },
                { key: 'message', label: __('message'), sortable: false, class: 'sl-col-start sl-col-grow' },
                { key: 'actions', label: __('actions'), sortable: false, class: 'text-center sl-col-fit' },
            ],
            files: [],
            file: '',
            level: '',
            search: '',
            entries: [],
            counts: {},
            meta: { size: 0, truncated: false },
            isLoading: false,
            downloading: false,
            clearing: false,
            totalRows: 0,
            currentPage: 1,
            perPage: 25,
            pageOptions: [25, 50, 100, 200],
            searchTimer: null,
            live: false,
            liveTimer: null,
            bulk: { open: false, range: '', groups: ['laravel', 'webhooks', 'other'], busy: '' },
            bulkPickerConfig: buildDateRangeConfig({ maxDate: new Date() }),
        };
    },
    computed: {
        groupDefs() {
            return [
                { key: 'laravel', label: __('application_logs') },
                { key: 'webhooks', label: __('webhook_logs') },
                { key: 'other', label: __('other_logs') },
            ];
        },
        fileGroups() {
            return this.groupDefs
                .map(g => ({ ...g, files: this.files.filter(f => f.group === g.key) }))
                .filter(g => g.files.length);
        },
        totalSize() {
            return this.files.reduce((t, f) => t + (f.size || 0), 0);
        },
        quickRanges() {
            return [
                { days: 7, label: __('last_7_days') },
                { days: 30, label: __('last_30_days') },
                { days: 90, label: __('last_90_days') },
            ];
        },
        bulkFrom() { return toApiDate(this.bulk.range, 'start'); },
        bulkTo() { return toApiDate(this.bulk.range, 'end'); },
        /* The same choice the server makes, so the list here is what will be exported or deleted. */
        bulkFiles() {
            if (!this.bulkFrom || !this.bulkTo) return [];
            return this.files.filter(f => this.bulk.groups.includes(f.group)
                && f.date >= this.bulkFrom && f.date <= this.bulkTo);
        },
        bulkSize() {
            return this.bulkFiles.reduce((t, f) => t + (f.size || 0), 0);
        },
        bulkHasToday() {
            const d = new Date();
            const today = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            return this.bulkFiles.some(f => f.date === today);
        },
        levelChips() {
            return LEVELS.filter(l => this.counts[l]).map(l => ({ key: l, label: this.levelLabel(l), count: this.counts[l] }));
        },
        allCount() {
            return Object.values(this.counts).reduce((a, b) => a + b, 0);
        },
    },
    watch: {
        currentPage(p) { this.load(p); },
        perPage() { this.load(1); },
    },
    created() {
        this.loadFiles(true);
    },
    beforeUnmount() {
        clearInterval(this.liveTimer);
    },
    methods: {
        loadFiles(first = false) {
            return axios.get(this.$apiUrl + '/system_logs')
                .then(r => {
                    this.files = r.data.data || [];
                    // Keep the open file if it still exists; else the most recently written one.
                    if (!this.files.some(f => f.name === this.file)) {
                        // The newest Laravel log first: that is where errors go.
                        const laravel = this.files.find(f => f.group === 'laravel');
                        this.file = (laravel || this.files[0] || {}).name || '';
                    }
                    if (this.file) this.load(1);
                    else { this.entries = []; this.counts = {}; this.totalRows = 0; }
                })
                .catch(e => { if (first) this.showError(e?.response?.data?.message || __('something_went_wrong')); });
        },
        load(page, quiet = false) {
            if (!this.file) return;
            this.currentPage = page || this.currentPage;
            // A live refresh updates the rows in place, without the loading skeleton.
            if (!quiet) this.isLoading = true;
            axios.get(this.$apiUrl + '/system_logs/entries', {
                params: {
                    file: this.file, level: this.level, search: this.search,
                    limit: this.perPage, offset: (this.currentPage - 1) * this.perPage,
                },
            })
                .then(r => {
                    if (r.data.status === 0) { this.showError(r.data.message); return; }
                    this.entries = r.data.data || [];
                    this.totalRows = r.data.total || 0;
                    this.counts = r.data.counts || {};
                    this.meta = { size: r.data.size || 0, truncated: !!r.data.truncated };
                })
                .catch(() => this.showError(__('something_went_wrong')))
                .finally(() => { this.isLoading = false; });
        },
        refresh() {
            this.loadFiles();
        },
        toggleLive() {
            this.live = !this.live;
            clearInterval(this.liveTimer);
            if (this.live) {
                this.load(1, true);
                this.liveTimer = setInterval(() => {
                    // Only while the newest entries are on screen and the tab is visible.
                    if (this.currentPage === 1 && !document.hidden) this.load(1, true);
                }, 10000);
            }
        },
        openFile(name) {
            if (name === this.file) return;
            this.file = name;
            this.level = '';
            this.load(1);
        },
        openBulk() {
            if (!this.bulk.range) this.bulk.range = getLastNDaysRange(30);
            this.bulk.open = true;
        },
        setQuickRange(days) {
            this.bulk.range = getLastNDaysRange(days);
        },
        bulkPayload() {
            return { from: this.bulkFrom, to: this.bulkTo, groups: this.bulk.groups };
        },
        bulkDownload() {
            this.bulk.busy = 'download';
            axios.post(this.$apiUrl + '/system_logs/bulk_download', this.bulkPayload(), { responseType: 'blob' })
                .then(async r => {
                    // An error comes back as JSON even though a file was asked for.
                    if ((r.data.type || '').includes('json')) {
                        const body = JSON.parse(await r.data.text());
                        this.showError(body.message);
                        return;
                    }
                    const url = URL.createObjectURL(r.data);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = `logs-${this.bulkFrom}-to-${this.bulkTo}.zip`;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                })
                .catch(() => this.showError(__('something_went_wrong')))
                .finally(() => { this.bulk.busy = ''; });
        },
        bulkDelete() {
            this.$swal.fire({
                title: __('are_you_sure'),
                text: __('delete_log_files_confirm').replace(':count', this.bulkFiles.length).replace(':size', this.formatSize(this.bulkSize)),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('delete'),
                cancelButtonText: __('cancel'),
                confirmButtonColor: '#d33',
            }).then(result => {
                if (!result.value) return;
                this.bulk.busy = 'delete';
                axios.post(this.$apiUrl + '/system_logs/bulk_delete', this.bulkPayload())
                    .then(r => {
                        if (r.data.status === 0) { this.showError(r.data.message); return; }
                        this.showMessage('success', r.data.message);
                        this.bulk.open = false;
                        this.loadFiles();
                    })
                    .catch(e => this.showError(e?.response?.data?.message || __('something_went_wrong')))
                    .finally(() => { this.bulk.busy = ''; });
            });
        },
        formatDay(d) {
            if (!d) return '';
            const [y, m, day] = String(d).split('-');
            return `${day}-${m}-${y}`;
        },
        setLevel(l) {
            this.level = l;
            this.load(1);
        },
        onSearch() {
            clearTimeout(this.searchTimer);
            this.searchTimer = setTimeout(() => this.load(1), 400);
        },
        download() {
            this.downloading = true;
            axios.get(this.$apiUrl + '/system_logs/download', { params: { file: this.file }, responseType: 'blob' })
                .then(r => {
                    const url = URL.createObjectURL(r.data);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = this.file;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                })
                .catch(() => this.showError(__('something_went_wrong')))
                .finally(() => { this.downloading = false; });
        },
        clearFile() {
            this.$swal.fire({
                title: __('are_you_sure'),
                text: __('clear_log_file_confirm').replace(':file', this.file),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('clear_logs'),
                cancelButtonText: __('cancel'),
                confirmButtonColor: '#d33',
            }).then(result => {
                if (!result.value) return;
                this.clearing = true;
                axios.post(this.$apiUrl + '/system_logs/clear', { file: this.file })
                    .then(r => {
                        if (r.data.status === 0) { this.showError(r.data.message); return; }
                        this.showMessage('success', r.data.message);
                        this.loadFiles();
                    })
                    .catch(e => this.showError(e?.response?.data?.message || __('something_went_wrong')))
                    .finally(() => { this.clearing = false; });
            });
        },
        copy(item) {
            const text = `[${item.time || ''}] ${item.level.toUpperCase()}: ${item.message}` + (item.details ? '\n' + item.details : '');
            const done = () => this.showMessage('success', __('copied'));
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done).catch(() => {});
                return;
            }
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
            done();
        },
        levelLabel(l) {
            const key = 'log_level_' + l;
            const t = __(key);
            return t && t !== key ? t : l.charAt(0).toUpperCase() + l.slice(1);
        },
        rowClass(item) {
            return item && ['emergency', 'alert', 'critical', 'error'].includes(item.level) ? 'sl-row-error' : '';
        },
        formatTime(t) {
            // Log times are the server's local time, written without a zone: shown as written.
            return String(t).replace('T', ' ').replace(/\.\d+/, '').replace(/([+-]\d{2}:?\d{2}|Z)$/, '');
        },
        formatSize(bytes) {
            const b = Number(bytes) || 0;
            if (b >= 1048576) return (b / 1048576).toFixed(1) + ' MB';
            if (b >= 1024) return (b / 1024).toFixed(1) + ' KB';
            return b + ' B';
        },
    },
};
</script>

<style>
/* Log columns read from the start, headings included (tables centre by default). */
.dataTable-table th.sl-col-start,
.dataTable-table td.sl-col-start {
    text-align: start !important;
}

/* Level, date and actions take their own width; the message gets the rest. */
.dataTable-table th.sl-col-fit,
.dataTable-table td.sl-col-fit {
    width: 1%;
    white-space: nowrap;
}

.dataTable-table th.sl-col-grow,
.dataTable-table td.sl-col-grow {
    width: auto;
    min-width: 320px;
}
</style>

<style scoped>
/* Two panes: the file list on the left, the open file on the right. They stack on a phone. */
.sl-layout {
    display: grid;
    grid-template-columns: 280px minmax(0, 1fr);
    gap: 1rem;
    align-items: start;
}

@media (max-width: 991.98px) {
    .sl-layout { grid-template-columns: 1fr; }
    .sl-files-list { max-height: 260px; }
}

.sl-files {
    background: var(--app-card-bg);
    border: 1px solid var(--app-card-border);
    border-radius: 12px;
    overflow: hidden;
    position: sticky;
    top: calc(var(--app-header-h, 64px) + 12px);
}

.sl-files-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: .8rem 1rem;
    border-bottom: 1px solid var(--app-card-border);
    font-weight: 600;
    color: var(--app-ink);
}

.sl-files-total {
    font-size: .75rem;
    font-weight: 500;
    color: var(--app-muted);
}

.sl-files-list {
    max-height: calc(100vh - 240px);
    overflow-y: auto;
    padding: .4rem;
}

.sl-files-group {
    font-size: .68rem;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: var(--app-muted);
    padding: .6rem .6rem .3rem;
}

.sl-file-item {
    display: flex;
    align-items: center;
    gap: .6rem;
    width: 100%;
    padding: .5rem .6rem;
    border: 0;
    border-radius: 8px;
    background: transparent;
    text-align: start;
    color: var(--app-ink);
}

.sl-file-item:hover {
    background: var(--app-hover);
}

.sl-file-item.is-active {
    background: var(--app-hover);
    color: var(--bs-primary);
    box-shadow: inset 3px 0 0 var(--bs-primary);
}

.sl-file-ic {
    flex-shrink: 0;
    color: var(--app-muted);
}

.sl-file-item.is-active .sl-file-ic {
    color: var(--bs-primary);
}

.sl-file-text {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.sl-file-name {
    font-size: .82rem;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.sl-file-meta {
    font-size: .72rem;
    color: var(--app-muted);
}

.sl-files-empty {
    padding: 1rem;
    color: var(--app-muted);
    font-size: .85rem;
}

.sl-main {
    min-width: 0;
}

.sl-open-name {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    font-weight: 600;
    font-size: .85rem;
    color: var(--app-ink);
    margin-inline-end: .25rem;
}

.sl-live {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    height: 36px;
    padding: 0 .75rem;
    border: 1px solid var(--app-card-border);
    border-radius: 8px;
    background: transparent;
    font-size: .82rem;
    color: var(--app-muted);
}

.sl-live-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #94a3b8;
}

.sl-live.is-on {
    border-color: #16a34a;
    color: #16a34a;
    background: rgba(22, 163, 74, .08);
}

.sl-live.is-on .sl-live-dot {
    background: #16a34a;
    animation: slPulse 1.2s ease-in-out infinite;
}

@keyframes slPulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(22, 163, 74, .5); }
    50% { box-shadow: 0 0 0 5px rgba(22, 163, 74, 0); }
}

@media (prefers-reduced-motion: reduce) {
    .sl-live.is-on .sl-live-dot { animation: none; }
}

.sl-quick {
    display: flex;
    flex-wrap: wrap;
    gap: .35rem;
}

.sl-bulk-summary {
    font-size: .9rem;
}

.sl-bulk-list {
    margin-top: .5rem;
    max-height: 220px;
    overflow-y: auto;
    border: 1px solid var(--app-card-border);
    border-radius: 8px;
}

.sl-bulk-row {
    display: flex;
    justify-content: space-between;
    gap: 1rem;
    padding: .4rem .75rem;
    font-size: .82rem;
    border-bottom: 1px solid var(--app-card-border);
}

.sl-bulk-row:last-child {
    border-bottom: 0;
}

.sl-levels {
    display: flex;
    flex-wrap: wrap;
    gap: .35rem;
}

.sl-level {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    border: 1px solid var(--app-card-border);
    background: transparent;
    border-radius: 999px;
    padding: .25rem .7rem;
    font-size: .8rem;
    color: var(--app-ink);
    cursor: pointer;
}

.sl-level.is-active {
    border-color: var(--bs-primary);
    background: var(--app-hover);
    color: var(--bs-primary);
    font-weight: 600;
}

.sl-level-n {
    font-size: .7rem;
    font-weight: 600;
    background: rgba(0, 0, 0, .06);
    border-radius: 999px;
    padding: .05rem .45rem;
}

.sl-note {
    display: flex;
    align-items: center;
    gap: .5rem;
    margin: .75rem 1rem 0;
    padding: .55rem .8rem;
    border-radius: 8px;
    background: rgba(245, 158, 11, .1);
    color: #92400e;
    font-size: .82rem;
}

.sl-badge {
    display: inline-block;
    padding: .2rem .55rem;
    border-radius: 6px;
    font-size: .72rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .02em;
    background: rgba(100, 116, 139, .14);
    color: #475569;
}

.lv-emergency.sl-badge, .lv-alert.sl-badge, .lv-critical.sl-badge, .lv-error.sl-badge {
    background: rgba(220, 38, 38, .12);
    color: #b91c1c;
}

.lv-warning.sl-badge, .lv-notice.sl-badge {
    background: rgba(245, 158, 11, .15);
    color: #b45309;
}

.lv-info.sl-badge {
    background: rgba(14, 165, 233, .12);
    color: #0369a1;
}

.lv-debug.sl-badge {
    background: rgba(124, 58, 237, .1);
    color: #6d28d9;
}

.sl-message {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: .8rem;
    word-break: break-word;
    white-space: pre-wrap;
    text-align: start;
}

.sl-message.is-clickable {
    cursor: pointer;
}

.sl-details {
    margin: 0;
    max-height: 420px;
    overflow: auto;
    padding: .75rem 1rem;
    border-radius: 8px;
    background: #0f172a;
    color: #e2e8f0;
    font-size: .75rem;
    line-height: 1.5;
    white-space: pre-wrap;
    word-break: break-word;
}

:deep(.sl-row-error) > td:first-child {
    box-shadow: inset 3px 0 0 #dc2626;
}
</style>
