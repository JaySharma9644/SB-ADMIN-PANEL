<template>
    <div class="page-heading">
        <div class="page-title">
            <div class="row align-items-center">
                <div class="col-12 d-flex align-items-center gap-2 justify-content-end flex-wrap">
                    <button class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1" @click="$router.back()">
                        <ArrowLeft :size="14" /> {{ __('back') }}
                    </button>
                </div>
            </div>
        </div>

        <div v-if="isLoading" class="text-center py-5"><b-spinner></b-spinner></div>

        <template v-else-if="user">
            <!-- Header -->
            <div class="card cust-header mb-3">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-start gap-3">
                        <div class="cust-avatar">
                            <img v-if="user.profile" :src="user.profile_url" :alt="user.name" />
                            <template v-else>{{ initials }}</template>
                        </div>
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <h4 class="mb-0 fw-bold">{{ user.name || '—' }}</h4>
                                <span class="status-pill" :class="user.status === 1 ? 'is-active' : 'is-inactive'">
                                    {{ user.status === 1 ? __('active') : __('inactive') }}
                                </span>
                            </div>
                            <!-- Contact details below the name -->
                            <div class="small mt-2 d-flex flex-wrap align-items-center gap-2">
                                <span v-if="user.mobile" class="d-inline-flex align-items-center gap-1"><Smartphone :size="14" /> {{ $filters.phone(user.country_code, user.mobile) }}
                                    <component :is="user.mobile_verified ? 'BadgeCheck' : 'BadgeAlert'" :size="15" class="vf-ic" :class="user.mobile_verified ? 'is-yes' : 'is-no'"
                                        v-b-tooltip.hover :title="user.mobile_verified ? __('verified') : __('not_verified')" /></span>
                                <span v-if="user.email" class="d-inline-flex align-items-center gap-1"><Mail :size="14" /> {{ $filters.emailMask(user.email) }}
                                    <component :is="user.email_verified ? 'BadgeCheck' : 'BadgeAlert'" :size="15" class="vf-ic" :class="user.email_verified ? 'is-yes' : 'is-no'"
                                        v-b-tooltip.hover :title="user.email_verified ? __('verified') : __('not_verified')" /></span>
                            </div>
                            <div class="small">{{ __('customer_since') }} {{ $filters.formatDateTime(user.created_at) }} · ID #{{ user.id }}</div>
                            <!-- Who the customer is: how they sign in, their language, referral, last seen. -->
                            <div class="cust-info mt-2">
                                <span v-if="user.login_type" class="info-chip">
                                    <img :src="$baseUrl + '/images/' + loginIcon + '.png'" class="info-login-ic" alt="" />
                                    <span class="info-k">{{ __('signed_in_with') }}</span> {{ __(user.login_type) }}
                                </span>
                                <span v-if="user.language" class="info-chip">
                                    <Languages :size="13" /><span class="info-k">{{ __('app_language') }}</span> {{ user.language }}
                                </span>
                                <span v-if="user.last_active_at" class="info-chip" v-b-tooltip.hover :title="$filters.formatDateTime(user.last_active_at)">
                                    <Activity :size="13" /><span class="info-k">{{ __('last_active') }}</span> {{ timeAgo(user.last_active_at) }}
                                </span>
                                <span v-if="user.referral_code" class="info-chip is-click" v-b-tooltip.hover :title="__('copy')" @click="copyText(user.referral_code)">
                                    <Gift :size="13" /><span class="info-k">{{ __('referral_code') }}</span> <code>{{ user.referral_code }}</code> <Copy :size="12" />
                                </span>
                                <span v-if="user.friends_code" class="info-chip">
                                    <UserPlus :size="13" /><span class="info-k">{{ __('referred_by') }}</span>
                                    <router-link v-if="user.referred_by" :to="{ name: 'ViewCustomer', params: { id: user.referred_by.id } }">{{ user.referred_by.name || ('#' + user.referred_by.id) }}</router-link>
                                    <template v-else>{{ __('referred_by_code_unknown').replace(':code', user.friends_code) }}</template>
                                </span>
                            </div>
                        </div>
                        <!-- Country / zone filters sit just left of the status toggle. -->
                        <div class="cz-filters d-flex align-items-center gap-2 flex-wrap ms-auto align-self-center"
                            v-if="czShowCountry || czShowZoneDropdown">
                            <AppSelect v-if="czShowCountry" class="cz-sel" v-model="czCountryId" :options="czCountryOptions"
                                :searchable="czCountryOptions.length > 6" :allow-empty="false" label-key="label" track-by="id"
                                :placeholder="__('country')" @update:model-value="czOnCountry">
                                <template #singleLabel="{ option }"><span class="cz-opt"><img v-if="option.logo_url"
                                            :src="option.logo_url" class="cz-flag" />{{ option.label }}</span></template>
                                <template #option="{ option }"><span class="cz-opt"><img v-if="option.logo_url"
                                            :src="option.logo_url" class="cz-flag" />{{ option.label }}</span></template>
                            </AppSelect>
                            <AppSelect v-if="czShowZoneDropdown" class="cz-sel" v-model="czZoneId" :options="czZoneOptions"
                                :searchable="false" :allow-empty="false" label-key="label" track-by="id"
                                :placeholder="__('zone')" @update:model-value="czOnZone" />
                        </div>
                        <div class="d-flex flex-column align-items-start align-self-center" v-if="$can('order_list')">
                            <div class="status-toggle" :class="user.status === 1 ? 'on' : 'off'">
                                <div class="form-check form-switch m-0 p-0 d-flex align-items-center gap-2">
                                    <input class="form-check-input m-0" type="checkbox" role="switch"
                                        :checked="user.status === 1" :disabled="isSavingStatus" @change="toggleStatus">
                                    <b-spinner v-if="isSavingStatus" small></b-spinner>
                                    <span v-else class="status-text">{{ user.status === 1 ? __('active') : __('deactive') }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Stat cards -->
            <div class="row g-3 mb-3 justify-content-start">
                <!-- Gradual wrap: 2/row (xs) → 3/row (sm) → 4/row (lg) → 6/row (xl+). -->
                <div class="col-6 col-sm-4 col-lg-3 col-xl-2" v-for="c in statCards" :key="c.key">
                    <div class="stat-card">
                        <span class="stat-icon" :class="'tone-' + c.key"><component :is="c.icon" :size="20" /></span>
                        <div class="stat-meta">
                            <div class="stat-label">{{ c.label }}</div>
                            <div class="stat-num" :class="{ 'stat-num-sm': c.key === 'last' }">{{ c.value }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabs -->
            <ul ref="tabBar" class="nav nav-tabs cust-tabs mb-3">
                <li class="nav-item" v-for="t in tabs" :key="t.key">
                    <a class="nav-link d-inline-flex align-items-center gap-1" :class="{ active: tab === t.key }" href="#" @click.prevent="tab = t.key">
                        <component :is="t.icon" :size="15" /> {{ t.label }}
                    </a>
                </li>
            </ul>

            <Transition name="tab-fade" mode="out-in">
            <div :key="tab">
            <!-- Orders -->
            <div v-if="tab === 'orders'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>{{ __('order_no') }}</th>
                                <th>{{ __('items') }}</th>
                                <th>{{ __('mode') }}</th>
                                <th>{{ __('amount') }}</th>
                                <th>{{ __('payment') }}</th>
                                <th>{{ __('status') }}</th>
                                <th>{{ __('date') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!orders.length"><td colspan="8" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="o in pagedOrders" :key="o.id">
                                <td class="fw-bold">{{ o.order_number || ('#' + String(o.id).padStart(5, '0')) }}</td>
                                <td style="max-width:260px">
                                    <span v-for="(it, i) in itemChips(o.items_preview)" :key="i" class="item-chip">{{ it }}</span>
                                    <span v-if="extraCount(o.items_preview) > 0" class="text-muted small"> +{{ extraCount(o.items_preview) }}</span>
                                </td>
                                <td>
                                    <span class="mode-chip">
                                        <component :is="o.channel === 'quick' ? 'Zap' : 'ShoppingBag'" :size="14" :color="primaryColor" />
                                        {{ o.channel === 'quick' ? __('quick') : __('ecommerce') }}
                                    </span>
                                </td>
                                <td class="fw-bold">{{ o.currency || cur }}{{ o.final_total }}</td>
                                <td><span class="badge bg-light text-dark border">{{ o.payment_method }}</span></td>
                                <td><span class="badge" :class="getStatusBadgeClass(o.active_status)">{{ statusLabel(o.active_status) }}</span></td>
                                <td class="small">{{ formatDate(o.created_at) }}</td>
                                <td>
                                    <button class="list-action-btn is-view" v-b-tooltip.hover :title="__('view')" @click="openOrder(o.id)">
                                        <Eye :size="15" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="orders.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="ordersPage" :total-rows="orders.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Addresses -->
            <div v-else-if="tab === 'addresses'" class="card"><div class="card-body">
                <div class="row g-3 justify-content-start">
                    <div class="col-md-4 col-sm-6" v-for="a in addresses" :key="a.id">
                        <div class="addr-card" :style="a.is_default == 1 ? { borderColor: primaryColor, background: primaryColor + '14' } : {}">
                            <div class="d-flex justify-content-between align-items-start">
                                <span class="addr-type">{{ a.type }}</span>
                                <span class="d-flex align-items-center gap-1">
                                    <span v-if="a.is_default == 1" class="badge bg-primary">{{ __('default') }}</span>
                                    <a :href="a.latitude && a.longitude ? `https://www.google.com/maps?q=${a.latitude},${a.longitude}` : null"
                                        :class="{ disabled: !(a.latitude && a.longitude) }" target="_blank" class="addr-pin d-inline-flex" :title="__('delivery_location')"><MapPin :size="16" /></a>
                                </span>
                            </div>
                            <div class="fw-bold mt-1">{{ a.name }}</div>
                            <div class="addr-mobile">{{ a.country_code }} {{ $filters.mobileMask(a.mobile) }}</div>
                            <div class="addr-mobile" v-if="a.alternate_mobile">{{ a.alternate_country_code || a.country_code }} {{ a.alternate_mobile }}</div>
                            <div class="addr-text">{{ a.address }}<template v-if="a.landmark">, {{ a.landmark }}</template>, {{ a.area }}, {{ a.city }}, {{ a.state }}, {{ a.country }} - {{ a.pincode }}</div>
                            <!-- Business buyer: the name it is billed in and the registration
                                 number that makes its invoice claimable. -->
                        </div>
                    </div>
                    <div v-if="!addresses.length" class="col-12 text-center text-muted py-4">{{ __('no_records_found') }}</div>
                </div>
            </div></div>

            <!-- Analytics -->
            <div v-else-if="tab === 'analytics'">
                <!-- Status breakdown -->
                <div class="card mb-3"><div class="card-body">
                    <h6 class="fw-bold mb-3">{{ __('order_status_breakdown') }}</h6>
                    <div class="row g-3 justify-content-start">
                        <div class="col-md-6" v-for="s in (analytics.status_breakdown || [])" :key="s.id">
                            <div class="sb-row">
                                <div class="d-flex justify-content-between">
                                    <span class="small">{{ s.name }}</span>
                                    <b class="small">{{ s.count }}</b>
                                </div>
                                <div class="sb-bar"><div class="sb-fill" :style="{ width: barPct(s.count) + '%', background: statusColor(s.id) }"></div></div>
                            </div>
                        </div>
                    </div>
                </div></div>

                <!-- Quick vs eCommerce order counts -->
                <div class="row g-3 mb-3 justify-content-start">
                    <div class="col-md-6">
                        <div class="card"><div class="card-body d-flex align-items-center justify-content-between">
                            <span class="mode-chip"><Zap :size="14" :color="primaryColor" /> {{ __('quick') }}</span>
                            <h3 class="mb-0 fw-bold">{{ analytics.quick_orders || 0 }} <span class="fs-6 fw-semibold text-muted">{{ __('orders') }}</span></h3>
                        </div></div>
                    </div>
                    <div class="col-md-6">
                        <div class="card"><div class="card-body d-flex align-items-center justify-content-between">
                            <span class="mode-chip"><ShoppingBag :size="14" :color="primaryColor" /> {{ __('ecommerce') }}</span>
                            <h3 class="mb-0 fw-bold">{{ analytics.ecommerce_orders || 0 }} <span class="fs-6 fw-semibold text-muted">{{ __('orders') }}</span></h3>
                        </div></div>
                    </div>
                </div>

                <!-- Monthly orders (current year) -->
                <div class="card"><div class="card-body">
                    <h6 class="fw-bold mb-2">{{ __('orders') }} — {{ analytics.year }}</h6>
                    <apexchart type="bar" height="300" :options="ordersChartOptions" :series="ordersSeries"></apexchart>
                </div></div>
            </div>

            <!-- Transactions -->
            <div v-else-if="tab === 'transactions'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('order_no') }}</th><th>{{ __('type') }}</th><th>{{ __('amount') }}</th>
                            <th>{{ __('status') }}</th><th>{{ __('message') }}</th><th>{{ __('date') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!transactions.length"><td colspan="6" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="t in pagedTransactions" :key="t.id">
                                <td>{{ t.order_number || (t.order_id ? '#' + t.order_id : '—') }}</td>
                                <td>{{ t.type }}</td>
                                <td class="fw-bold">{{ cur }}{{ t.amount }}</td>
                                <td><span class="badge" :class="t.status === 'success' ? 'bg-success' : (t.status === 'failed' ? 'bg-danger' : 'bg-secondary')">{{ t.status }}</span></td>
                                <td class="small">{{ t.message }}</td>
                                <td class="small">{{ $filters.formatDateTime(t.date) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="transactions.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="txnPage" :total-rows="transactions.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Wallet Transactions -->
            <div v-else-if="tab === 'wallet_transactions'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('order_no') }}</th><th>{{ __('type') }}</th><th>{{ __('amount') }}</th>
                            <th>{{ __('message') }}</th><th>{{ __('date') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!walletTransactions.length"><td colspan="5" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="t in pagedWalletTransactions" :key="t.id">
                                <td>{{ t.order_number || (t.order_id ? '#' + t.order_id : '—') }}</td>
                                <td><span class="badge" :class="t.type === 'credit' ? 'bg-success' : 'bg-danger'">{{ t.type }}</span></td>
                                <td class="fw-bold" :class="t.type === 'credit' ? 'text-success' : 'text-danger'">{{ t.type === 'credit' ? '+' : '-' }}{{ cur }}{{ t.amount }}</td>
                                <td class="small">{{ t.message }}</td>
                                <td class="small">{{ $filters.formatDateTime(t.date) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="walletTransactions.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="walletTxnPage" :total-rows="walletTransactions.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Cart: what is sitting in the cart right now -->
            <div v-else-if="tab === 'cart'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('product') }}</th><th>{{ __('qty') }}</th><th>{{ __('mode') }}</th>
                            <th>{{ __('branch') }}</th><th>{{ __('last_updated') }}</th>
                            <th v-if="canManageCart">{{ __('actions') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!cart.length"><td :colspan="canManageCart ? 6 : 5" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="c in paged(cart, 'cart')" :key="c.id">
                                <td>
                                    <div class="prod-cell">
                                        <img v-if="c.image" :src="c.image" class="prod-img" alt="" /><span v-else class="prod-img"></span>
                                        <div class="min-w-0">
                                            <router-link class="prod-name" :to="{ name: 'EditProduct', params: { id: c.product_id } }">{{ c.product_name || ('#' + c.product_id) }}</router-link>
                                            <div class="prod-sub" v-if="c.variant_name && c.variant_name !== c.product_name">{{ c.variant_name }}</div>
                                            <span v-if="c.has_addons" class="item-chip">{{ __('with_addons') }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="fw-bold">× {{ c.qty }}</td>
                                <td><span class="mode-chip">
                                    <component :is="c.channel === 'quick' ? 'Zap' : 'ShoppingBag'" :size="14" :color="primaryColor" />
                                    {{ c.channel === 'quick' ? __('quick') : __('ecommerce') }}</span></td>
                                <td class="small">{{ c.branch_name || '-' }}</td>
                                <td class="small">{{ c.updated_at ? $filters.formatDateTime(c.updated_at) : '-' }}</td>
                                <td v-if="canManageCart">
                                    <button class="list-action-btn is-delete" v-b-tooltip.hover :title="__('remove')"
                                        :disabled="removingCartId === c.id" @click="removeCartItem(c)">
                                        <b-spinner v-if="removingCartId === c.id" small /><Trash2 v-else :size="15" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="cart.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="pages.cart" :total-rows="cart.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Wishlist -->
            <div v-else-if="tab === 'wishlist'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('product') }}</th><th>{{ __('mode') }}</th><th>{{ __('status') }}</th><th>{{ __('added_on') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!wishlist.length"><td colspan="4" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="w in paged(wishlist, 'wishlist')" :key="w.id">
                                <td>
                                    <div class="prod-cell">
                                        <img v-if="w.image" :src="w.image" class="prod-img" alt="" /><span v-else class="prod-img"></span>
                                        <router-link class="prod-name" :to="{ name: 'EditProduct', params: { id: w.product_id } }">{{ w.product_name || ('#' + w.product_id) }}</router-link>
                                    </div>
                                </td>
                                <td><span class="mode-chip">
                                    <component :is="w.channel === 'quick' ? 'Zap' : 'ShoppingBag'" :size="14" :color="primaryColor" />
                                    {{ w.channel === 'quick' ? __('quick') : __('ecommerce') }}</span></td>
                                <td><span class="status-pill" :class="w.available ? 'is-active' : 'is-inactive'">{{ w.available ? __('available') : __('unavailable') }}</span></td>
                                <td class="small">{{ $filters.formatDateTime(w.created_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="wishlist.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="pages.wishlist" :total-rows="wishlist.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Return requests -->
            <div v-else-if="tab === 'returns'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('return_no') }}</th><th>{{ __('order_no') }}</th><th>{{ __('product') }}</th><th>{{ __('amount') }}</th>
                            <th>{{ __('reason') }}</th><th>{{ __('status') }}</th><th>{{ __('requested_on') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!returns.length"><td colspan="7" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="r in paged(returns, 'returns')" :key="r.id">
                                <td class="fw-bold">{{ r.return_number || ('#' + r.id) }}</td>
                                <td><a href="#" @click.prevent="openOrder(r.order_id)">{{ r.order_number || ('#' + r.order_id) }}</a></td>
                                <td style="max-width:240px">
                                    <div class="prod-name text-truncate">{{ r.product_name }}</div>
                                    <div class="prod-sub" v-if="r.variant_name && r.variant_name !== r.product_name">{{ r.variant_name }}</div>
                                    <div class="prod-sub">× {{ r.quantity }}</div>
                                </td>
                                <td class="fw-bold">{{ r.currency || cur }}{{ r.amount }}</td>
                                <td class="small" style="max-width:220px">{{ r.reason || '-' }}
                                    <div v-if="r.reject_reason" class="text-danger">{{ r.reject_reason }}</div></td>
                                <td><span class="badge" :class="returnBadge(r.status)">{{ returnLabel(r.status) }}</span></td>
                                <td class="small">{{ $filters.formatDateTime(r.created_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="returns.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="pages.returns" :total-rows="returns.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Ratings & reviews -->
            <div v-else-if="tab === 'ratings'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('product') }}</th><th>{{ __('rating') }}</th><th>{{ __('review') }}</th><th>{{ __('status') }}</th><th>{{ __('date') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!ratings.length"><td colspan="5" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="r in paged(ratings, 'ratings')" :key="r.id">
                                <td>
                                    <div class="prod-cell">
                                        <img v-if="r.image" :src="r.image" class="prod-img" alt="" /><span v-else class="prod-img"></span>
                                        <router-link class="prod-name" :to="{ name: 'EditProduct', params: { id: r.product_id } }">{{ r.product_name || ('#' + r.product_id) }}</router-link>
                                    </div>
                                </td>
                                <td class="text-nowrap">
                                    <span class="stars" v-b-tooltip.hover :title="r.rate + ' / 5'">
                                        <Star v-for="n in 5" :key="n" :size="14" class="star" :class="{ on: n <= Math.round(r.rate) }" />
                                    </span>
                                </td>
                                <td class="small" style="max-width:320px">
                                    <span v-if="r.review">{{ r.review }}</span><span v-else class="text-muted fst-italic">{{ __('no_review_text') }}</span>
                                </td>
                                <td><span class="status-pill" :class="r.status === 1 ? 'is-active' : 'is-inactive'">{{ r.status === 1 ? __('visible') : __('not_shown') }}</span></td>
                                <td class="small">{{ $filters.formatDateTime(r.created_at) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="ratings.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="pages.ratings" :total-rows="ratings.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>

            <!-- Back-in-stock requests -->
            <div v-else-if="tab === 'stock_alerts'" class="list-surface">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <th>{{ __('product') }}</th><th>{{ __('zone') }}</th><th>{{ __('status') }}</th><th>{{ __('requested_on') }}</th><th>{{ __('notified') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-if="!stockAlerts.length"><td colspan="5" class="text-center py-4 text-muted">{{ __('no_records_found') }}</td></tr>
                            <tr v-for="a in paged(stockAlerts, 'stock_alerts')" :key="a.id">
                                <td>
                                    <div class="prod-cell">
                                        <img v-if="a.image" :src="a.image" class="prod-img" alt="" /><span v-else class="prod-img"></span>
                                        <div class="min-w-0">
                                            <router-link class="prod-name" :to="{ name: 'EditProduct', params: { id: a.product_id } }">{{ a.product_name || ('#' + a.product_id) }}</router-link>
                                            <div class="prod-sub" v-if="a.variant_name && a.variant_name !== a.product_name">{{ a.variant_name }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="small">{{ a.zone_name || '-' }}</td>
                                <td><span class="badge" :class="alertBadge(a.status)">{{ alertLabel(a.status) }}</span></td>
                                <td class="small">{{ $filters.formatDateTime(a.created_at) }}</td>
                                <td class="small">{{ a.notified_at ? $filters.formatDateTime(a.notified_at) : '-' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="stockAlerts.length > perPage" class="d-flex justify-content-end p-2">
                    <b-pagination v-model="pages.stock_alerts" :total-rows="stockAlerts.length" :per-page="perPage" size="sm" class="mb-0"></b-pagination>
                </div>
            </div>
            </div>
            </Transition>
        </template>

        <OrderDetailSlider v-model="sliderShow" :order-id="activeOrderId" @updated="getCustomer" />
    </div>
</template>

<script>
import axios from "axios";
import { markRaw } from 'vue';
import VueApexCharts from 'vue3-apexcharts';
import OrderDetailSlider from '../Orders/OrderDetailSlider.vue';
import CountryZoneFilter from '../../mixins/CountryZoneFilter.js';
import {
    ArrowLeft, Smartphone, Mail, MapPin, Zap, ShoppingBag, Eye,
    ShoppingCart, CircleCheck, DollarSign, Calculator, Wallet, Clock, BarChart3, Receipt,
    BadgeCheck, BadgeAlert, Languages, Activity, Gift, UserPlus, Copy, Heart, Undo2, Star, BellRing, Trash2,
} from 'lucide-vue-next';

export default {
    name: 'ViewCustomer',
    mixins: [CountryZoneFilter],
    components: {
        OrderDetailSlider, apexchart: VueApexCharts,
        ArrowLeft, Smartphone, Mail, MapPin, Zap, ShoppingBag, Eye,
        BadgeCheck, BadgeAlert, Languages, Activity, Gift, UserPlus, Copy, Star, Trash2,
    },
    data() {
        return {
            id: this.$route.params.id,
            isLoading: false,
            isSavingStatus: false,
            user: null,
            stats: {},
            orders: [],
            addresses: [],
            transactions: [],
            walletTransactions: [],
            cart: [],
            wishlist: [],
            returns: [],
            ratings: [],
            stockAlerts: [],
            pages: { cart: 1, wishlist: 1, returns: 1, ratings: 1, stock_alerts: 1 },
            removingCartId: null,
            analytics: {},
            statusModel: 1,
            tab: 'orders',
            sliderShow: false,
            activeOrderId: null,
            // Client-side pagination for the orders / transactions tabs.
            perPage: 10,
            ordersPage: 1,
            txnPage: 1,
            walletTxnPage: 1,
        };
    },
    computed: {
        primaryColor() { return window.adminThemeColor || '#435ebe'; },
        // Same permission as the Carts page and its carts/remove endpoint.
        canManageCart() { return this.$can('manage_carts'); },
        pagedOrders() {
            const start = (this.ordersPage - 1) * this.perPage;
            return this.orders.slice(start, start + this.perPage);
        },
        pagedTransactions() {
            const start = (this.txnPage - 1) * this.perPage;
            return this.transactions.slice(start, start + this.perPage);
        },
        pagedWalletTransactions() {
            const start = (this.walletTxnPage - 1) * this.perPage;
            return this.walletTransactions.slice(start, start + this.perPage);
        },
        cur() { return this.stats.currency || this.$currency; },
        initials() {
            const n = (this.user && this.user.name) ? this.user.name.trim() : '';
            if (!n) return '?';
            return n.split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase();
        },
        statCards() {
            return [
                { key: 'orders', icon: markRaw(ShoppingCart), value: this.stats.total_orders || 0, label: __('total_orders') },
                { key: 'delivered', icon: markRaw(CircleCheck), value: this.stats.delivered || 0, label: __('delivered') },
                { key: 'spent', icon: markRaw(DollarSign), value: this.cur + (this.stats.total_spent || 0), label: __('total_spent') },
                { key: 'avg', icon: markRaw(Calculator), value: this.cur + (this.stats.avg_order_value || 0), label: __('avg_order_value') },
                { key: 'wallet', icon: markRaw(Wallet), value: this.cur + (this.stats.wallet_balance || 0), label: __('wallet_balance') },
                { key: 'last', icon: markRaw(Clock), value: this.stats.last_order_date || '—', label: __('last_order') },
            ];
        },
        tabs() {
            return [
                { key: 'orders', icon: markRaw(ShoppingCart), label: __('orders') + ' (' + (this.stats.total_orders || 0) + ')' },
                { key: 'addresses', icon: markRaw(MapPin), label: __('addresses') + ' (' + this.addresses.length + ')' },
                { key: 'analytics', icon: markRaw(BarChart3), label: __('analytics') },
                { key: 'transactions', icon: markRaw(Receipt), label: __('order_transactions') },
                { key: 'wallet_transactions', icon: markRaw(Wallet), label: __('wallet_transactions') },
                { key: 'cart', icon: markRaw(ShoppingCart), label: __('cart') + ' (' + this.cart.length + ')' },
                { key: 'wishlist', icon: markRaw(Heart), label: __('wishlist') + ' (' + this.wishlist.length + ')' },
                { key: 'returns', icon: markRaw(Undo2), label: __('return_requests') + ' (' + this.returns.length + ')' },
                { key: 'ratings', icon: markRaw(Star), label: __('ratings_reviews') + ' (' + this.ratings.length + ')' },
                { key: 'stock_alerts', icon: markRaw(BellRing), label: __('stock_alerts') + ' (' + this.stockAlerts.length + ')' },
            ];
        },
        loginIcon() {
            return ({ google: 'google', apple: 'apple', email: 'email' })[this.user.login_type] || 'phone';
        },
        ordersSeries() {
            return [{ name: __('orders'), data: this.analytics.monthly_orders || [] }];
        },
        ordersChartOptions() {
            const revenue = this.analytics.monthly_revenue || [];
            const cur = this.cur;
            return {
                chart: { toolbar: { show: false } },
                colors: [this.primaryColor],
                plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
                dataLabels: { enabled: false },
                xaxis: { categories: this.analytics.months || [] },
                grid: { borderColor: '#eef0f4' },
                tooltip: {
                    // Show order count + amount for the hovered month.
                    y: {
                        formatter: (val, opts) => {
                            const amt = revenue[opts.dataPointIndex] ?? 0;
                            return `${val} ${__('orders_count')} · ${cur}${amt}`;
                        },
                        title: { formatter: () => '' },
                    },
                },
            };
        },
    },
    // Keeping the chosen tab and its neighbours in view is done for every tab bar by utils/tabInk.js.
    created() {
        this.czLoad();
    },

    methods: {
        czOnFilter() { this.getCustomer(); },
        getCustomer() {
            this.isLoading = !this.user;
            const params = {
                country_id: this.czCountryParam,
                zone_id: this.czZoneParam,
            };
            axios.get(this.$apiUrl + '/customers/' + this.id, { params }).then((res) => {
                this.isLoading = false;
                const d = res.data;
                if (d.status === 1) {
                    this.user = d.data.user;
                    this.stats = d.data.stats || {};
                    this.orders = d.data.orders || [];
                    this.addresses = d.data.addresses || [];
                    this.transactions = d.data.transactions || [];
                    this.walletTransactions = d.data.wallet_transactions || [];
                    this.cart = d.data.cart || [];
                    this.wishlist = d.data.wishlist || [];
                    this.returns = d.data.returns || [];
                    this.ratings = d.data.ratings || [];
                    this.stockAlerts = d.data.stock_alerts || [];
                    this.pages = { cart: 1, wishlist: 1, returns: 1, ratings: 1, stock_alerts: 1 };
                    this.ordersPage = 1;
                    this.txnPage = 1;
                    this.walletTxnPage = 1;
                    this.analytics = d.data.analytics || {};
                    this.statusModel = this.user.status;
                } else {
                    this.showError(d.message);
                    this.$router.back();
                }
            }).catch(() => {
                this.isLoading = false;
                this.showError(__('something_went_wrong'));
            });
        },
        // Toggle switch in the header — flips status and persists immediately.
        toggleStatus(e) {
            const newStatus = e.target.checked ? 1 : 0;
            // Confirm before changing — the switch flipped optimistically, so revert
            // it if the admin backs out.
            this.$swal.fire({
                title: __('are_you_sure'),
                text: newStatus === 1 ? __('activate_this_customer') : __('deactivate_this_customer'),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('yes'),
                cancelButtonText: __('cancel'),
                confirmButtonColor: window.adminThemeColor || '#435ebe',
                cancelButtonColor: '#d33',
            }).then(result => {
                if (!result.value) {
                    e.target.checked = this.user.status === 1;
                    return;
                }
                this.statusModel = newStatus;
                this.isSavingStatus = true;
                axios.post(this.$apiUrl + '/customers/set_status', { id: this.id, status: newStatus }).then((res) => {
                    this.isSavingStatus = false;
                    if (res.data.status === 1) { this.showMessage('success', res.data.message); this.user.status = newStatus; }
                    else { this.showError(res.data.message); e.target.checked = this.user.status === 1; }
                }).catch(() => {
                    this.isSavingStatus = false;
                    e.target.checked = this.user.status === 1;
                    this.showError(__('something_went_wrong'));
                });
            });
        },
        openOrder(id) { this.activeOrderId = id; this.sliderShow = true; },
        /* Same as the Carts page: carts/remove deletes the line and releases its reserved stock. */
        removeCartItem(item) {
            this.$swal.fire({
                title: __('are_you_sure'),
                text: __('this_cart_item_will_be_removed'),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: __('yes_remove'),
                cancelButtonText: __('cancel'),
            }).then(r => {
                if (!r.isConfirmed) return;
                this.removingCartId = item.id;
                const fd = new FormData();
                fd.append('id', item.id);
                axios.post(this.$apiUrl + '/carts/remove', fd)
                    .then(res => {
                        const body = res.data || {};
                        if (Number(body.status) === 0) {
                            this.showError(body.message || __('something_went_wrong'));
                            return;
                        }
                        this.showMessage('success', body.message || __('cart_item_removed_successfully'));
                        this.cart = this.cart.filter(c => c.id !== item.id);
                        // Stay on a page that still has rows.
                        const last = Math.max(1, Math.ceil(this.cart.length / this.perPage));
                        if (this.pages.cart > last) this.pages.cart = last;
                    })
                    .catch(err => this.showError(err.response?.data?.message || __('something_went_wrong')))
                    .finally(() => { this.removingCartId = null; });
            });
        },
        paged(list, key) {
            const start = ((this.pages[key] || 1) - 1) * this.perPage;
            return list.slice(start, start + this.perPage);
        },
        /* "5 min ago", "3 days ago"; the exact time is in the tooltip. */
        timeAgo(dt) {
            const t = new Date(String(dt).replace(' ', 'T')).getTime();
            if (!t) return '';
            const sec = Math.max(0, (Date.now() - t) / 1000);
            const rtf = new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, { numeric: 'auto' });
            const steps = [[60, 'second'], [3600, 'minute', 60], [86400, 'hour', 3600], [2592000, 'day', 86400], [31536000, 'month', 2592000]];
            for (const [limit, unit, div = 1] of steps) {
                if (sec < limit) return rtf.format(-Math.floor(sec / div), unit);
            }
            return rtf.format(-Math.floor(sec / 31536000), 'year');
        },
        copyText(text) {
            const done = () => this.showMessage('success', __('copied'));
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done).catch(() => {}); return; }
            const ta = document.createElement('textarea');
            ta.value = text; ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
            document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove(); done();
        },
        returnLabel(s) {
            const keys = { 1: 'return_requested', 2: 'accepted', 3: 'rejected', 4: 'delivery_boy_assigned', 5: 'out_for_pickup', 6: 'received_from_customer', 7: 'return_to_branch', 8: 'refund_completed' };
            return keys[s] ? __(keys[s]) : String(s);
        },
        returnBadge(s) {
            if (s === 1) return 'bg-warning';
            if (s === 3) return 'bg-danger';
            if (s === 8) return 'bg-success';
            return 'bg-info';
        },
        alertLabel(s) { return ({ 0: __('cancelled'), 1: __('waiting'), 2: __('notified') })[s] || String(s); },
        alertBadge(s) { return ({ 0: 'bg-secondary', 1: 'bg-warning', 2: 'bg-success' })[s] || 'bg-secondary'; },
        barPct(count) {
            const max = Math.max(1, ...((this.analytics.status_breakdown || []).map(s => s.count)));
            return Math.round((count / max) * 100);
        },
        itemChips(preview) {
            if (!preview) return [];
            return preview.split(',').map(s => s.trim()).filter(Boolean).slice(0, 2);
        },
        extraCount(preview) {
            if (!preview) return 0;
            return Math.max(0, preview.split(',').filter(s => s.trim()).length - 2);
        },
        formatDate(dt) {
            if (!dt) return '';
            const d = new Date(dt);
            return d.toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' });
        },
        statusLabel(id) {
            const all = { 1: 'payment_pending', 2: 'received', 3: 'processed', 4: 'shipped', 5: 'outForDelivery', 6: 'delivered', 7: 'cancelled', 8: 'returned', 9: 'preparing', 10: 'ready_for_pickup', 11: 'picked_up' };
            return all[Number(id)] ? this.__(all[Number(id)]) : String(id ?? '');
        },
        // Same per-status palette as the dashboard status bars.
        statusColor(id) {
            const map = { 1: '#f59e0b', 2: this.primaryColor, 3: '#6366f1', 4: '#3b82f6', 5: '#14b8a6', 6: '#10b981', 7: '#ef4444', 8: '#8b5cf6', 9: '#f97316', 10: '#06b6d4', 11: '#a855f7' };
            return map[Number(id)] || '#94a3b8';
        },
        getStatusBadgeClass(id) {
            const n = Number(id);
            if (n === 1) return 'bg-secondary';
            if (n === 2) return 'bg-primary';
            if (n === 3 || n === 9) return 'bg-info';
            if (n === 4 || n === 5 || n === 10 || n === 11) return 'bg-warning';
            if (n === 6) return 'bg-success';
            if (n === 7 || n === 8) return 'bg-danger';
            return 'bg-secondary';
        },
    },
};
</script>

<style scoped>
.cust-header .cust-avatar {
    width: 64px; height: 64px; border-radius: 50%; background: var(--bs-primary); color: #fff;
    display: flex; align-items: center; justify-content: center; font-size: 1.4rem; font-weight: 700;
    overflow: hidden; flex-shrink: 0;
}
.cust-header .cust-avatar img { width: 100%; height: 100%; object-fit: cover; }
/* Horizontal stat card — icon chip left, label + big number right (matches delivery-boy view). */
.stat-card {
    display: flex; align-items: center; gap: .75rem; height: 100%;
    background: var(--app-card-bg); border: 1px solid var(--app-card-border);
    border-radius: 12px; padding: .9rem 1rem;
}
.stat-icon {
    width: 44px; height: 44px; border-radius: 12px; flex-shrink: 0;
    display: inline-flex; align-items: center; justify-content: center;
    background: rgba(var(--bs-primary-rgb), .1); color: var(--bs-primary);
}
.stat-icon.tone-delivered { background: rgba(22, 163, 74, .12); color: #16a34a; }
.stat-icon.tone-spent { background: rgba(245, 158, 11, .14); color: #d97706; }
.stat-icon.tone-avg { background: rgba(124, 58, 237, .12); color: #7c3aed; }
.stat-icon.tone-wallet { background: rgba(6, 182, 212, .12); color: #0891b2; }
.stat-icon.tone-last { background: rgba(100, 116, 139, .14); color: #64748b; }
.stat-meta { min-width: 0; }
.stat-num { font-size: 1.3rem; font-weight: 800; line-height: 1.15; color: var(--app-ink); }
.stat-num-sm { font-size: .9rem; font-weight: 700; }
.stat-label { font-size: .68rem; letter-spacing: .04em; text-transform: uppercase; color: var(--app-muted); }
/* Ten tabs: one scrolling row rather than a wrapped second line. */
.cust-tabs {
    position: relative; flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; scrollbar-width: none;
    border-bottom: 1px solid var(--app-card-border); gap: .15rem; padding-bottom: 1px;
}
.cust-tabs::-webkit-scrollbar { display: none; }
.cust-tabs .nav-item { flex-shrink: 0; }
.cust-tabs .nav-link { color: var(--app-muted) !important; font-weight: 600; white-space: nowrap; padding: .6rem .85rem; }
.cust-tabs .nav-link:hover, .cust-tabs .nav-link.active { color: var(--bs-primary) !important; }
.tab-fade-enter-active, .tab-fade-leave-active { transition: opacity .18s ease, transform .18s ease; }
.tab-fade-enter-from { opacity: 0; transform: translateY(6px); }
.tab-fade-leave-to { opacity: 0; }
@media (prefers-reduced-motion: reduce) {
    .tab-fade-enter-active, .tab-fade-leave-active { transition: none; }
}
.item-chip {
    display: inline-block; background: var(--app-thead-bg); border: 1px solid var(--app-card-border); border-radius: 1rem;
    padding: .1rem .6rem; font-size: .75rem; margin: .1rem .2rem .1rem 0; color: var(--app-ink);
}
.addr-card { border: 1px solid var(--app-card-border); border-radius: .6rem; padding: .9rem 1rem; height: 100%; background: var(--app-card-bg); text-align: left; }
.addr-type { font-size: .72rem; letter-spacing: .05em; text-transform: uppercase; color: var(--app-muted); font-weight: 700; }
.addr-mobile { font-size: .8rem; color: var(--app-muted); }
.addr-text { font-size: .82rem; color: var(--app-muted); margin-top: .35rem; }
.addr-pin { text-decoration: none; color: var(--bs-primary); }
.addr-pin.disabled { opacity: .35; pointer-events: none; }
.sb-row { padding: .15rem 0; }
.sb-bar { height: 8px; background: var(--app-thead-bg); border-radius: 4px; margin-top: .25rem; overflow: hidden; }
.sb-fill { height: 100%; background: var(--bs-primary); border-radius: 4px; transition: width .3s; }
.gap-1 { gap: .25rem; } .gap-2 { gap: .5rem; } .gap-3 { gap: 1rem; }

.vf-ic.is-yes { color: #16a34a; }
.vf-ic.is-no { color: #d97706; }
.cust-info { display: flex; flex-wrap: wrap; gap: .4rem; }
.info-chip {
    display: inline-flex; align-items: center; gap: .3rem; font-size: .76rem; color: var(--app-ink);
    background: var(--app-thead-bg); border: 1px solid var(--app-card-border); border-radius: 999px; padding: .18rem .6rem;
}
.info-chip svg { color: var(--app-muted); flex-shrink: 0; }
.info-chip .info-k { color: var(--app-muted); }
.info-chip code { font-size: .74rem; color: var(--bs-primary); background: none; padding: 0; }
.info-chip.is-click { cursor: pointer; }
.info-chip.is-click:hover { border-color: var(--bs-primary); }
.info-chip a { color: var(--bs-primary); text-decoration: none; font-weight: 600; }
.info-login-ic { width: 14px; height: 14px; object-fit: contain; }
.prod-cell { display: flex; align-items: center; gap: .6rem; text-align: start; }
.prod-img { width: 40px; height: 40px; border-radius: 8px; object-fit: cover; flex-shrink: 0; background: var(--app-thead-bg); border: 1px solid var(--app-card-border); }
.prod-name { font-weight: 600; color: var(--app-ink); text-decoration: none; }
a.prod-name:hover { color: var(--bs-primary); }
.prod-sub { font-size: .74rem; color: var(--app-muted); }
.min-w-0 { min-width: 0; }
.stars { display: inline-flex; align-items: center; gap: 2px; }
.stars .star { display: inline-block; flex-shrink: 0; }
.star { color: #d1d5db; fill: #d1d5db; }
.star.on { color: #f59e0b; fill: #f59e0b; }

/* Pill status toggle — same as the delivery-boy dashboard. */
.status-toggle { display: inline-flex; align-items: center; padding: 6px 14px; border-radius: 20px; }
.status-toggle.on { background: rgba(16, 185, 129, .12); color: #059669; }
.status-toggle.off { background: rgba(239, 68, 68, .12); color: #dc2626; }
.status-toggle .status-text { font-size: .78rem; font-weight: 600; }
.status-toggle .form-check-input { cursor: pointer; margin-left: 0 !important; }
.status-toggle.on .form-check-input:checked { background-color: #059669; border-color: #059669; }
.status-toggle .form-check-input:focus { box-shadow: none; }

/* Phones: same treatment as the dashboard tiles — smaller icon, 17px figure, lighter weight. */
@media (max-width: 575.98px) {
    .stat-card { padding: .65rem .7rem; gap: .55rem; }
    .stat-icon { width: 34px; height: 34px; border-radius: 9px; }
    .stat-icon svg { width: 16px; height: 16px; }
    .stat-label { font-size: .62rem; }
    .stat-num { font-size: 17px; font-weight: 600; }
    .stat-num-sm { font-size: .8rem; font-weight: 600; }
}
</style>
