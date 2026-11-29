<template>
    <footer class="app-footer">
        <div class="app-footer-card">
            <span class="app-footer-copyright" v-html="$safeHtml(copyrightDetails)"></span>
        </div>
    </footer>
</template>

<script>
export default {
    name: 'TheFooter',
    data() {
        return {
            copyrightDetails: window.copyrightDetails,
        };
    }
}
</script>
