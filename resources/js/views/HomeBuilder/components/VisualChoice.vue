<template>
    <!-- A row of small drawings in place of a dropdown: the admin sees what each
         choice looks like before picking it. One drawing family per setting. -->
    <div class="hb-vc" role="radiogroup" :aria-label="label || null"
        :style="{ '--vc-min': minWidth + 'px' }">
        <button v-for="opt in options" :key="opt.id" type="button" role="radio"
            class="hb-vc-opt" :class="{ 'is-on': isOn(opt.id) }" :aria-checked="isOn(opt.id) ? 'true' : 'false'"
            :title="opt.name" @click="pick(opt.id)">
            <span class="hb-vc-art" :class="['f-' + art, 'v-' + opt.id]" aria-hidden="true">
                <!-- Banner slider: how slides sit side by side. -->
                <template v-if="art === 'carousel'">
                    <span v-if="opt.id === 'story'" class="vc-bars"><i class="on"></i><i></i><i></i></span>
                    <span class="vc-slide s-prev"></span>
                    <span class="vc-slide s-main"></span>
                    <span class="vc-slide s-next"></span>
                </template>

                <!-- Banner dots: a slide with or without the dots under it. -->
                <template v-else-if="art === 'indicator'">
                    <span class="vc-slide s-main"></span>
                    <span v-if="opt.id === 'dots'" class="vc-dots"><i class="on"></i><i></i><i></i></span>
                </template>

                <!-- Banner grid: wrap into rows, or one row that scrolls. -->
                <template v-else-if="art === 'grid'">
                    <span v-for="n in 4" :key="n" class="vc-tile"></span>
                </template>

                <!-- Section look: plain, titled, on an image, on a colour. -->
                <template v-else-if="art === 'variant'">
                    <span class="vc-head"></span>
                    <span class="vc-row"><span v-for="n in 3" :key="n" class="vc-tile"></span></span>
                </template>

                <!-- Category / brand list: row, grid or circles. -->
                <template v-else-if="art === 'circles'">
                    <span v-for="n in (opt.id === 'grid' ? 8 : 4)" :key="n" class="vc-tile"><i></i></span>
                </template>

                <!-- Product list: cards in a row, a grid, or a list. -->
                <template v-else-if="art === 'products'">
                    <span v-for="n in (opt.id === 'list' ? 3 : 4)" :key="n" class="vc-card"><i class="img"></i><i class="ln"></i><i class="ln s"></i></span>
                </template>

                <!-- Tab strip: icon above the label, or label only. -->
                <template v-else-if="art === 'tabs'">
                    <span v-for="n in 3" :key="n" class="vc-tab" :class="{ on: n === 1 }"><i v-if="opt.id === 'icon_top'" class="ic"></i><i class="ln"></i></span>
                </template>

                <!-- Active tab marker. -->
                <template v-else-if="art === 'marker'">
                    <span v-for="n in 3" :key="n" class="vc-tab" :class="{ on: n === 1 }"><i class="ln"></i></span>
                </template>

                <!-- Tab switch animation: plays on hover and while chosen. -->
                <template v-else-if="art === 'motion'">
                    <span class="vc-strip"><i class="on"></i><i></i></span>
                    <span class="vc-pane"><span class="vc-pane-in"></span></span>
                </template>

                <!-- What paints the active tab. -->
                <template v-else-if="art === 'paint'">
                    <span class="vc-pill"><i class="ln"></i></span>
                </template>

                <!-- Text alignment. -->
                <template v-else-if="art === 'align'">
                    <i class="vc-ln w1"></i><i class="vc-ln w2"></i><i class="vc-ln w3"></i>
                </template>
            </span>
            <span class="hb-vc-name">{{ opt.name }}</span>
        </button>
    </div>
</template>

<script>
export default {
    name: 'VisualChoice',
    props: {
        modelValue: { type: [String, Number], default: null },
        options: { type: Array, required: true }, // [{ id, name }]
        art: { type: String, required: true },
        label: { type: String, default: '' },
        minWidth: { type: Number, default: 84 },
    },
    emits: ['update:modelValue'],
    methods: {
        isOn(id) {
            return String(this.modelValue) === String(id);
        },
        pick(id) {
            if (!this.isOn(id)) this.$emit('update:modelValue', id);
        },
    },
};
</script>

<style scoped>
/* Fixed-width tiles that wrap: the picker is only as wide as its choices, so two
   pickers can share a row when there is room (see .hb-vc-pair in BlockEditor). */
.hb-vc {
    display: flex;
    flex-wrap: wrap;
    gap: .5rem;
}
.hb-vc > .hb-vc-opt {
    flex: 0 0 var(--vc-min);
    width: var(--vc-min);
}

.hb-vc-opt {
    --vc-ink: color-mix(in srgb, var(--app-muted, #94a3b8) 45%, transparent);
    --vc-soft: color-mix(in srgb, var(--app-muted, #94a3b8) 22%, transparent);
    --vc-acc: var(--bs-primary);
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: .35rem;
    padding: .4rem;
    border: 1px solid var(--app-card-border, #e5e7eb);
    border-radius: 10px;
    background: var(--app-card-bg, #fff);
    color: var(--app-ink);
    cursor: pointer;
    transition: border-color .15s ease, box-shadow .15s ease, transform .15s ease;
}
.hb-vc-opt:hover { border-color: color-mix(in srgb, var(--vc-acc) 50%, transparent); }
.hb-vc-opt.is-on {
    border-color: var(--vc-acc);
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--vc-acc) 22%, transparent);
}
.hb-vc-opt:focus-visible { outline: 2px solid var(--vc-acc); outline-offset: 2px; }

.hb-vc-name {
    font-size: .72rem;
    font-weight: 600;
    text-align: center;
    line-height: 1.2;
    color: var(--app-muted);
}
.hb-vc-opt.is-on .hb-vc-name { color: var(--vc-acc); }

/* The drawing area: same size for every family. */
.hb-vc-art {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 3px;
    height: 48px;
    padding: 5px;
    border-radius: 6px;
    background: var(--app-hover, #f5f7fb);
    overflow: hidden;
}
.hb-vc-art i { display: block; font-style: normal; }
.is-on .hb-vc-art { --vc-ink: color-mix(in srgb, var(--vc-acc) 55%, transparent); --vc-soft: color-mix(in srgb, var(--vc-acc) 22%, transparent); }

/* ---- carousel ---- */
.f-carousel .vc-slide { height: 100%; border-radius: 3px; background: var(--vc-soft); flex-shrink: 0; }
.f-carousel .s-main { background: var(--vc-ink); }
.f-carousel.v-full_width { padding: 5px 0; gap: 0; }
.f-carousel.v-full_width .s-main { width: 100%; border-radius: 0; }
.f-carousel.v-full_width .s-prev, .f-carousel.v-full_width .s-next,
.f-carousel.v-story .s-prev, .f-carousel.v-story .s-next { display: none; }
.f-carousel.v-peek { justify-content: flex-start; }
.f-carousel.v-peek .s-prev { display: none; }
.f-carousel.v-peek .s-main { width: 80%; }
.f-carousel.v-peek .s-next { width: 30%; }
.f-carousel.v-card .s-main { width: 66%; border-radius: 5px; }
.f-carousel.v-card .s-prev, .f-carousel.v-card .s-next { width: 22%; border-radius: 5px; }
.f-carousel.v-spotlight .s-main { width: 54%; border-radius: 5px; box-shadow: 0 2px 4px rgba(15, 23, 42, .18); }
.f-carousel.v-spotlight .s-prev, .f-carousel.v-spotlight .s-next { width: 28%; height: 70%; opacity: .55; border-radius: 4px; }
.f-carousel.v-story { padding-top: 4px; }
.f-carousel.v-story .s-main { width: 30%; height: 100%; border-radius: 4px; }
.vc-bars { position: absolute; top: 3px; left: 50%; width: 30%; transform: translateX(-50%); display: flex; gap: 2px; z-index: 1; }
.vc-bars i { flex: 1; height: 2px; border-radius: 2px; background: rgba(255, 255, 255, .55); }
.vc-bars i.on { background: #fff; }

/* ---- indicator ---- */
.f-indicator { flex-direction: column; }
.f-indicator .vc-slide { width: 100%; flex: 1; border-radius: 3px; background: var(--vc-ink); }
.vc-dots { display: flex; gap: 3px; }
.vc-dots i { width: 4px; height: 4px; border-radius: 50%; background: var(--vc-soft); }
.vc-dots i.on { width: 10px; border-radius: 3px; background: var(--vc-ink); }

/* ---- banner grid ---- */
.f-grid { flex-wrap: wrap; align-content: center; }
.f-grid .vc-tile { border-radius: 3px; background: var(--vc-ink); }
.f-grid.v-grid .vc-tile { width: calc(50% - 2px); height: calc(50% - 2px); }
.f-grid.v-scroll { justify-content: flex-start; flex-wrap: nowrap; }
.f-grid.v-scroll .vc-tile { width: 36%; height: 100%; flex-shrink: 0; }

/* ---- section variant ---- */
.f-variant { flex-direction: column; align-items: stretch; gap: 4px; }
.f-variant .vc-head { height: 5px; width: 45%; border-radius: 3px; background: var(--vc-ink); visibility: hidden; }
.f-variant.v-with_title .vc-head,
.f-variant.v-with_background .vc-head,
.f-variant.v-with_color .vc-head { visibility: visible; }
.f-variant .vc-row { flex: 1; display: flex; gap: 3px; }
.f-variant .vc-tile { flex: 1; border-radius: 3px; background: var(--vc-ink); }
.f-variant.v-with_color { background: color-mix(in srgb, var(--vc-acc) 18%, transparent); }
.f-variant.v-with_background {
    background:
        radial-gradient(circle at 80% 20%, rgba(255, 255, 255, .55) 0 18%, transparent 19%),
        linear-gradient(135deg, #7dd3fc, #a78bfa 60%, #f9a8d4);
}
.f-variant.v-with_background .vc-tile,
.f-variant.v-with_color .vc-tile { background: rgba(255, 255, 255, .85); }
.f-variant.v-with_background .vc-head { background: #fff; }

/* ---- category / brand list ---- */
.f-circles { justify-content: flex-start; }
.f-circles .vc-tile { flex-shrink: 0; width: 26%; aspect-ratio: 1; border-radius: 4px; background: var(--vc-ink); }
.f-circles.v-circular .vc-tile { border-radius: 50%; }
.f-circles.v-grid { flex-wrap: wrap; align-content: center; justify-content: center; }
.f-circles.v-grid .vc-tile { width: calc(25% - 3px); }

/* ---- products ---- */
.f-products { justify-content: flex-start; align-items: stretch; }
.f-products .vc-card { flex-shrink: 0; width: 30%; display: flex; flex-direction: column; gap: 2px; padding: 2px; border-radius: 3px; background: var(--app-card-bg, #fff); }
.f-products .img { flex: 1; border-radius: 2px; background: var(--vc-ink); }
.f-products .ln { height: 3px; border-radius: 2px; background: var(--vc-soft); }
.f-products .ln.s { width: 60%; }
.f-products.v-grid { flex-wrap: wrap; align-content: stretch; }
.f-products.v-grid .vc-card { width: calc(50% - 2px); height: calc(50% - 2px); flex-direction: row; align-items: center; }
.f-products.v-grid .vc-card .img { flex: 0 0 40%; height: 100%; }
.f-products.v-grid .vc-card .ln { flex: 1; }
.f-products.v-grid .vc-card .ln.s { display: none; }
.f-products.v-list { flex-direction: column; gap: 2px; }
.f-products.v-list .vc-card { width: 100%; flex: 1; flex-direction: row; align-items: center; gap: 4px; }
.f-products.v-list .img { flex: 0 0 10px; height: 100%; }
.f-products.v-list .ln { flex: 1; }
.f-products.v-list .ln.s { flex: 0 0 20%; }

/* ---- tab strips (style, marker) ---- */
.f-tabs, .f-marker { gap: 4px; }
.vc-tab { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px; height: 70%; border-radius: 4px; }
.vc-tab .ic { width: 12px; height: 12px; border-radius: 50%; background: var(--vc-soft); }
.vc-tab .ln { width: 70%; height: 3px; border-radius: 2px; background: var(--vc-soft); }
.vc-tab.on .ic, .vc-tab.on .ln { background: var(--vc-ink); }
.f-tabs .vc-tab.on .ln { background: var(--vc-acc); }
.f-marker .vc-tab.on .ln { background: var(--vc-acc); }
.f-marker.v-underline .vc-tab.on { box-shadow: inset 0 -2px 0 var(--vc-acc); border-radius: 0; }
.f-marker.v-fill .vc-tab.on { background: var(--vc-acc); }
.f-marker.v-fill .vc-tab.on .ln { background: #fff; }
.f-marker.v-outline .vc-tab.on { box-shadow: inset 0 0 0 1.5px var(--vc-acc); }

/* ---- tab animation ---- */
.f-motion { flex-direction: column; align-items: stretch; gap: 3px; }
.vc-strip { display: flex; gap: 3px; }
.vc-strip i { flex: 1; height: 5px; border-radius: 2px; background: var(--vc-soft); }
.vc-strip i.on { background: var(--vc-acc); }
.vc-pane { flex: 1; position: relative; overflow: hidden; border-radius: 3px; background: var(--vc-soft); }
.vc-pane-in { position: absolute; inset: 3px; border-radius: 2px; background: var(--vc-ink); }
.hb-vc-opt:hover .v-fade .vc-pane-in, .hb-vc-opt.is-on .v-fade .vc-pane-in { animation: vcFade 1.6s ease-in-out infinite; }
.hb-vc-opt:hover .v-slide .vc-pane-in, .hb-vc-opt.is-on .v-slide .vc-pane-in { animation: vcSlide 1.6s ease-in-out infinite; }
@keyframes vcFade { 0%, 100% { opacity: 1; } 50% { opacity: .15; } }
@keyframes vcSlide { 0% { transform: translateX(110%); } 35%, 70% { transform: translateX(0); } 100% { transform: translateX(-110%); } }

/* ---- active tab paint ---- */
.vc-pill { display: flex; align-items: center; justify-content: center; width: 70%; height: 60%; border-radius: 6px; }
.vc-pill .ln { width: 55%; height: 3px; border-radius: 2px; background: #fff; }
.f-paint.v-solid .vc-pill { background: var(--vc-acc); }
.f-paint.v-gradient .vc-pill { background: linear-gradient(90deg, var(--vc-acc), #f59e0b); }
.f-paint.v-image .vc-pill {
    background:
        radial-gradient(circle at 75% 30%, #fde68a 0 14%, transparent 15%),
        linear-gradient(160deg, transparent 55%, #16a34a 56%),
        linear-gradient(180deg, #60a5fa, #93c5fd);
}
.f-paint.v-none .vc-pill { box-shadow: inset 0 0 0 1.5px var(--vc-acc); }
.f-paint.v-none .vc-pill .ln { background: var(--vc-acc); }

/* ---- text alignment ---- */
.f-align { flex-direction: column; gap: 4px; align-items: flex-start; padding: 6px 10px; }
.f-align.v-center { align-items: center; }
.f-align.v-right { align-items: flex-end; }
.vc-ln { height: 4px; border-radius: 2px; background: var(--vc-ink); }
.vc-ln.w1 { width: 85%; }
.vc-ln.w2 { width: 55%; }
.vc-ln.w3 { width: 70%; }

@media (prefers-reduced-motion: reduce) {
    .vc-pane-in { animation: none !important; }
}
</style>
