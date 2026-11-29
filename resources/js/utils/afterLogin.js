/**
 * Open the page a link pointed at once the person has signed in.
 *
 * Someone shares domain.com/products; the visitor is not signed in, so the router sends
 * them to the login page. The page they asked for is remembered here (this browser tab
 * only, for half an hour) and opened after login instead of the dashboard. Whether they
 * may see it is still the router's call: without the permission they land on the first
 * page they are allowed, exactly as if they had clicked the link while signed in.
 *
 * Only a path inside this panel is ever followed, so a crafted link cannot send anyone
 * to another site after they sign in.
 */

const KEY = 'after_login_target';
const MAX_AGE_MS = 30 * 60 * 1000;

// Not worth remembering: the login screens themselves and the default landing pages.
const SKIP = /^\/(?:$|login|forgot_password|reset_password|install|404|unauthorized|dashboard\/?$|branch\/?$|branch\/login|branch\/dashboard\/?$|delivery_boy\/?$|delivery_boy\/(?:login|register)|delivery_boy\/dashboard\/?$)/;

function isSafePath(path) {
    return typeof path === 'string'
        && path.startsWith('/')
        && !path.startsWith('//')
        && !path.startsWith('/\\')
        && !/[\u0000-\u001f]/.test(path);
}

/** Remember where a signed-out visitor was going. */
export function rememberLoginTarget(fullPath) {
    if (!isSafePath(fullPath) || SKIP.test(fullPath)) return;
    try {
        sessionStorage.setItem(KEY, JSON.stringify({ path: fullPath, at: Date.now() }));
    } catch (e) { /* storage blocked: they simply land on the default page */ }
}

/** The login screen for the panel a path belongs to. */
export function loginPathFor(path) {
    if (/^\/delivery_boy(\/|$)/.test(path)) return '/delivery_boy/login';
    if (/^\/branch(\/|$)/.test(path)) return '/branch/login';
    return '/login';
}

/** The remembered page (used once), or the fallback. */
export function takeLoginTarget(fallback) {
    let saved = null;
    try {
        saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
        sessionStorage.removeItem(KEY);
    } catch (e) { /* nothing usable */ }
    if (!saved || !isSafePath(saved.path) || Date.now() - (saved.at || 0) > MAX_AGE_MS) return fallback;
    return saved.path;
}
