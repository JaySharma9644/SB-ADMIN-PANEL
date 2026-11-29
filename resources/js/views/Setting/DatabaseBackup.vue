<template>
    <div class="list-page">
        <div class="page-head">
            <div>
                <h3 class="page-head-title">{{ __('database_backup') }}</h3>
                <div class="text-muted small">{{ __('database_backup_desc') }}</div>
            </div>
            <div class="ms-auto d-flex gap-2">
                <button class="btn btn-primary d-inline-flex align-items-center gap-1" :disabled="creating" @click="create">
                    <b-spinner v-if="creating" small /><DatabaseBackup v-else :size="16" />
                    {{ creating ? __('creating_backup') : __('create_backup') }}
                </button>
                <router-link to="/settings" class="btn btn-outline-secondary d-inline-flex align-items-center gap-1">
                    <ArrowLeft :size="16" /> {{ __('back') }}
                </router-link>
            </div>
        </div>

        <div class="db-note">
            <ShieldAlert :size="18" class="flex-shrink-0" />
            <div>
                <strong>{{ __('backup_security_title') }}</strong>
                <div>{{ __('backup_security_note') }}</div>
            </div>
        </div>

        <div class="list-surface">
            <div class="list-toolbar">
                <div class="list-toolbar-start">
                    <span class="fw-semibold">{{ __('backups') }}</span>
                    <span class="text-muted small ms-2" v-if="backups.length">
                        {{ backups.length }} · {{ formatSize(totalSize) }}
                    </span>
                </div>
                <button class="list-icon-btn ms-auto" v-b-tooltip.hover :title="__('refresh')" @click="load">
                    <RefreshCw :class="{ 'is-spinning': isLoading }" />
                </button>
            </div>

            <MazerDatatable :items="backups" :fields="fields" :busy="isLoading" :exportable="false"
                stacked="md" show-empty small :empty-text="__('no_backups_yet')">
                <template #cell(name)="row">
                    <div class="d-flex align-items-center gap-2 justify-content-start">
                        <FileArchive :size="16" class="text-muted flex-shrink-0" />
                        <span class="db-name">{{ row.item.name }}</span>
                        <span v-if="row.item.in_progress" class="badge bg-warning-subtle text-warning">{{ __('in_progress') }}</span>
                    </div>
                </template>
                <template #cell(size)="row">{{ formatSize(row.item.size) }}</template>
                <template #cell(created_at)="row">
                    <span class="text-nowrap">{{ $filters.formatDateTime(row.item.created_at) }}</span>
                </template>
                <template #cell(actions)="row">
                    <template v-if="!row.item.in_progress">
                        <button class="list-action-btn" v-b-tooltip.hover :title="__('download')"
                            :disabled="busy === row.item.name" @click="download(row.item)">
                            <b-spinner v-if="busy === row.item.name" small /><Download v-else :size="15" />
                        </button>
                        <button class="list-action-btn text-danger" v-b-tooltip.hover :title="__('delete')"
                            @click="remove(row.item)">
                            <Trash2 :size="15" />
                        </button>
                    </template>
                </template>
            </MazerDatatable>
        </div>
    </div>
</template>

<script>
import { ArrowLeft, RefreshCw, Download, Trash2, DatabaseBackup, FileArchive, ShieldAlert } from 'lucide-vue-next';

/**
 * Settings → Database Backup: backups made on request (never scheduled), kept in private
 * storage, downloadable and deletable by the super admin.
 */
export default {
    components: { ArrowLeft, RefreshCw, Download, Trash2, DatabaseBackup, FileArchive, ShieldAlert },
    data() {
        return {
            fields: [
                { key: 'name', label: __('file'), sortable: false, class: 'db-col-start' },
                { key: 'size', label: __('size'), sortable: false, class: 'text-center' },
                { key: 'created_at', label: __('created_at'), sortable: false, class: 'text-center' },
                { key: 'actions', label: __('actions'), sortable: false, class: 'text-center' },
            ],
            backups: [],
            isLoading: false,
            creating: false,
            busy: '',
        };
    },
    computed: {
        totalSize() {
            return this.backups.reduce((t, b) => t + (b.size || 0), 0);
        },
    },
    created() {
        this.load();
    },
    methods: {
        load() {
            this.isLoading = true;
            return axios.get(this.$apiUrl + '/database_backups')
                .then(r => {
                    if (r.data.status === 0) { this.showError(r.data.message); return; }
                    this.backups = r.data.data || [];
                })
                .catch(e => this.showError(e?.response?.data?.message || __('something_went_wrong')))
                .finally(() => { this.isLoading = false; });
        },
        create() {
            this.creating = true;
            // A big database can take minutes; the server keeps going even if this request
            // times out, and the list then shows the backup as in progress until it is done.
            axios.post(this.$apiUrl + '/database_backups/create', {}, { timeout: 0 })
                .then(r => {
                    if (r.data.status === 0) { this.showError(r.data.message); return; }
                    this.showMessage('success', r.data.message);
                })
                .catch(() => this.showMessage('warning', __('backup_still_running')))
                .finally(() => { this.creating = false; this.load(); });
        },
        download(item) {
            this.busy = item.name;
            axios.get(this.$apiUrl + '/database_backups/download', { params: { name: item.name }, responseType: 'blob', timeout: 0 })
                .then(async r => {
                    if ((r.data.type || '').includes('json')) {
                        const body = JSON.parse(await r.data.text());
                        this.showError(body.message);
                        return;
                    }
                    const url = URL.createObjectURL(r.data);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = item.name;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                })
                .catch(() => this.showError(__('something_went_wrong')))
                .finally(() => { this.busy = ''; });
        },
        remove(item) {
            this.$swal.fire({
                title: __('are_you_sure'),
                text: __('delete_backup_confirm').replace(':name', item.name),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('delete'),
                cancelButtonText: __('cancel'),
                confirmButtonColor: '#d33',
            }).then(result => {
                if (!result.value) return;
                axios.post(this.$apiUrl + '/database_backups/delete', { name: item.name })
                    .then(r => {
                        if (r.data.status === 0) { this.showError(r.data.message); return; }
                        this.showMessage('success', r.data.message);
                        this.load();
                    })
                    .catch(e => this.showError(e?.response?.data?.message || __('something_went_wrong')));
            });
        },
        formatSize(bytes) {
            const b = Number(bytes) || 0;
            if (b >= 1073741824) return (b / 1073741824).toFixed(2) + ' GB';
            if (b >= 1048576) return (b / 1048576).toFixed(1) + ' MB';
            if (b >= 1024) return (b / 1024).toFixed(1) + ' KB';
            return b + ' B';
        },
    },
};
</script>

<style>
.dataTable-table th.db-col-start,
.dataTable-table td.db-col-start {
    text-align: start !important;
}
</style>

<style scoped>
.db-note {
    display: flex;
    gap: .75rem;
    align-items: flex-start;
    padding: .85rem 1rem;
    margin-bottom: 1rem;
    border-radius: 12px;
    border: 1px solid rgba(245, 158, 11, .4);
    background: rgba(245, 158, 11, .07);
    color: #92400e;
    font-size: .85rem;
}

.db-name {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: .8rem;
    word-break: break-all;
}

.is-spinning {
    animation: dbSpin .8s linear infinite;
}

@keyframes dbSpin {
    to { transform: rotate(360deg); }
}
</style>
