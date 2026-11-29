import { reactive } from 'vue';
import axios from 'axios';

/**
 * Whether AI is set up, shared by every AI button in the panel. Read it as
 * `$ai.enabled`; a component that shows AI buttons calls ensureAiStatus() once.
 * Fetched lazily (the panel may not be logged in yet at boot) and cached; the AI
 * settings card calls refreshAiStatus() after a save.
 */
export const aiState = reactive({ enabled: false, provider: '', model: '', loaded: false });

let pending = null;

export function refreshAiStatus() {
    pending = axios.get(window.baseUrl + '/api/ai/status')
        .then(res => {
            const d = res.data?.data || {};
            aiState.enabled = !!d.enabled;
            aiState.provider = d.provider || '';
            aiState.model = d.model || '';
            aiState.loaded = true;
        })
        // Leave the buttons hidden and let the next caller try again.
        .catch(() => { pending = null; });
    return pending;
}

export function ensureAiStatus() {
    return pending || refreshAiStatus();
}
