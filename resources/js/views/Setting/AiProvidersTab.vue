<template>
    <div>
        <!-- Master switch: off hides every AI button in the panel. -->
        <div class="ai-master d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <div>
                <h5 class="mb-1">{{ __('ai_content_generation') }}</h5>
                <p class="text-muted small mb-0">{{ __('ai_settings_hint') }}</p>
                <div v-if="activeProvider && activeProvider.configured" class="small mt-1">
                    {{ __('ai_using') }} <strong>{{ activeProvider.name }}</strong>
                    <span v-if="activeProvider.model" class="text-muted"> · {{ activeProvider.model }}</span>
                </div>
            </div>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="ai_enabled"
                    :checked="enabled" :disabled="readonly || toggling" @change="toggleEnabled($event)">
                <label class="form-check-label" for="ai_enabled">{{ enabled ? __('enabled') : __('disabled') }}</label>
            </div>
        </div>

        <div v-if="loading" class="text-center text-muted py-4"><b-spinner small></b-spinner></div>

        <div v-else class="ai-provider-list">
            <div v-for="p in providers" :key="p.id" class="ai-provider" :class="{ 'is-open': openId === p.id, 'is-active': p.active }">
                <div class="ai-provider-row" @click="toggleOpen(p)">
                    <span class="ai-provider-logo">
                        <Settings2 v-if="p.id === 'custom'" :size="20" />
                        <img v-else :src="$baseUrl + '/images/ai-providers/' + p.id + '.svg'" :alt="p.name" loading="lazy">
                    </span>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold">{{ p.id === 'custom' ? __('ai_provider_custom') : p.name }}</div>
                        <div class="text-muted small text-truncate">{{ __('ai_provider_desc_' + p.id) }}</div>
                    </div>
                    <span v-if="p.active" class="status-pill is-active text-nowrap">{{ __('active') }}</span>
                    <span v-else-if="p.configured" class="badge bg-light text-dark border text-nowrap">{{ __('ai_ready') }}</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1 text-nowrap"
                        @click.stop="toggleOpen(p)">
                        <SlidersHorizontal :size="14" />
                        <span class="d-none d-sm-inline">{{ p.model ? __('ai_model') : __('configure') }}</span>
                    </button>
                    <!-- One provider is in use at a time; picking one switches from the other. -->
                    <div class="form-check form-switch mb-0" @click.stop>
                        <input class="form-check-input" type="checkbox" role="switch" :checked="p.active"
                            :disabled="readonly" :title="__('ai_use_this_provider')"
                            @change="useProvider(p, $event)">
                    </div>
                </div>

                <div v-if="openId === p.id" class="ai-provider-config">
                    <div class="row">
                        <div class="form-group col-md-6" v-if="p.base_url_editable">
                            <label class="ai-field-label">{{ __('ai_base_url') }}</label>
                            <input type="url" class="form-control" v-model.trim="form.base_url" :readonly="readonly"
                                placeholder="https://api.example.com/v1">
                            <small class="text-muted">{{ __('ai_base_url_hint') }}</small>
                        </div>
                        <div class="form-group col-md-6">
                            <label class="ai-field-label">
                                <span>{{ __('api_key') }} <small v-if="!p.key_required" class="text-muted">({{ __('optional') }})</small></span>
                                <a v-if="p.key_url" :href="p.key_url" target="_blank" rel="noopener" class="small text-primary">
                                    {{ __('ai_get_api_key') }}
                                </a>
                            </label>
                            <input type="text" class="form-control" autocomplete="off" v-model="form.api_key"
                                :readonly="readonly" :placeholder="readonly ? __('demo_mode') : __('ai_paste_api_key')"
                                @change="loadModels(true)">
                            <small class="text-muted">{{ __('ai_api_key_hint') }}</small>
                        </div>
                        <div class="form-group col-md-6">
                            <label class="ai-field-label">{{ __('ai_model') }}</label>
                            <div class="d-flex gap-2 align-items-start">
                                <AppSelect class="form-select flex-grow-1" v-model="form.model" :options="modelOptions" taggable
                                    :loading="models.loading" :placeholder="__('select_or_type_model')" :disabled="readonly" teleport />
                                <button type="button" class="btn btn-outline-secondary text-nowrap"
                                    :disabled="models.loading || readonly" @click="loadModels(false)">
                                    <RefreshCw :size="15" /> {{ __('load_models') }}
                                </button>
                            </div>
                            <small v-if="models.error" class="text-danger d-block">{{ models.error }}</small>
                            <small v-else class="text-muted d-block">{{ __('ai_model_hint') }}</small>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="test.loading || readonly || !form.model" @click="runTest(p)">
                            <b-spinner v-if="test.loading" small></b-spinner>
                            <PlugZap v-else :size="15" /> {{ __('test_connection') }}
                        </button>
                        <span v-if="test.ok === true" class="text-success small">{{ __('ai_connection_ok') }} ({{ test.model }})</span>
                        <span v-else-if="test.ok === false" class="text-danger small">{{ test.message }}</span>
                        <div class="ms-auto d-flex gap-2" v-if="canEdit">
                            <button type="button" class="btn btn-sm btn-outline-primary" :disabled="busyId === p.id" @click="save(p, false)">
                                {{ __('save') }}
                            </button>
                            <button v-if="!p.active" type="button" class="btn btn-sm btn-primary" :disabled="busyId === p.id" @click="save(p, true)">
                                <b-spinner v-if="busyId === p.id" small></b-spinner> {{ __('ai_save_and_use') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Collapsed by default: a one-line total, details on demand. -->
        <div v-if="usage.length" class="mt-3">
            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none d-inline-flex align-items-center gap-1"
                :aria-expanded="usageOpen" @click="usageOpen = !usageOpen">
                <ChevronDown :size="15" class="ai-usage-chevron" :class="{ 'is-open': usageOpen }" />
                {{ __('ai_usage_last_30_days') }}
                <span class="text-muted">({{ usageTotal }} {{ __('calls') }})</span>
            </button>
            <div v-show="usageOpen" class="table-responsive mt-2">
                <table class="table table-sm small mb-0">
                    <thead><tr>
                        <th>{{ __('feature') }}</th><th class="text-end">{{ __('calls') }}</th>
                        <th class="text-end">{{ __('failed') }}</th><th class="text-end">{{ __('tokens') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="u in usage" :key="u.feature">
                            <td>{{ featureLabel(u.feature) }}</td>
                            <td class="text-end">{{ u.calls }}</td>
                            <td class="text-end">{{ u.failed }}</td>
                            <td class="text-end">{{ Number(u.input_tokens) + Number(u.output_tokens) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script>
import axios from 'axios';
import { RefreshCw, PlugZap, ChevronDown, SlidersHorizontal, Settings2 } from 'lucide-vue-next';
import { refreshAiStatus } from '../../utils/aiStatus.js';

/**
 * The AI tab of Third-party API credentials: every supported AI service in one list.
 * Each keeps its own key and model; one is in use at a time.
 */
export default {
    name: 'AiProvidersTab',
    components: { RefreshCw, PlugZap, ChevronDown, SlidersHorizontal, Settings2 },
    props: {
        // Demo mode for anyone but the super admin: nothing can be read or changed.
        readonly: { type: Boolean, default: false },
        canEdit: { type: Boolean, default: true },
    },
    data() {
        return {
            loading: true,
            enabled: false,
            providers: [],
            openId: null,
            form: { api_key: '', model: '', base_url: '' },
            models: { list: [], loading: false, error: '' },
            test: { loading: false, ok: null, message: '', model: '' },
            busyId: null,
            toggling: false,
            usage: [],
            usageOpen: false,
        };
    },
    computed: {
        activeProvider() {
            return this.providers.find(p => p.active) || null;
        },
        openProvider() {
            return this.providers.find(p => p.id === this.openId) || null;
        },
        // The loaded list, plus the saved model so it shows before loading.
        modelOptions() {
            const list = this.models.list.slice();
            if (this.form.model && !list.some(m => m.id === this.form.model)) list.unshift({ id: this.form.model, name: this.form.model });
            return list;
        },
        usageTotal() {
            return this.usage.reduce((sum, u) => sum + Number(u.calls || 0), 0);
        },
    },
    created() {
        this.load();
        axios.get(this.$apiUrl + '/ai/usage').then(r => { this.usage = r.data?.data || []; }).catch(() => {});
    },
    methods: {
        apply(data) {
            if (!data) return;
            this.enabled = !!data.enabled;
            this.providers = data.providers || [];
        },
        load() {
            this.loading = true;
            axios.get(this.$apiUrl + '/ai/settings')
                .then(r => { if (r.data.status === 1) this.apply(r.data.data); })
                .finally(() => { this.loading = false; });
        },
        toggleOpen(p) {
            if (this.openId === p.id) { this.openId = null; return; }
            this.openId = p.id;
            this.form = { api_key: p.api_key || '', model: p.model || '', base_url: p.base_url_editable ? (p.base_url || '') : '' };
            this.models = { list: [], loading: false, error: '' };
            this.test = { loading: false, ok: null, message: '', model: '' };
            if (p.configured) this.loadModels(true);
        },
        payload(p) {
            return { provider: p.id, api_key: this.form.api_key, model: this.form.model, base_url: this.form.base_url };
        },
        // quiet: on open / key change, so a missing key shows no error.
        loadModels(quiet) {
            const p = this.openProvider;
            if (!p) return;
            if (p.key_required && !this.form.api_key) {
                if (!quiet) this.models.error = __('ai_enter_key_first');
                return;
            }
            this.models.loading = true;
            this.models.error = '';
            axios.post(this.$apiUrl + '/ai/models', this.payload(p))
                .then(r => {
                    if (this.openId !== p.id) return;
                    if (r.data.status === 1) {
                        this.models.list = (r.data.data || []).map(m => ({ id: m.id, name: m.name || m.id }));
                        if (!this.models.list.length && !quiet) this.models.error = __('ai_no_models_found');
                    } else if (!quiet) {
                        this.models.error = r.data.message;
                    }
                })
                .catch(err => { if (!quiet) this.models.error = err?.response?.data?.message || __('something_went_wrong'); })
                .finally(() => { this.models.loading = false; });
        },
        runTest(p) {
            this.test = { loading: true, ok: null, message: '', model: '' };
            axios.post(this.$apiUrl + '/ai/test', this.payload(p))
                .then(r => {
                    this.test.ok = r.data.status === 1;
                    this.test.message = r.data.message;
                    this.test.model = r.data.data?.model || this.form.model;
                })
                .catch(err => { this.test.ok = false; this.test.message = err?.response?.data?.message || __('something_went_wrong'); })
                .finally(() => { this.test.loading = false; });
        },
        save(p, activate) {
            this.busyId = p.id;
            const body = { ...this.payload(p), activate: activate ? 1 : 0 };
            if (!p.base_url_editable) delete body.base_url;
            axios.post(this.$apiUrl + '/ai/settings/save', body)
                .then(r => {
                    this.apply(r.data.data);
                    if (r.data.status !== 1) { this.showError(r.data.message || __('something_went_wrong')); return; }
                    this.showMessage('success', activate ? __('ai_provider_activated') : __('ai_provider_saved'));
                    const fresh = this.providers.find(x => x.id === p.id);
                    if (fresh) this.form.api_key = fresh.api_key;
                    refreshAiStatus();
                })
                .catch(err => this.showError(err?.response?.data?.message || __('something_went_wrong')))
                .finally(() => { this.busyId = null; });
        },
        // Switching to a provider that is not set up opens its settings instead.
        useProvider(p, event) {
            // One provider is always in use: switching the active one off does nothing.
            // (Not disabled, so the "on" switch keeps its full colour.)
            if (p.active || this.busyId) {
                event.target.checked = p.active;
                return;
            }
            if (!p.configured) {
                event.target.checked = false;
                if (this.openId !== p.id) this.toggleOpen(p);
                this.showError(__('ai_provider_not_ready'));
                return;
            }
            this.busyId = p.id;
            axios.post(this.$apiUrl + '/ai/settings/save', { provider: p.id, activate: 1 })
                .then(r => {
                    this.apply(r.data.data);
                    if (r.data.status !== 1) { this.showError(r.data.message || __('something_went_wrong')); return; }
                    this.showMessage('success', __('ai_provider_activated'));
                    refreshAiStatus();
                })
                .catch(err => { event.target.checked = false; this.showError(err?.response?.data?.message || __('something_went_wrong')); })
                .finally(() => { this.busyId = null; });
        },
        toggleEnabled(event) {
            const on = event.target.checked;
            this.toggling = true;
            axios.post(this.$apiUrl + '/ai/settings/toggle', { enabled: on ? 1 : 0 })
                .then(r => {
                    this.apply(r.data.data);
                    if (r.data.status !== 1) { event.target.checked = this.enabled; this.showError(r.data.message || __('something_went_wrong')); return; }
                    refreshAiStatus();
                })
                .catch(err => { event.target.checked = this.enabled; this.showError(err?.response?.data?.message || __('something_went_wrong')); })
                .finally(() => { this.toggling = false; });
        },
        featureLabel(feature) {
            const key = 'ai_feature_' + feature;
            const label = __(key);
            return label === key ? feature : label;
        },
    },
};
</script>

<style scoped>
.ai-master { padding-bottom: .75rem; border-bottom: 1px solid var(--app-card-border); }
.ai-provider-list { border: 1px solid var(--app-card-border); border-radius: .6rem; overflow: hidden; }
.ai-provider + .ai-provider { border-top: 1px solid var(--app-card-border); }
.ai-provider-row { display: flex; align-items: center; gap: .9rem; padding: .85rem 1rem; cursor: pointer; }
.ai-provider-row:hover { background: var(--app-thead-bg); }
.ai-provider.is-open .ai-provider-row { background: var(--app-thead-bg); }
/* Always a light tile: several logos are black marks that vanish on a dark background. */
.ai-provider-logo {
    flex: 0 0 40px; width: 40px; height: 40px; border-radius: .55rem;
    display: inline-flex; align-items: center; justify-content: center;
    background: #fff; color: #475569; border: 1px solid var(--app-card-border);
}
.ai-provider-logo img { width: 24px; height: 24px; object-fit: contain; }
.ai-provider-config { padding: 1rem 1rem 1rem calc(1rem + 40px + .9rem); border-top: 1px dashed var(--app-card-border); }
/* The global ".tab-content .form-group:first-child" adds space above the first field
   only; inside a tab that dropped the first column below the others. */
.ai-provider-config .row > .form-group { margin-top: 0; }
/* Same label row and control height in every column, so key, base URL and model line up. */
.ai-field-label {
    display: flex; align-items: center; justify-content: space-between; gap: .5rem;
    min-height: 1.5rem; margin-bottom: .35rem;
}
.ai-provider-config .form-control,
.ai-provider-config .btn-outline-secondary { min-height: calc(1.4em + 0.9rem + 2px); }
.ai-usage-chevron { transition: transform .15s; transform: rotate(-90deg); }
.ai-usage-chevron.is-open { transform: rotate(0deg); }
@media (max-width: 575.98px) {
    .ai-provider-row { gap: .6rem; padding: .75rem; }
    .ai-provider-config { padding: .75rem; }
}
</style>
