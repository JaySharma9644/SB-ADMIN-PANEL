<template>
    <div class="hb-editor">
        <!-- ===== Top bar ===== -->
        <div class="hb-topbar">
            <div class="d-flex align-items-center gap-2">
                <router-link to="/category_builder" class="btn btn-sm btn-light">
                    <ArrowLeft :size="16" />
                </router-link>
                <input type="text" class="form-control form-control-sm hb-name-input" v-model="name"
                    :placeholder="__('enter_layout_name')">
                <span class="badge" :class="status === 'published' ? 'bg-success' : 'bg-warning'">
                    {{ status === 'published' ? __('published') : __('draft') }}
                </span>
                <span v-if="isDefault" class="badge bg-primary-subtle text-primary">{{ __('default') }}</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <div class="btn-group btn-group-sm me-1" role="group">
                    <button type="button" class="btn"
                        :class="previewSource === 'draft' ? 'btn-secondary' : 'btn-outline-secondary'"
                        @click="setSource('draft')">{{ __('edit_draft') }}</button>
                    <button type="button" class="btn"
                        :class="previewSource === 'published' ? 'btn-secondary' : 'btn-outline-secondary'"
                        @click="setSource('published')">{{ __('edit_published') }}</button>
                </div>
                <button v-if="previewSource === 'draft'" class="btn btn-sm btn-outline-primary"
                    @click="saveDraft" :disabled="saving || publishing">
                    <b-spinner small v-if="saving"></b-spinner>
                    <Save :size="15" v-else />
                    {{ __('save_draft') }}
                </button>
                <!-- Publish: draft mode promotes the draft; published mode pushes the live edits. -->
                <button class="btn btn-sm btn-primary" @click="publish" :disabled="saving || publishing"
                    v-if="$can('category_builder_publish')">
                    <b-spinner small v-if="publishing"></b-spinner>
                    <Rocket :size="15" v-else />
                    {{ previewSource === 'published' ? __('publish_changes') : __('publish') }}
                </button>
            </div>
        </div>

        <!-- Loading skeleton in the same 3-column shape so the layout doesn't jump. -->
        <div v-if="loading" class="hb-grid hb-skel">
            <div class="hb-col hb-col-list">
                <div class="skel skel-line" style="width:55%;height:.9rem;margin-bottom:1rem"></div>
                <div v-for="n in 6" :key="'cbskl-' + n" class="hb-skel-row">
                    <div class="skel hb-skel-grip"></div>
                    <div class="skel skel-line mb-0" style="flex:1"></div>
                    <div class="skel hb-skel-dot"></div>
                </div>
                <div class="skel hb-skel-add"></div>
            </div>
            <div class="hb-col hb-col-preview">
                <div class="skel hb-skel-preview"></div>
            </div>
            <div class="hb-col hb-col-config">
                <div class="hb-skel-config">
                    <div class="skel skel-line" style="width:50%;height:.95rem;margin-bottom:1.1rem"></div>
                    <div v-for="n in 4" :key="'cbskc-' + n" class="hb-skel-field">
                        <div class="skel skel-line" style="width:35%;margin-bottom:.5rem"></div>
                        <div class="skel hb-skel-input"></div>
                    </div>
                </div>
            </div>
        </div>

        <div v-else class="hb-grid">
            <!-- ===== Col 1: layout settings row + sections ===== -->
            <div class="hb-col hb-col-list">
                <div class="hb-subhead">
                    <div class="alert py-2 px-3 mb-2 small d-flex align-items-center gap-2"
                        :class="previewSource === 'published' ? 'alert-info' : 'alert-secondary'">
                        <component :is="previewSource === 'published' ? 'Rocket' : 'Pen'" :size="14" />
                        {{ previewSource === 'published' ? __('editing_published_layout') : __('editing_draft_layout') }}
                    </div>
                </div>

                <!-- Layout settings — selectable; its form opens in the right panel. -->
                <div class="hb-sec-row hb-header-row" :class="{ active: selectedIsSettings }" @click="selectSettings">
                    <span class="hb-sec-row-icon"><Settings :size="15" /></span>
                    <span class="hb-sec-row-title">{{ __('layout_settings') }}</span>
                </div>

                <div class="d-flex align-items-center justify-content-between my-2">
                    <h6 class="mb-0 fw-bold">{{ __('sections') }}</h6>
                    <button type="button" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1"
                        @click="addSectionOpen = true">
                        <Plus :size="15" /> {{ __('add') }}
                    </button>
                </div>

                <div class="hb-sections">
                    <draggable v-model="draftConfig.sections" item-key="id" handle=".hb-row-grip"
                        :animation="180" ghost-class="hb-drag-ghost">
                        <template #item="{ element: section, index }">
                            <div class="hb-sec-row" :class="{ active: section.id === selectedSectionId, inactive: !section.active }"
                                @click="selectSection(section.id)">
                                <span class="hb-row-grip" :title="__('drag_to_reorder')"><GripVertical :size="15" /></span>
                                <span class="hb-sec-row-icon"><component :is="iconFor(section.type)" :size="15" /></span>
                                <span class="hb-sec-row-title">{{ __(section.type) }} <small class="text-muted">#{{ index + 1 }}</small></span>
                                <div class="form-check form-switch m-0 ms-auto" @click.stop
                                    v-b-tooltip.hover :title="section.active ? __('active') : __('inactive')">
                                    <input type="checkbox" class="form-check-input" v-model="section.active">
                                </div>
                                <div class="dropdown hb-row-menu" @click.stop>
                                    <button type="button" class="btn btn-xs p-1 text-muted" data-bs-toggle="dropdown"
                                        data-bs-container="body" aria-expanded="false" :title="__('actions')">
                                        <MoreVertical :size="15" />
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end">
                                        <li><a class="dropdown-item d-flex align-items-center gap-2" href="#"
                                            @click.prevent="cloneSection(index)"><Copy :size="14" /> {{ __('clone') }}</a></li>
                                        <li><a class="dropdown-item d-flex align-items-center gap-2 text-danger" href="#"
                                            @click.prevent="removeSection(index)"><Trash2 :size="14" /> {{ __('delete') }}</a></li>
                                    </ul>
                                </div>
                            </div>
                        </template>
                    </draggable>

                    <p v-if="!draftConfig.sections.length" class="text-muted text-center py-3">
                        {{ __('no_sections_yet') }}
                    </p>
                </div>
            </div>

            <!-- ===== Col 2: live preview ===== -->
            <div class="hb-col hb-col-preview">
                <div class="hb-preview-sticky">
                    <LivePreview :config="draftConfig" :languages="languages" :active-lang="activeLang"
                        :default-lang="defaultLang" :all-products="allProducts" :all-categories="allCategories"
                        :all-brands="allBrands"
                        :platform="previewPlatform" @update:platform="previewPlatform = $event"
                        variant="page" :page-title="__('categories')"
                        :header-color="draftConfig.background_color" :title-color="draftConfig.text_color"
                        :header-image="draftConfig.background_theme === 'image' ? draftConfig.background_image_url : null"
                        :selected-section-id="selectedSectionId"
                        @edit-section="selectSection" />
                </div>
            </div>

            <!-- ===== Col 3: config panel (layout settings OR selected section) ===== -->
            <div class="hb-col hb-col-config">
                <div class="hb-config-panel">
                    <template v-if="selectedIsSettings">
                        <div class="hb-config-head">
                            <Settings :size="16" />
                            <strong class="text-truncate">{{ __('layout_settings') }}</strong>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small text-muted mb-1">{{ __('name') }}</label>
                            <input type="text" class="form-control form-control-sm" v-model="name"
                                :placeholder="__('enter_layout_name')">
                        </div>

                        <!-- The default serves everyone without a layout of their own, so it
                             has no channel or zones to choose — say so instead of hiding why. -->
                        <div v-if="isDefault" class="alert alert-info small py-2 px-3 mb-3">
                            {{ __('default_category_layout_hint') }}
                        </div>
                        <template v-else>
                            <div class="row g-2 mb-3 align-items-start">
                                <div class="col-md-5">
                                    <label class="form-label small text-muted mb-1">{{ __('channel') }}</label>
                                    <AppSelect class="form-select form-select-sm" :model-value="channel"
                                        @update:model-value="setChannel"
                                        :options="channelOptions" :searchable="false" :allow-empty="false" teleport />
                                    <small class="text-muted">{{ __('category_layout_channel_hint') }}</small>
                                </div>
                                <div class="col-md-7">
                                    <label class="form-label small text-muted mb-1">{{ __('zones') }}</label>
                                    <AppSelect class="form-select form-select-sm" multiple :model-value="zoneIds"
                                        @update:model-value="zoneIds = $event"
                                        :options="zoneOptions" :placeholder="__('select_zones')" teleport />
                                    <small class="text-muted">{{ __('category_layout_zones_hint') }}</small>
                                </div>
                            </div>
                        </template>

                        <!-- Header: stored in the tree like the sections, so it goes through
                             draft and publish with them. Background and text colour share one
                             row; the per-platform uploads take the full width below it. -->
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">{{ __('header_background') }}</label>
                                <div class="d-flex gap-2 align-items-center">
                                    <div class="btn-group btn-group-sm flex-shrink-0" role="group">
                                        <button type="button" class="btn"
                                            :class="draftConfig.background_theme === 'color' ? 'btn-primary' : 'btn-outline-primary'"
                                            @click="draftConfig.background_theme = 'color'">{{ __('color') }}</button>
                                        <button type="button" class="btn"
                                            :class="draftConfig.background_theme === 'image' ? 'btn-primary' : 'btn-outline-primary'"
                                            @click="draftConfig.background_theme = 'image'">{{ __('image') }}</button>
                                    </div>
                                    <ColorInput v-if="draftConfig.background_theme === 'color'" class="flex-grow-1" show-hex
                                        placeholder="#FFFFFF" :model-value="draftConfig.background_color"
                                        @update:model-value="draftConfig.background_color = $event" />
                                </div>
                                <small class="text-muted">{{ __('category_header_background_hint') }}</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1">{{ __('text_color') }}</label>
                                <ColorInput show-hex placeholder="#111111" :model-value="draftConfig.text_color"
                                    @update:model-value="draftConfig.text_color = $event" />
                                <small class="text-muted">{{ __('category_header_text_color_hint') }}</small>
                            </div>
                            <template v-if="draftConfig.background_theme === 'image'">
                                <div class="col-4">
                                    <HbImageUpload :label="__('app')" :model-value="draftConfig.background_image_url.app"
                                        @update:model-value="draftConfig.background_image_url.app = $event" />
                                </div>
                                <div class="col-4">
                                    <HbImageUpload :label="__('tablet')" :model-value="draftConfig.background_image_url.tablet"
                                        @update:model-value="draftConfig.background_image_url.tablet = $event" />
                                </div>
                                <div class="col-4">
                                    <HbImageUpload :label="__('web')" :model-value="draftConfig.background_image_url.web"
                                        @update:model-value="draftConfig.background_image_url.web = $event" />
                                </div>
                            </template>
                        </div>
                    </template>
                    <template v-else-if="selectedSection">
                        <div class="hb-config-head">
                            <span class="hb-sec-row-icon"><component :is="iconFor(selectedSection.type)" :size="16" /></span>
                            <strong class="text-truncate">{{ __(selectedSection.type) }}</strong>
                            <div class="hb-plat-toggles ms-auto" v-b-tooltip.hover :title="__('show_on_platforms')">
                                <button v-for="p in platformOptions" :key="p.value" type="button"
                                    class="hb-plat-btn" :class="{ on: platformOn(selectedSection, p.value) }"
                                    :disabled="platformOn(selectedSection, p.value) && onlyPlatformLeft(selectedSection)"
                                    @click="togglePlatform(selectedSection, p.value)">
                                    {{ p.text }}
                                </button>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                @click="onSaveTemplate(selectedSection)" v-b-tooltip.hover :title="__('save_as_template')">
                                <Bookmark :size="14" />
                            </button>
                        </div>
                        <SectionEditor panel :section="selectedSection" :index="selectedSectionIndex"
                            :languages="languages" :default-lang="defaultLang" :all-products="allProducts"
                            :all-categories="allCategories" :all-brands="allBrands" :all-pages="allPages"
                            @save-template="onSaveTemplate" />
                    </template>
                    <div v-else class="hb-config-empty text-muted text-center">
                        <MousePointerClick :size="30" class="mb-2 opacity-50" />
                        <div>{{ __('select_a_section_to_edit') }}</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Add Section modal: section types + templates -->
        <b-modal v-model="addSectionOpen" :title="__('add_section')" hide-footer centered size="lg">
            <p class="text-muted small mb-2">{{ __('add_section_hint') }}</p>
            <div class="row g-2">
                <div class="col-6 col-md-4" v-for="t in sectionTypes" :key="t.value">
                    <SectionTypeCard :type="t.value" :icon="t.icon" @pick="addSection" />
                </div>
            </div>
            <hr>
            <button type="button" class="btn btn-primary w-100 d-inline-flex align-items-center justify-content-center gap-1"
                @click="addSectionOpen = false; templatePickerOpen = true">
                <Sparkles :size="15" /> {{ __('use_template') }}
            </button>
        </b-modal>

        <TemplatePicker v-if="templatePickerOpen" :default-lang="defaultLang"
            @close="templatePickerOpen = false" @pick="onTemplatePick" />
    </div>
</template>

<script>
import axios from 'axios';
import draggable from 'vuedraggable';
import SectionEditor from '../HomeBuilder/components/SectionEditor.vue';
import LivePreview from '../HomeBuilder/components/preview/LivePreview.vue';
import TemplatePicker from '../HomeBuilder/components/TemplatePicker.vue';
import SectionTypeCard from '../HomeBuilder/components/SectionTypeCard.vue';
import ColorInput from '../HomeBuilder/components/ColorInput.vue';
import HbImageUpload from '../HomeBuilder/components/HbImageUpload.vue';
import {
    ArrowLeft, Settings, Save, Rocket, Copy, Sparkles, Pen,
    Images, LayoutGrid, Package, Tags, Grid3x3, Image as ImageIcon, Heading, PanelTop,
    GripVertical, Plus, Trash2, MousePointerClick, Bookmark, MoreVertical,
} from 'lucide-vue-next';
import {
    SECTION_TYPES, emptyConfig, newSection, normalizeConfig, cloneAndReidSection, pageOptions,
} from '../HomeBuilder/homeBuilderHelpers.js';
import UnsavedChanges from '../../mixins/UnsavedChanges.js';

/**
 * Category Builder editor: the Page Builder's 3-column shell (sections | preview |
 * config) over one tree of sections — no category tabs, no header background. What a
 * page has instead of a slug and title, a category layout has as a channel and a set of
 * zones; the default layout has neither, since it serves everyone else.
 */
export default {
    name: 'CategoryBuilderEditor',
    mixins: [UnsavedChanges],
    // Category layout images upload to their own folder (category_builder/), see HbImageUpload.
    provide: { hbUploadEndpoint: '/category_layouts/upload_image' },
    components: {
        draggable, SectionEditor, LivePreview, TemplatePicker, SectionTypeCard, ColorInput, HbImageUpload,
        ArrowLeft, Settings, Save, Rocket, Copy, Sparkles, Pen,
        Images, LayoutGrid, Package, Tags, Grid3x3, ImageIcon, Heading, PanelTop,
        GripVertical, Plus, Trash2, MousePointerClick, Bookmark, MoreVertical,
    },
    data() {
        return {
            layoutId: null,
            layout: null,
            name: '',
            channel: 'both',
            zoneIds: [],
            isDefault: false,
            status: 'draft',
            zones: [],
            languages: [],
            activeLang: null,
            defaultLang: null,
            draftConfig: emptyConfig(),
            allProducts: [],
            allCategories: [],
            allBrands: [],
            allPages: [],
            previewPlatform: 'app',
            previewSource: 'draft',     // draft | published
            sectionTypes: SECTION_TYPES,
            loading: true,
            saving: false,
            publishing: false,
            templatePickerOpen: false,
            selectedSectionId: null,
            selectedIsSettings: false,
            addSectionOpen: false,
            platformOptions: [
                { value: 'app', text: 'App' },
                { value: 'tablet', text: 'Tablet' },
                { value: 'web', text: 'Web' },
            ],
        };
    },
    computed: {
        selectedSectionIndex() {
            return this.draftConfig.sections.findIndex(s => s.id === this.selectedSectionId);
        },
        selectedSection() {
            return this.selectedSectionIndex >= 0 ? this.draftConfig.sections[this.selectedSectionIndex] : null;
        },
        hasPublished() {
            const j = this.layout && this.layout.published_json;
            return !!(j && Array.isArray(j.sections) && j.sections.length);
        },
        // Fixed option set — no search box needed.
        channelOptions() {
            return [
                { id: 'both', name: __('both_channels') },
                { id: 'quick', name: __('quick') },
                { id: 'ecommerce', name: __('ecommerce') },
            ];
        },
        // Only zones that serve the chosen channel; a 'both' zone serves either.
        zoneOptions() {
            return this.zones
                .filter(z => this.zoneServes(z, this.channel))
                .map(z => ({ id: z.id, name: z.name }));
        },
    },
    created() {
        this.layoutId = this.$route.params.id;
        if (!this.layoutId) {
            this.$router.replace('/category_builder');
            return;
        }
        this.init();
    },
    mounted() {
        // Collapse the admin sidebar while editing for more canvas width; restore on leave.
        const sb = document.getElementById('sidebar');
        this._sidebarWasActive = sb ? sb.classList.contains('active') : false;
        if (sb) sb.classList.remove('active');
        window.dispatchEvent(new Event('resize'));
    },
    beforeUnmount() {
        const sb = document.getElementById('sidebar');
        if (sb && this._sidebarWasActive) sb.classList.add('active');
        window.dispatchEvent(new Event('resize'));
    },
    methods: {
        // Tracked state for the UnsavedChanges guard.
        formState() {
            return {
                name: this.name, channel: this.channel, zoneIds: this.zoneIds,
                draftConfig: this.draftConfig,
            };
        },
        async init() {
            try {
                const [langRes, layoutRes, catRes, brandRes, prodRes, pagesRes, zoneRes] = await Promise.all([
                    axios.get(this.$apiUrl + '/active_languages'),
                    axios.get(this.$apiUrl + '/category_layouts/edit/' + this.layoutId),
                    axios.get(this.$apiUrl + '/categories', { params: { status: 1 } }),
                    axios.get(this.$apiUrl + '/products/brands/get').catch(() => ({ data: { data: [] } })),
                    // A layout can span many zones — every listed product is a candidate.
                    axios.get(this.$apiUrl + '/products', { params: { per_page: 1000, page: 1, is_draft: 0, listed_only: 1 } }),
                    axios.get(this.$apiUrl + '/page_layouts/options').catch(() => ({ data: { data: [] } })),
                    axios.get(this.$apiUrl + '/zones').catch(() => ({ data: { data: [] } })),
                ]);

                this.languages = langRes.data?.data || [];
                const def = this.languages.find(l => l.is_default) || this.languages[0];
                this.defaultLang = def ? def.id : null;
                this.activeLang = this.defaultLang;

                this.allCategories = (catRes.data?.data || []).map(c => ({
                    id: c.id,
                    name: c.name,
                    image_url: c.image_url || '',
                    parent_id: c.parent_id ? Number(c.parent_id) : 0,
                }));
                this.allProducts = (prodRes.data?.data?.products || []).map(p => ({
                    id: p.id, name: p.name, image_url: p.image_url || '',
                    category_id: p.category ? p.category.id : null,
                    sales_channel: (p.sales_channel || 'both').toString().toLowerCase(),
                    min_price: Number(p.min_price) || 0,
                    max_price: Number(p.max_price) || 0,
                    min_discounted: Number(p.min_discounted) || 0,
                }));
                this.allBrands = (brandRes.data?.data || []).map(b => ({
                    id: b.id, name: b.name, image_url: b.image_url || '',
                }));
                this.allPages = pageOptions(pagesRes.data?.data || []);
                this.zones = (zoneRes.data?.data || []).map(z => ({
                    id: Number(z.id),
                    name: z.name,
                    sales_channel: (z.sales_channel || 'both').toString().toLowerCase(),
                }));

                this.layout = layoutRes.data?.data;
                if (!this.layout) {
                    this.showError(__('category_layout_not_found'));
                    this.$router.replace('/category_builder');
                    return;
                }
                this.name = this.layout.name;
                this.channel = this.layout.channel || 'both';
                this.zoneIds = (this.layout.zone_ids || []).map(Number);
                this.isDefault = !!this.layout.is_default;
                this.status = this.layout.status;
                // Default to editing the published snapshot when one exists.
                this.previewSource = this.hasPublished ? 'published' : 'draft';
                this.loadSource(this.previewSource);
                this.selectSettings();
                this.captureFormBaseline();
            } catch (e) {
                this.showError(__('something_went_wrong'));
            } finally {
                this.loading = false;
            }
        },
        zoneServes(zone, channel) {
            return channel === 'both' || zone.sales_channel === 'both' || zone.sales_channel === channel;
        },
        // A narrower channel drops the zones that no longer serve it; the server would
        // refuse them anyway, and keeping them would only surface as a save error.
        setChannel(value) {
            this.channel = value;
            const allowed = new Set(this.zones.filter(z => this.zoneServes(z, value)).map(z => z.id));
            this.zoneIds = this.zoneIds.filter(id => allowed.has(Number(id)));
        },
        // Load a source (draft | published) into the editable working buffer.
        loadSource(source) {
            const j = source === 'published' ? this.layout.published_json : this.layout.draft_json;
            this.draftConfig = this.withHeader(normalizeConfig(j ? JSON.parse(JSON.stringify(j)) : emptyConfig()), j);
        },
        /* A layout saved before the header existed has none of its keys, and emptyConfig()
           carries the home screen's yellow. The Categories screen starts white with dark
           text instead — which is also what the API serves for a tree without a header. */
        withHeader(cfg, stored) {
            const has = stored && typeof stored === 'object' && 'background_theme' in stored;
            if (!has || !['color', 'image'].includes(cfg.background_theme)) cfg.background_theme = 'color';
            if (!has || !cfg.background_color) cfg.background_color = '#FFFFFF';
            if (!has || !cfg.text_color) cfg.text_color = '#111111';
            const img = cfg.background_image_url;
            cfg.background_image_url = { app: '', tablet: '', web: '', ...(img && typeof img === 'object' ? img : {}) };
            return cfg;
        },
        setSource(source) {
            if (this.previewSource === source) return;
            this.previewSource = source;
            this.loadSource(source);
            // The toggle alone must not read as an unsaved edit.
            this.captureFormBaseline();
        },
        iconFor(type) {
            const t = SECTION_TYPES.find(x => x.value === type);
            return t ? t.icon : 'LayoutGrid';
        },
        selectSection(id) {
            this.selectedSectionId = id;
            this.selectedIsSettings = false;
        },
        selectSettings() {
            this.selectedIsSettings = true;
            this.selectedSectionId = null;
        },
        addSection(type) {
            const s = newSection(type);
            this.draftConfig.sections.push(s);
            this.selectSection(s.id);
            this.addSectionOpen = false;
        },
        onTemplatePick(section) {
            this.draftConfig.sections.push(section);
            this.selectSection(section.id);
            this.templatePickerOpen = false;
            this.showMessage('success', __('template_added'));
        },
        onSaveTemplate(section) {
            this.$swal.fire({
                title: __('save_as_template'),
                input: 'text',
                inputLabel: __('template_name'),
                inputPlaceholder: __('enter_template_name'),
                showCancelButton: true,
                confirmButtonColor: window.adminThemeColor || '#435ebe',
                cancelButtonColor: '#d33',
                confirmButtonText: __('save'),
                cancelButtonText: __('cancel'),
                inputValidator: (val) => !val || !val.trim() ? __('required') : null,
            }).then((result) => {
                if (!result.isConfirmed) return;
                const sectionType = SECTION_TYPES.find(t => t.value === section.type) || {};
                const form = new FormData();
                form.append('name', result.value.trim());
                form.append('section_type', section.type);
                form.append('icon', sectionType.icon || '');
                form.append('section_json', JSON.stringify(section));
                axios.post(this.$apiUrl + '/home_layout_templates/save', form)
                    .then(() => { this.showMessage('success', __('template_saved')); })
                    .catch(err => { this.showError(err.response?.data?.message || __('something_went_wrong')); });
            });
        },
        platformOn(section, key) {
            return !section.platforms || section.platforms[key] !== false;
        },
        onlyPlatformLeft(section) {
            return this.platformOptions.filter(p => this.platformOn(section, p.value)).length === 1;
        },
        togglePlatform(section, key) {
            const next = { ...(section.platforms || {}) };
            next[key] = !this.platformOn(section, key);
            // A section on no platform at all is just a hidden section — keep one on.
            if (!next.app && !next.tablet && !next.web) return;
            section.platforms = next;
        },
        cloneSection(index) {
            const source = this.draftConfig.sections[index];
            if (!source) return;
            const copy = cloneAndReidSection(source);
            this.draftConfig.sections.splice(index + 1, 0, copy);
            this.selectSection(copy.id);
        },
        removeSection(index) {
            const removed = this.draftConfig.sections[index];
            if (!removed) return;
            this.$swal.fire({
                title: __('are_you_sure'), text: __('you_want_be_able_to_revert_this'),
                icon: 'warning', showCancelButton: true,
                confirmButtonText: __('yes_sure'), cancelButtonText: __('cancel'),
            }).then(r => {
                if (!r.value) return;
                // Re-find by id: the confirm is async, so the index may have moved.
                const i = this.draftConfig.sections.findIndex(x => x.id === removed.id);
                if (i < 0) return;
                this.draftConfig.sections.splice(i, 1);
                if (removed.id === this.selectedSectionId) this.selectedSectionId = null;
            });
        },
        // `source` decides which snapshot the working buffer is written into.
        buildPayload(source = this.previewSource) {
            const payload = {
                id: this.layoutId,
                name: this.name.trim() || this.layout.name,
            };
            // On/off is the list's switch alone. Sending it from here would write back the
            // value loaded with the page and undo a toggle made in the list meanwhile.
            // The server ignores channel and zones on the default; not sending them keeps
            // the request honest about what can change.
            if (!this.isDefault) {
                payload.channel = this.channel;
                payload.zone_ids = this.zoneIds.map(Number);
            }
            const c = this.draftConfig;
            payload[source === 'published' ? 'published_json' : 'draft_json'] = {
                sections: c.sections,
                background_theme: c.background_theme,
                background_color: c.background_color,
                background_image_url: c.background_image_url,
                text_color: c.text_color,
            };
            return payload;
        },
        afterSave(data) {
            if (!data) return;
            this.status = data.status;
            this.layout = { ...this.layout, ...data };
        },
        saveDraft() {
            this.saving = true;
            axios.post(this.$apiUrl + '/category_layouts/save', this.buildPayload())
                .then(res => {
                    if (res.data?.status === 0) {
                        this.showError(res.data?.message || __('something_went_wrong'));
                        return;
                    }
                    this.afterSave(res.data?.data);
                    this.captureFormBaseline();
                    this.showMessage('success', __('category_layout_saved_successfully'));
                })
                .catch(err => { this.showError(err.response?.data?.message || __('something_went_wrong')); })
                .finally(() => { this.saving = false; });
        },
        publish() {
            const live = this.previewSource === 'published';
            this.$swal.fire({
                title: live ? __('publish_changes') : __('publish_category_layout'),
                text: live ? __('publish_changes_confirm') : __('publish_category_layout_confirm'),
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: live ? __('publish_changes') : __('publish'),
                cancelButtonText: __('cancel'),
            }).then(result => {
                if (!result.isConfirmed) return;
                this.publishing = true;
                const source = live ? 'published' : 'draft';
                axios.post(this.$apiUrl + '/category_layouts/save', this.buildPayload(source))
                    .then(res => {
                        if (res.data?.status === 0) throw new Error(res.data?.message);
                        const form = new FormData();
                        form.append('id', this.layoutId);
                        form.append('from', source);
                        return axios.post(this.$apiUrl + '/category_layouts/publish', form);
                    })
                    .then(res => {
                        if (res.data?.status === 0) throw new Error(res.data?.message);
                        this.afterSave(res.data?.data);
                        this.previewSource = 'published';
                        this.captureFormBaseline();
                        this.showMessage('success', __('category_layout_published_successfully'));
                    })
                    .catch(err => {
                        this.showError(err.response?.data?.message || err.message || __('something_went_wrong'));
                    })
                    .finally(() => { this.publishing = false; });
            });
        },
    },
};
</script>

<style scoped src="../HomeBuilder/editorShell.css"></style>
