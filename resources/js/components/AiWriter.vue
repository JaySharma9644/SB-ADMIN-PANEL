<template>
    <span v-if="$ai.enabled">
        <button type="button" class="btn btn-sm btn-outline-primary" @click="open">
            <Sparkles :size="15" /> {{ label || __('write_with_ai') }}
        </button>

        <!-- Brief + tone in, options out; the caller decides what "use" fills. -->
        <b-modal v-model="show" :title="label || __('write_with_ai')" size="lg" centered scrollable no-close-on-backdrop :no-footer="true">
            <div class="form-group mb-3">
                <label class="form-label">{{ kind === 'push' ? __('ai_what_is_it_about') : __('ai_extra_notes') }}
                    <small v-if="kind !== 'push'" class="text-muted">({{ __('optional') }})</small></label>
                <textarea class="form-control" rows="2" v-model="brief" maxlength="1000"
                    :placeholder="kind === 'push' ? __('ai_push_brief_placeholder') : __('ai_notes_placeholder')"></textarea>
            </div>
            <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <div class="flex-grow-1">
                    <label class="form-label">{{ __('tone') }}</label>
                    <AppSelect class="form-select" v-model="tone" :options="toneOptions" :searchable="false" :allow-empty="false" teleport />
                </div>
                <button type="button" class="btn btn-primary" :disabled="loading || (kind === 'push' && !brief.trim())" @click="generate">
                    <b-spinner v-if="loading" small></b-spinner>
                    <Sparkles v-else :size="15" /> {{ results.length || template ? __('regenerate') : __('generate') }}
                </button>
            </div>

            <div v-for="(opt, i) in results" :key="i" class="border rounded p-3 mb-2 d-flex gap-3 align-items-start">
                <div class="flex-grow-1 small">
                    <div class="fw-bold">{{ opt.title }}</div>
                    <div class="text-muted">{{ opt.message || opt.description }}</div>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" @click="use(opt)">{{ __('use_this') }}</button>
            </div>

            <div v-if="template" class="border rounded p-3">
                <div v-if="template.subject" class="small mb-2"><strong>{{ __('subject') }}:</strong> {{ template.subject }}</div>
                <div class="small text-muted ai-writer-body" v-html="$safeHtml(templatePreview)"></div>
                <div v-if="template.missing_placeholders.length" class="alert alert-warning py-2 small mt-2 mb-0">
                    {{ __('ai_missing_placeholders') }}: {{ template.missing_placeholders.join(', ') }}
                </div>
                <div class="text-end mt-2">
                    <button type="button" class="btn btn-sm btn-primary" @click="use(template)">{{ __('use_this') }}</button>
                </div>
            </div>
        </b-modal>
    </span>
</template>

<script>
import axios from 'axios';
import { Sparkles } from 'lucide-vue-next';
import { ensureAiStatus } from '../utils/aiStatus.js';

export default {
    name: 'AiWriter',
    components: { Sparkles },
    props: {
        kind: { type: String, required: true },
        context: { type: Object, default: () => ({}) },
        label: { type: String, default: '' },
    },
    emits: ['apply'],
    data() {
        return { show: false, brief: '', tone: 'friendly', loading: false, results: [], template: null };
    },
    computed: {
        toneOptions() {
            return ['friendly', 'professional', 'urgent', 'festive', 'playful'].map(t => ({ id: t, name: __('tone_' + t) }));
        },
        // SMS / push bodies are plain text; keep their line breaks in the preview.
        templatePreview() {
            const body = this.template?.body || '';
            if (/<[a-z][\s\S]*>/i.test(body)) return body;
            return body.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/\n/g, '<br>');
        },
    },
    created() {
        ensureAiStatus();
    },
    methods: {
        open() {
            this.results = [];
            this.template = null;
            this.show = true;
        },
        generate() {
            this.loading = true;
            axios.post(this.$apiUrl + '/ai/copy', { kind: this.kind, brief: this.brief, tone: this.tone, context: this.context })
                .then(r => {
                    if (r.data.status !== 1) { this.showError(r.data.message || __('ai_generation_failed')); return; }
                    const d = r.data.data || {};
                    if (this.kind === 'template') {
                        this.template = { subject: d.subject || '', body: d.body || '', missing_placeholders: d.missing_placeholders || [] };
                    } else {
                        this.results = d.options || [];
                        if (!this.results.length) this.showError(__('ai_generation_failed'));
                    }
                })
                .catch(err => this.showError(err.response?.data?.message || __('ai_generation_failed')))
                .finally(() => { this.loading = false; });
        },
        use(option) {
            this.$emit('apply', option);
            this.show = false;
        },
    },
};
</script>

<style scoped>
.ai-writer-body { max-height: 320px; overflow: auto; }
</style>
