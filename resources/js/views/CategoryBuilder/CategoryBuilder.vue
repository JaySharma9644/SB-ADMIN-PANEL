<template>
    <div class="list-page">
        <div class="page-head">
            <h3 class="page-head-title">{{ __('manage_category_builder') }}</h3>
            <button class="btn btn-primary list-add-btn d-inline-flex align-items-center gap-2 text-nowrap"
                @click="openCreate" v-if="$can('category_builder_create')">
                <Plus :size="16" /><span>{{ __('new_category_layout') }}</span>
            </button>
        </div>

        <div class="list-surface">
            <div class="list-toolbar">
                <div class="list-search">
                    <Search class="list-search-icon" />
                    <input type="search" v-model="filter" class="form-control" :placeholder="__('search')">
                </div>
                <button class="list-icon-btn" v-b-tooltip.hover :title="__('refresh')" @click="loadLayouts">
                    <RefreshCw :class="{ 'is-spinning': isLoading }" />
                </button>
            </div>

            <MazerDatatable responsive :items="layouts" :fields="fields" :filter="filter"
                :filter-included-fields="['name']" :busy="isLoading"
                stacked="md" show-empty small :empty-text="__('no_records_found')">

                <template #cell(name)="row">
                    <span>{{ row.item.name }}</span>
                    <span v-if="row.item.is_default" class="badge bg-primary-subtle text-primary ms-2">{{ __('default') }}</span>
                </template>
                <template #cell(channel)="row">
                    <span>{{ channelLabel(row.item.channel) }}</span>
                </template>
                <template #cell(zones)="row">
                    <span v-if="row.item.is_default" class="text-muted small">{{ __('every_zone_without_its_own_layout') }}</span>
                    <span v-else-if="!(row.item.zones || []).length" class="text-warning small">{{ __('no_zones_selected') }}</span>
                    <div v-else class="d-flex flex-wrap gap-1">
                        <span v-for="z in row.item.zones" :key="z.id" class="badge bg-light text-dark border">{{ z.name }}</span>
                    </div>
                </template>
                <template #cell(status)="row">
                    <span class="status-pill" :class="row.item.status === 'published' ? 'is-active' : 'is-warning'">
                        {{ row.item.status === 'published' ? __('published') : __('draft') }}
                    </span>
                </template>
                <template #cell(published_at)="row">
                    <span>{{ formatLocal(row.item.published_at) || '-' }}</span>
                </template>
                <template #cell(active)="row">
                    <div class="form-check form-switch mb-0 d-flex justify-content-center">
                        <input class="form-check-input" type="checkbox" role="switch"
                            :checked="row.item.is_active"
                            :disabled="row.item.is_default || row.item.status !== 'published' || !$can('category_builder_update')"
                            :title="activeHint(row.item)"
                            @change="toggleActive(row.item, $event.target.checked)">
                    </div>
                </template>
                <template #cell(actions)="row">
                    <div class="list-actions">
                        <router-link :to="`/category_builder/edit/${row.item.id}`" class="list-action-btn is-edit"
                            v-if="$can('category_builder_update')" v-b-tooltip.hover :title="__('edit')">
                            <Pencil :size="15" />
                        </router-link>
                        <button class="list-action-btn is-edit" @click="cloneLayout(row.item)"
                            v-if="$can('category_builder_create')" v-b-tooltip.hover :title="__('clone')">
                            <Copy :size="15" />
                        </button>
                        <button class="list-action-btn is-delete" @click="confirmDelete(row.item)"
                            v-if="!row.item.is_default && $can('category_builder_delete')" v-b-tooltip.hover :title="__('delete')">
                            <Trash2 :size="15" />
                        </button>
                    </div>
                </template>
            </MazerDatatable>
        </div>

        <!-- New layout: a name is enough to start; channel and zones are set in the editor. -->
        <b-modal v-model="create.show" :title="__('new_category_layout')" centered :no-footer="true">
            <div class="form-group mb-3">
                <label class="form-label">{{ __('name') }}</label>
                <input type="text" class="form-control" v-model="create.name" :placeholder="__('enter_layout_name')"
                    @keyup.enter="doCreate">
            </div>
            <div class="d-flex justify-content-end gap-2">
                <button class="btn btn-outline-secondary" @click="create.show = false">{{ __('cancel') }}</button>
                <button class="btn btn-primary" :disabled="!create.name.trim() || create.saving" @click="doCreate">
                    <b-spinner small v-if="create.saving"></b-spinner>
                    {{ __('save') }}
                </button>
            </div>
        </b-modal>
    </div>
</template>

<script>
import axios from 'axios';
import { Plus, Search, RefreshCw, Pencil, Trash2, Copy } from 'lucide-vue-next';

export default {
    name: 'CategoryBuilder',
    components: { Plus, Search, RefreshCw, Pencil, Trash2, Copy },
    data() {
        return {
            layouts: [],
            isLoading: false,
            filter: '',
            create: { show: false, name: '', saving: false },
            fields: [
                { key: 'name', label: __('name'), sortable: false },
                { key: 'channel', label: __('channel'), sortable: false },
                { key: 'zones', label: __('zones'), sortable: false },
                { key: 'status', label: __('status'), class: 'text-center', sortable: false },
                { key: 'published_at', label: __('published_at'), class: 'text-center', sortable: false },
                { key: 'active', label: __('active'), class: 'text-center', sortable: false },
                { key: 'actions', label: __('actions'), class: 'text-center', sortable: false },
            ],
        };
    },
    created() {
        this.loadLayouts();
    },
    methods: {
        formatLocal(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            return isNaN(d.getTime()) ? '' : d.toLocaleString();
        },
        channelLabel(channel) {
            if (channel === 'quick') return __('quick');
            if (channel === 'ecommerce') return __('ecommerce');
            return __('both_channels');
        },
        activeHint(layout) {
            if (layout.is_default) return __('default_category_layout_cannot_be_deactivated');
            if (layout.status !== 'published') return __('only_published_layout_can_be_activated');
            return '';
        },
        loadLayouts() {
            this.isLoading = true;
            axios.get(this.$apiUrl + '/category_layouts')
                .then(res => { this.layouts = res.data?.data || []; })
                .catch(() => { this.layouts = []; })
                .finally(() => { this.isLoading = false; });
        },
        openCreate() {
            this.create = { show: true, name: '', saving: false };
        },
        doCreate() {
            const name = this.create.name.trim();
            if (!name || this.create.saving) return;
            this.create.saving = true;
            axios.post(this.$apiUrl + '/category_layouts/save', { name })
                .then(res => {
                    if (res.data?.status === 0) {
                        this.showError(res.data?.message || __('something_went_wrong'));
                        return;
                    }
                    this.create.show = false;
                    const id = res.data?.data?.id;
                    if (id) this.$router.push(`/category_builder/edit/${id}`);
                    else this.loadLayouts();
                })
                .catch(err => { this.showError(err.response?.data?.message || __('something_went_wrong')); })
                .finally(() => { this.create.saving = false; });
        },
        cloneLayout(layout) {
            const form = new FormData();
            form.append('id', layout.id);
            axios.post(this.$apiUrl + '/category_layouts/clone', form)
                .then(res => {
                    if (res.data?.status === 0) {
                        this.showError(res.data?.message || __('something_went_wrong'));
                        return;
                    }
                    this.showMessage('success', __('category_layout_cloned_successfully'));
                    const id = res.data?.data?.id;
                    if (id) this.$router.push(`/category_builder/edit/${id}`);
                    else this.loadLayouts();
                })
                .catch(err => { this.showError(err.response?.data?.message || __('something_went_wrong')); });
        },
        toggleActive(layout, checked) {
            const form = new FormData();
            form.append('id', layout.id);
            form.append('is_active', checked ? 1 : 0);
            axios.post(this.$apiUrl + '/category_layouts/toggle_active', form)
                .then(res => {
                    if (res.data?.status === 0) {
                        this.showError(res.data.message || __('something_went_wrong'));
                        layout.is_active = !checked; // revert UI
                        return;
                    }
                    layout.is_active = checked;
                    this.showMessage('success', res.data?.message || __('category_layout_status_updated'));
                })
                .catch(err => {
                    layout.is_active = !checked; // revert UI
                    this.showError(err.response?.data?.message || __('something_went_wrong'));
                });
        },
        confirmDelete(layout) {
            this.$swal.fire({
                title: __('are_you_sure'),
                text: __('this_category_layout_will_be_deleted'),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('yes_delete'),
                cancelButtonText: __('cancel'),
            }).then(result => {
                if (!result.isConfirmed) return;
                const form = new FormData();
                form.append('id', layout.id);
                axios.post(this.$apiUrl + '/category_layouts/delete', form)
                    .then(res => {
                        if (res.data?.status === 0) {
                            this.showError(res.data.message || __('something_went_wrong'));
                            return;
                        }
                        this.showMessage('success', res.data?.message || __('category_layout_deleted_successfully'));
                        this.loadLayouts();
                    })
                    .catch(err => { this.showError(err.response?.data?.message || __('something_went_wrong')); });
            });
        },
    },
};
</script>
