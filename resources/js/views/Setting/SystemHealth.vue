<template>
    <div class="list-page">
        <div class="page-head">
            <div>
                <h3 class="page-head-title">{{ __('system_health') }}</h3>
                <div class="text-muted small">
                    {{ __('system_health_desc') }}
                    <span v-if="checkedAt"> · {{ __('checked_at') }} {{ $filters.formatDateTime(checkedAt) }}</span>
                </div>
            </div>
            <div class="ms-auto d-flex gap-2">
                <button class="btn btn-outline-secondary d-inline-flex align-items-center gap-1" :disabled="isLoading"
                    @click="copyReport">
                    <Copy :size="16" /> {{ __('copy_report') }}
                </button>
                <button class="btn btn-primary d-inline-flex align-items-center gap-1" :disabled="isLoading" @click="load">
                    <RefreshCw :size="16" :class="{ 'is-spinning': isLoading }" /> {{ __('run_checks') }}
                </button>
                <router-link to="/settings" class="btn btn-outline-secondary d-inline-flex align-items-center gap-1">
                    <ArrowLeft :size="16" /> {{ __('back') }}
                </router-link>
            </div>
        </div>

        <!-- Overall result: problems first, so the one thing to fix is at the top. -->
        <div class="sh-summary" :class="'is-' + overall">
            <component :is="overallIcon" :size="26" class="sh-summary-ic" />
            <div class="sh-summary-text">
                <div class="sh-summary-title">{{ overallTitle }}</div>
                <div class="sh-summary-sub">
                    <span class="sh-pill is-ok">{{ summary.ok }} {{ __('ok') }}</span>
                    <span class="sh-pill is-warning">{{ summary.warning }} {{ __('warnings') }}</span>
                    <span class="sh-pill is-error">{{ summary.error }} {{ __('problems') }}</span>
                </div>
            </div>
            <div class="form-check form-switch ms-auto mb-0">
                <input id="sh-only-issues" v-model="onlyIssues" class="form-check-input" type="checkbox">
                <label class="form-check-label small" for="sh-only-issues">{{ __('show_only_issues') }}</label>
            </div>
        </div>

        <div v-if="isLoading && !sections.length" class="sh-grid">
            <div v-for="n in 6" :key="n" class="sh-card"><span class="skel skel-row" :style="{ height: (120 + (n % 3) * 70) + 'px' }"></span></div>
        </div>

        <div v-else class="sh-grid">
            <div v-for="sec in visibleSections" :key="sec.key" class="sh-card">
                <div class="sh-card-head">
                    <span class="sh-card-ic"><component :is="sectionIcon(sec.key)" :size="17" /></span>
                    <span class="sh-card-title">{{ sec.title }}</span>
                    <span class="sh-card-badge" :class="'is-' + sectionStatus(sec)">{{ sectionCount(sec) }}</span>
                </div>
                <div class="sh-rows">
                    <div v-for="c in sec.visibleChecks" :key="c.key" class="sh-row">
                        <component :is="statusIcon(c.status)" :size="16" class="sh-row-ic" :class="'is-' + c.status" />
                        <div class="sh-row-main">
                            <div class="sh-row-top">
                                <span class="sh-row-label">{{ c.label }}</span>
                                <span class="sh-row-value" :class="'is-' + c.status">{{ c.value }}</span>
                            </div>
                            <div v-if="c.hint" class="sh-row-hint">{{ c.hint }}</div>
                        </div>
                    </div>
                    <div v-if="!sec.visibleChecks.length" class="sh-row-empty">{{ __('all_checks_passed') }}</div>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import { markRaw } from 'vue';
import {
    ArrowLeft, RefreshCw, Copy, CircleCheck, TriangleAlert, CircleX, Server, Cpu, HardDrive, Database,
    Puzzle, Workflow, Plug, AppWindow,
} from 'lucide-vue-next';

const ICONS = {
    ok: markRaw(CircleCheck), warning: markRaw(TriangleAlert), error: markRaw(CircleX),
    application: markRaw(AppWindow), background: markRaw(Workflow), services: markRaw(Plug),
    server: markRaw(Server), php: markRaw(Puzzle), storage: markRaw(HardDrive), database: markRaw(Database),
    cpu: markRaw(Cpu),
};

/** Settings → System Health: read-only server checks with plain-language fixes. */
export default {
    components: { ArrowLeft, RefreshCw, Copy },
    data() {
        return {
            sections: [],
            summary: { ok: 0, warning: 0, error: 0 },
            checkedAt: '',
            isLoading: false,
            onlyIssues: false,
        };
    },
    computed: {
        overall() {
            if (this.summary.error) return 'error';
            if (this.summary.warning) return 'warning';
            return 'ok';
        },
        overallIcon() {
            return ICONS[this.overall];
        },
        overallTitle() {
            if (this.summary.error) return __('health_overall_error').replace(':count', this.summary.error);
            if (this.summary.warning) return __('health_overall_warning').replace(':count', this.summary.warning);
            return __('health_overall_ok');
        },
        visibleSections() {
            // Sections with a problem come first.
            const rank = { error: 0, warning: 1, ok: 2 };
            return this.sections
                .map(s => ({ ...s, visibleChecks: this.onlyIssues ? s.checks.filter(c => c.status !== 'ok') : this.sortChecks(s.checks) }))
                .filter(s => !this.onlyIssues || s.visibleChecks.length)
                .sort((a, b) => rank[this.sectionStatus(a)] - rank[this.sectionStatus(b)]);
        },
    },
    created() {
        this.load();
    },
    methods: {
        load() {
            this.isLoading = true;
            axios.get(this.$apiUrl + '/system_health')
                .then(r => {
                    if (r.data.status === 0) { this.showError(r.data.message); return; }
                    this.sections = r.data.data || [];
                    this.summary = r.data.summary || this.summary;
                    this.checkedAt = r.data.checked_at || '';
                })
                .catch(e => this.showError(e?.response?.data?.message || __('something_went_wrong')))
                .finally(() => { this.isLoading = false; });
        },
        sortChecks(checks) {
            const rank = { error: 0, warning: 1, ok: 2 };
            return [...checks].sort((a, b) => rank[a.status] - rank[b.status]);
        },
        sectionStatus(sec) {
            if (sec.checks.some(c => c.status === 'error')) return 'error';
            if (sec.checks.some(c => c.status === 'warning')) return 'warning';
            return 'ok';
        },
        sectionCount(sec) {
            const bad = sec.checks.filter(c => c.status !== 'ok').length;
            return bad ? bad + ' ' + (bad === 1 ? __('issue') : __('issues')) : __('ok');
        },
        sectionIcon(key) {
            return ICONS[key] || ICONS.cpu;
        },
        statusIcon(status) {
            return ICONS[status] || ICONS.ok;
        },
        /* Plain text of every check, for pasting into a support ticket. */
        copyReport() {
            const mark = { ok: '✓', warning: '!', error: '✗' };
            const lines = [__('system_health') + ' — ' + (this.checkedAt ? new Date(this.checkedAt).toLocaleString() : '')];
            this.sections.forEach(s => {
                lines.push('', '== ' + s.title + ' ==');
                s.checks.forEach(c => lines.push(`${mark[c.status]} ${c.label}: ${c.value}`));
            });
            const text = lines.join('\n');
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
    },
};
</script>

<style scoped>
.sh-summary {
    display: flex;
    align-items: center;
    gap: .9rem;
    flex-wrap: wrap;
    padding: 1rem 1.15rem;
    margin-bottom: 1rem;
    border-radius: 12px;
    border: 1px solid var(--app-card-border);
    background: var(--app-card-bg);
}

.sh-summary.is-ok { border-color: rgba(22, 163, 74, .35); background: rgba(22, 163, 74, .06); }
.sh-summary.is-warning { border-color: rgba(245, 158, 11, .4); background: rgba(245, 158, 11, .07); }
.sh-summary.is-error { border-color: rgba(220, 38, 38, .35); background: rgba(220, 38, 38, .06); }
.sh-summary.is-ok .sh-summary-ic { color: #16a34a; }
.sh-summary.is-warning .sh-summary-ic { color: #d97706; }
.sh-summary.is-error .sh-summary-ic { color: #dc2626; }

.sh-summary-title {
    font-weight: 700;
    color: var(--app-ink);
}

.sh-summary-sub {
    display: flex;
    gap: .4rem;
    margin-top: .3rem;
    flex-wrap: wrap;
}

.sh-pill {
    font-size: .72rem;
    font-weight: 600;
    padding: .15rem .55rem;
    border-radius: 999px;
}

.sh-pill.is-ok { background: rgba(22, 163, 74, .12); color: #15803d; }
.sh-pill.is-warning { background: rgba(245, 158, 11, .15); color: #b45309; }
.sh-pill.is-error { background: rgba(220, 38, 38, .12); color: #b91c1c; }

.sh-grid {

    column-width: 340px;
    column-gap: 1rem;
}

.sh-card {
    break-inside: avoid;
    -webkit-column-break-inside: avoid;
    display: inline-block;
    width: 100%;
    margin-bottom: 1rem;
    vertical-align: top;
    background: var(--app-card-bg);
    border: 1px solid var(--app-card-border);
    border-radius: 12px;
    overflow: hidden;
}

/* Phones: one column. */
@media (max-width: 575.98px) {
    .sh-grid { column-count: 1; }
}

.sh-card-head {
    display: flex;
    align-items: center;
    gap: .6rem;
    padding: .8rem 1rem;
    border-bottom: 1px solid var(--app-card-border);
}

.sh-card-ic {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    background: var(--app-hover);
    color: var(--bs-primary);
}

.sh-card-title {
    font-weight: 700;
    color: var(--app-ink);
}

.sh-card-badge {
    margin-inline-start: auto;
    font-size: .72rem;
    font-weight: 600;
    padding: .15rem .55rem;
    border-radius: 999px;
}

.sh-card-badge.is-ok { background: rgba(22, 163, 74, .12); color: #15803d; }
.sh-card-badge.is-warning { background: rgba(245, 158, 11, .15); color: #b45309; }
.sh-card-badge.is-error { background: rgba(220, 38, 38, .12); color: #b91c1c; }

.sh-rows {
    padding: .35rem 0;
}

.sh-row {
    display: flex;
    gap: .6rem;
    padding: .5rem 1rem;
}

.sh-row + .sh-row {
    border-top: 1px dashed var(--app-card-border);
}

.sh-row-ic {
    flex-shrink: 0;
    margin-top: 2px;
}

.sh-row-ic.is-ok { color: #16a34a; }
.sh-row-ic.is-warning { color: #d97706; }
.sh-row-ic.is-error { color: #dc2626; }

.sh-row-main {
    flex: 1;
    min-width: 0;
}

.sh-row-top {
    display: flex;
    justify-content: space-between;
    gap: .75rem;
    font-size: .84rem;
}

.sh-row-label {
    color: var(--app-ink);
}

.sh-row-value {
    font-weight: 600;
    text-align: end;
    word-break: break-word;
    color: var(--app-ink);
}

.sh-row-value.is-warning { color: #b45309; }
.sh-row-value.is-error { color: #b91c1c; }

.sh-row-hint {
    margin-top: .2rem;
    font-size: .76rem;
    color: var(--app-muted);
}

.sh-row-empty {
    padding: .6rem 1rem;
    font-size: .84rem;
    color: var(--app-muted);
}

.is-spinning {
    animation: shSpin .8s linear infinite;
}

@keyframes shSpin {
    to { transform: rotate(360deg); }
}
</style>
