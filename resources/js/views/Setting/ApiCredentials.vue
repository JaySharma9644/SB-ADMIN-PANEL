<template>
    <div>
        <div class="page-heading">
            <div class="page-head">
                <h3 class="page-head-title">{{ __('third_party_api_credentials') }}</h3>
                <router-link to="/settings"
                    class="btn btn-outline-secondary ms-auto d-inline-flex align-items-center gap-1">
                    <ArrowLeft :size="16" /> {{ __('back') }}
                </router-link>
            </div>

            <section class="section">
                <div class="card">
                    <div class="card-body">
                        <b-tabs v-model="activeTab" content-class="pt-3 api-cred-content" nav-class="api-cred-tabs">
                            <b-tab>
                                <template #title><MapPin :size="15" class="me-1" />{{ __('maps') }}</template>
                                <form @submit.prevent="saveThirdPartyApiSetting">
                                    <p class="text-muted small">{{ __('maps_hint') }}</p>

                                    <!-- Provider as two cards: what each costs and needs, at a glance. -->
                                    <div class="row g-3 mb-3">
                                        <div class="col-md-6" v-for="mp in mapProviders" :key="mp.id">
                                            <label class="map-provider-card" :class="{ 'is-selected': store_settings.map_provider === mp.id }">
                                                <input type="radio" class="form-check-input mt-0" name="map_provider" :value="mp.id"
                                                    v-model="store_settings.map_provider" :disabled="shouldHideThirdPartyValues">
                                                <span class="map-provider-logo"><img :src="$baseUrl + '/images/map-providers/' + mp.id + '.svg'" :alt="mp.name"></span>
                                                <span class="flex-grow-1 min-w-0">
                                                    <span class="d-flex align-items-center gap-2 fw-semibold">
                                                        {{ mp.name }}
                                                        <span class="badge" :class="mp.id === 'osm' ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning'">{{ mp.badge }}</span>
                                                    </span>
                                                    <span class="d-block small text-muted">{{ mp.desc }}</span>
                                                </span>
                                            </label>
                                        </div>
                                    </div>

                                    <template v-if="store_settings.map_provider === 'google'">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                            <span class="small text-muted">{{ __('google_two_keys_hint') }}</span>
                                            <a href="https://console.cloud.google.com/google/maps-apis/credentials" target="_blank" rel="noopener" class="small text-primary">
                                                {{ __('ai_get_api_key') }}
                                            </a>
                                        </div>

                                        <div class="row">
                                            <div class="form-group col-md-6" v-for="k in googleKeys" :key="k.field">
                                                <label :for="k.field">{{ k.label }} <i class="text-danger">*</i></label>
                                                <div class="input-group">
                                                    <input :type="shownKeys[k.field] ? 'text' : 'password'" class="form-control" :id="k.field" autocomplete="off"
                                                        :value="shouldHideThirdPartyValues ? '' : store_settings[k.field]"
                                                        @input="!shouldHideThirdPartyValues && setMapKey(k.field, $event.target.value)"
                                                        :placeholder="shouldHideThirdPartyValues ? __('demo_mode') : 'AIza...'"
                                                        :readonly="shouldHideThirdPartyValues">
                                                    <button type="button" class="btn btn-outline-secondary mb-0" @click="shownKeys[k.field] = !shownKeys[k.field]"
                                                        :aria-label="shownKeys[k.field] ? __('hide') : __('show')">
                                                        <EyeOff v-if="shownKeys[k.field]" :size="15" /><Eye v-else :size="15" />
                                                    </button>
                                                </div>
                                                <div class="map-key-help small mt-2">
                                                    <div class="text-muted mb-1">{{ __('google_enable_apis') }}</div>
                                                    <span v-for="api in k.apis" :key="api" class="badge bg-light text-dark border me-1 mb-1">{{ api }}</span>
                                                    <div class="text-muted mt-1">
                                                        <strong>{{ __('google_restriction') }}:</strong> {{ k.restriction }}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                            <button type="button" class="btn btn-sm btn-outline-primary"
                                                :disabled="mapTest.loading || shouldHideThirdPartyValues || !store_settings.google_place_api_key" @click="testMapKey">
                                                <b-spinner v-if="mapTest.loading" small></b-spinner>
                                                <PlugZap v-else :size="15" /> {{ __('test_place_api_key') }}
                                            </button>
                                            <template v-if="mapTest.result">
                                                <span v-for="(r, api) in mapTest.result" :key="api" class="small" :class="r.ok ? 'text-success' : 'text-danger'">
                                                    {{ api === 'places' ? 'Places' : 'Geocoding' }}: {{ r.ok ? __('ai_connection_ok') : r.message }}
                                                </span>
                                            </template>
                                        </div>
                                    </template>
                                    <div v-else class="alert alert-light border small py-2">{{ __('osm_no_key_needed') }}</div>

                                    <div class="d-flex justify-content-end" v-if="canSave">
                                        <b-button type="submit" variant="primary" :disabled="isLoading || shouldHideThirdPartyValues">
                                            {{ __('update') }} <b-spinner v-if="isLoading" small></b-spinner>
                                        </b-button>
                                    </div>
                                </form>
                            </b-tab>

                            <b-tab lazy>
                                <template #title><Sparkles :size="15" class="me-1" />{{ __('ai_providers') }}</template>
                                <AiProvidersTab :readonly="shouldHideThirdPartyValues" :can-edit="canSave" />
                            </b-tab>

                            <b-tab>
                                <template #title><BarChart3 :size="15" class="me-1" />{{ __('microsoft_clarity') }}</template>
                                <form @submit.prevent="saveThirdPartyApiSetting">
                                    <p class="text-muted small">{{ __('microsoft_clarity_hint') }}</p>
                                    <!-- One Clarity project per surface — they are tracked separately. -->
                                    <div class="row" v-for="s in claritySurfaces" :key="s.key">
                                        <div class="form-group col-md-6">
                                            <label :for="'clarity_project_id_' + s.key">{{ s.label }}</label>
                                            <input type="text" class="form-control" :id="'clarity_project_id_' + s.key"
                                                :value="shouldHideThirdPartyValues ? '' : store_settings['clarity_project_id_' + s.key]"
                                                @input="!shouldHideThirdPartyValues && (store_settings['clarity_project_id_' + s.key] = $event.target.value)"
                                                :placeholder="shouldHideThirdPartyValues ? __('demo_mode') : 'abcd1234xy'"
                                                :readonly="shouldHideThirdPartyValues">
                                        </div>
                                        <div class="form-group col-md-6">
                                            <label class="d-block">{{ __('status') }}</label>
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox"
                                                    :id="'clarity_status_' + s.key"
                                                    :checked="store_settings['clarity_status_' + s.key] == 1"
                                                    @change="store_settings['clarity_status_' + s.key] = $event.target.checked ? 1 : 0"
                                                    :disabled="shouldHideThirdPartyValues">
                                                <label class="form-check-label" :for="'clarity_status_' + s.key">
                                                    {{ store_settings['clarity_status_' + s.key] == 1 ? __('enabled') : __('disabled') }}
                                                </label>
                                            </div>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block mb-3">{{ __('clarity_project_id_hint') }}</small>
                                    <div class="d-flex justify-content-end" v-if="canSave">
                                        <b-button type="submit" variant="primary" :disabled="isLoading || shouldHideThirdPartyValues">
                                            {{ __('update') }} <b-spinner v-if="isLoading" small></b-spinner>
                                        </b-button>
                                    </div>
                                </form>
                            </b-tab>
                        </b-tabs>
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>
<script>
import Auth from '../../Auth.js';
import axios from "axios";
import CryptoJS from "crypto-js";
import { ArrowLeft, MapPin, Sparkles, BarChart3, Eye, EyeOff, PlugZap } from 'lucide-vue-next';
import StoreSettingsPage from '../../mixins/StoreSettingsPage.js';
import AiProvidersTab from './AiProvidersTab.vue';

const TABS = ['maps', 'ai', 'clarity'];

export default {
    name: 'ApiCredentials',
    mixins: [StoreSettingsPage],
    components: { ArrowLeft, MapPin, Sparkles, BarChart3, Eye, EyeOff, PlugZap, AiProvidersTab },
    data() {
        return {
            login_user: Auth.user,
            // ?tab=ai opens a tab directly (e.g. from an "AI is not set up" message).
            activeTab: Math.max(0, TABS.indexOf(this.$route?.query?.tab)),
            store_settings: {
                google_place_api_key: '',
                google_map_api_key: '',
                apiKey: '',
                googleMapApiKey: '',
                map_provider: 'osm',
                clarity_project_id_panel: '', clarity_status_panel: 0,
                clarity_project_id_delivery_boy: '', clarity_status_delivery_boy: 0,
                clarity_project_id_web: '', clarity_status_web: 0,
                clarity_project_id_customer: '', clarity_status_customer: 0,
            },
            // Each key has its own eye button, so revealing one never shows the other.
            shownKeys: { google_map_api_key: false, google_place_api_key: false },
            mapTest: { loading: false, result: null },
        };
    },
    computed: {
        // The browser key draws maps; the server key searches addresses. Each needs only
        // its own APIs and its own restriction.
        googleKeys() {
            return [
                { field: 'google_map_api_key', label: __('map_api_key'), apis: ['Maps JavaScript API'], restriction: __('google_map_key_restriction') },
                { field: 'google_place_api_key', label: __('place_api_key'), apis: ['Places API (New)', 'Routes API', 'Geocoding API'], restriction: __('google_place_key_restriction') },
            ];
        },
        mapProviders() {
            return [
                { id: 'osm', name: 'OpenStreetMap', badge: __('free'), desc: __('osm_provider_desc') },
                { id: 'google', name: 'Google Maps', badge: __('paid'), desc: __('google_maps_provider_desc') },
            ];
        },
        claritySurfaces() {
            return [
                // The panel is one SPA for admin + delivery boy, so a single project.
                { key: 'panel', label: __('admin_and_delivery_boy_panel') },
                { key: 'web', label: __('website') },
                { key: 'delivery_boy', label: __('delivery_boy_app') },
                { key: 'customer', label: __('customer_app') },
            ];
        },
        // Hide third party credential values in demo mode, except for auth user id 1
        shouldHideThirdPartyValues() {
            return this.$isDemo == 1 && (!this.login_user || this.login_user.id !== 1);
        },
        canSave() {
            return this.$can('manage_api_credentials') && (this.$isDemo != 1 || (this.login_user && this.login_user.id === 1));
        },
    },
    watch: {
        // The panel keeps a plain copy of each Google key alongside the encrypted one.
        'store_settings.google_place_api_key'(newValue) {
            this.store_settings.apiKey = newValue;
        },
        'store_settings.google_map_api_key'(newValue) {
            this.store_settings.googleMapApiKey = newValue;
        },
    },

    created() {
        this.loadStoreSettings().then(() => this.decryptGoogleKeys());
    },
    methods: {
        /**
         * The two Google keys are stored AES-encrypted, so decrypt them for display.
         * Wrapped per key — decrypt() throws on a value that was never encrypted.
         */
        decryptGoogleKeys() {
            const secretKey = 'ewgrrtoecaemr';
            ['google_place_api_key', 'google_map_api_key'].forEach(field => {
                const value = this.store_settings[field];
                if (!value) return;
                try {
                    const plain = CryptoJS.AES.decrypt(value, secretKey).toString(CryptoJS.enc.Utf8);
                    if (plain) this.store_settings[field] = plain;
                } catch (e) {
                    console.warn(field + ' decrypt failed:', e);
                }
            });
        },

        setMapKey(field, value) {
            this.store_settings[field] = value;
            if (field === 'google_place_api_key') this.mapTest.result = null;
        },
        testMapKey() {
            this.mapTest = { loading: true, result: null };
            axios.post(this.$apiUrl + '/store_settings/test_map_key', { key: this.store_settings.google_place_api_key })
                .then(r => {
                    if (r.data.status === 1) this.mapTest.result = r.data.data;
                    else this.showError(r.data.message || __('something_went_wrong'));
                })
                .catch(err => this.showError(err?.response?.data?.message || __('something_went_wrong')))
                .finally(() => { this.mapTest.loading = false; });
        },

        // Maps and Clarity share one endpoint; both tabs send their fields together.
        saveThirdPartyApiSetting() {
            const s = this.store_settings;
            // The server reads these plain copies; the watchers would only update them
            // after this save had already been sent.
            s.apiKey = s.google_place_api_key;
            s.googleMapApiKey = s.google_map_api_key;
            // Google with a missing key breaks address search everywhere, so stop here.
            if (s.map_provider === 'google' && (!String(s.google_place_api_key || '').trim() || !String(s.google_map_api_key || '').trim())) {
                this.activeTab = 0;
                this.showError(__('google_map_keys_required'));
                return;
            }
            this.isLoading = true;
            const formData = new FormData();
            const apiFields = ['google_place_api_key', 'google_map_api_key', 'apiKey', 'googleMapApiKey', 'map_provider',
                'clarity_project_id_panel', 'clarity_status_panel',
                'clarity_project_id_delivery_boy', 'clarity_status_delivery_boy',
                'clarity_project_id_web', 'clarity_status_web',
                'clarity_project_id_customer', 'clarity_status_customer'];

            apiFields.forEach(field => {
                if (this.store_settings[field] === undefined) return;
                let value = this.store_settings[field];
                // Only the two Google keys are stored encrypted.
                if ((field === 'google_place_api_key' || field === 'google_map_api_key') && value) {
                    value = CryptoJS.AES.encrypt(value, 'ewgrrtoecaemr').toString();
                }
                formData.append(field, value);
            });

            axios.post(this.$apiUrl + '/store_settings/save_third_party_api_setting', formData)
                .then(res => {
                    if (res.data.status === 1) {
                        this.showMessage('success', res.data.message);
                        return this.loadStoreSettings().then(() => this.decryptGoogleKeys());
                    } else {
                        this.showError(res.data.message);
                    }
                })
                .catch(error => {
                    this.showError(error?.response?.data?.message || error.message || __('something_went_wrong'));
                })
                .finally(() => { this.isLoading = false; });
        },
    },
};
</script>

<style scoped>
:deep(.api-cred-tabs .nav-link) { display: inline-flex; align-items: center; }
/* The global ".tab-content .form-group:first-child" pushes the first field of each row
   down 10px; on this page that put inputs below the switches beside them. */
:deep(.api-cred-content .row > .form-group) { margin-top: 0; }

.map-provider-card {
    display: flex; align-items: center; gap: .85rem; height: 100%; margin: 0; cursor: pointer;
    padding: .9rem 1rem; border: 1px solid var(--app-card-border); border-radius: .6rem;
    transition: border-color .15s, box-shadow .15s;
}
.map-provider-card:hover { border-color: var(--bs-primary); }
.map-provider-card.is-selected { border-color: var(--bs-primary); box-shadow: 0 0 0 2px rgba(var(--bs-primary-rgb), .15); }
/* Light tile in both themes so the logo colours hold. */
.map-provider-logo {
    flex: 0 0 40px; width: 40px; height: 40px; border-radius: .55rem; background: #fff;
    display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--app-card-border);
}
.map-provider-logo img { width: 24px; height: 24px; }
.map-key-help { padding: .55rem .75rem; border-radius: .5rem; background: var(--app-thead-bg); }
</style>
