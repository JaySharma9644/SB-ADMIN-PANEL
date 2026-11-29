<template>
    <div class="dropdown export-menu">
        <button type="button" class="list-icon-btn" data-bs-toggle="dropdown" aria-expanded="false"
            :disabled="disabled || !!working" v-b-tooltip.hover :title="__('export')" :aria-label="__('export')">
            <b-spinner v-if="working" small></b-spinner>
            <Download v-else />
        </button>
        <ul class="dropdown-menu dropdown-menu-end export-menu-list">
            <li v-for="opt in options" :key="opt.key">
                <a class="dropdown-item" href="#" @click.prevent="run(opt.key)">
                    <component :is="opt.icon" class="export-menu-icon" :class="opt.tone" />
                    {{ opt.label }}
                </a>
            </li>
        </ul>
    </div>
</template>

<script>
import { markRaw } from 'vue';
import { Download, FileSpreadsheet, FileText, FileType, Printer, Copy } from 'lucide-vue-next';
import { EXPORTERS } from '@/utils/tableExport';

/**
 * The Export button for a list: Excel, CSV, PDF, Print, Copy.
 *
 * `getSheet` is asked for the data only when a format is picked, so a list that has to
 * fetch every page from the server does so on demand. It answers
 * { title, headers: [...], rows: [[...], ...] }.
 */
export default {
    name: 'ExportMenu',
    components: { Download },
    props: {
        getSheet: { type: Function, required: true },
        disabled: { type: Boolean, default: false },
    },
    data() {
        return { working: '' };
    },
    computed: {
        options() {
            return [
                { key: 'excel', label: __('excel') || 'Excel', icon: markRaw(FileSpreadsheet), tone: 'text-success' },
                { key: 'csv', label: __('csv') || 'CSV', icon: markRaw(FileText), tone: 'text-primary' },
                { key: 'pdf', label: __('pdf') || 'PDF', icon: markRaw(FileType), tone: 'text-danger' },
                { key: 'print', label: __('print'), icon: markRaw(Printer), tone: 'text-secondary' },
                { key: 'copy', label: __('copy'), icon: markRaw(Copy), tone: 'text-secondary' },
            ];
        },
    },
    methods: {
        async run(format) {
            if (this.working) return;
            this.working = format;
            try {
                const sheet = await this.getSheet();
                if (!sheet || !sheet.rows || !sheet.rows.length) {
                    this.showMessage('warning', __('nothing_to_export'));
                    return;
                }
                await EXPORTERS[format](sheet);
                if (format === 'copy') {
                    this.showMessage('success', __('copied_rows_to_clipboard').replace(':count', sheet.rows.length));
                }
            } catch (e) {
                console.error('Export failed', e);
                this.showMessage('error', __('export_failed'));
            } finally {
                this.working = '';
            }
        },
    },
};
</script>

<style scoped>
.export-menu-list {
    min-width: 150px;
}

.export-menu-list .dropdown-item {
    display: flex;
    align-items: center;
    gap: .55rem;
    font-size: .85rem;
}

/* Theme colour, not Bootstrap's default blue, on hover, keyboard focus and click. */
.export-menu-list .dropdown-item:hover,
.export-menu-list .dropdown-item:focus,
.export-menu-list .dropdown-item:active,
.export-menu-list .dropdown-item.active {
    background-color: var(--app-hover);
    color: var(--bs-primary);
}

.export-menu-list .dropdown-item:hover .export-menu-icon,
.export-menu-list .dropdown-item:focus .export-menu-icon,
.export-menu-list .dropdown-item:active .export-menu-icon {
    color: var(--bs-primary) !important;
}

.export-menu-icon {
    width: 15px;
    height: 15px;
    display: inline-block !important;
}
</style>
