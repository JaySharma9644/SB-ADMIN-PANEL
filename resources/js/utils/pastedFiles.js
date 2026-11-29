/**
 * Files from a paste event (Ctrl/⌘ V): a copied image, a screenshot, or files copied in
 * the operating system's file manager. A screenshot arrives named "image.png", so it is
 * given a name worth keeping: "pasted-20261116060733.png".
 */
export function filesFromPaste(e) {
    const items = Array.from((e && e.clipboardData && e.clipboardData.items) || []);
    const stamp = new Date().toISOString().replace(/[-:T]/g, '').slice(0, 14);

    return items
        .filter(i => i.kind === 'file')
        .map(i => i.getAsFile())
        .filter(Boolean)
        .map((f, n) => {
            if (!f.name || /^image\.\w+$/i.test(f.name)) {
                const ext = (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg').replace('svg+xml', 'svg');
                return new File([f], `pasted-${stamp}${n ? '-' + n : ''}.${ext}`, { type: f.type, lastModified: Date.now() });
            }
            return f;
        });
}

/** A paste aimed at a text field, which must be left alone. */
export function isTextTarget(target) {
    return !!target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

export function pasteShortcutLabel() {
    return (navigator.platform || '').toLowerCase().includes('mac') ? '⌘V' : 'Ctrl+V';
}

/* ------------------------------------------------------------------------------------------
 * Paste into any upload field.
 *
 * FileUpload and the Media page handle a paste themselves. Every other upload area (Home
 * Builder images, invoice logos, …) is a plain <input type="file"> with its own change
 * handler, so this hands the pasted image to that input exactly as if it had been picked:
 * the field's own code, checks and preview then run as usual.
 *
 * The field is the one under the pointer (or focused): the nearest small area around it
 * holding exactly one enabled file input. A page-wide shared input (one picker for many
 * rows) is never reached, so a paste cannot land in the wrong row.
 * ---------------------------------------------------------------------------------------- */

const MAX_DEPTH = 4;

function acceptOk(input, file) {
    const accept = (input.getAttribute('accept') || '').trim().toLowerCase();
    if (!accept || accept === '*' || accept === '*/*') return true;
    const name = (file.name || '').toLowerCase();
    const type = (file.type || '').toLowerCase();
    return accept.split(',').some(raw => {
        const rule = raw.trim();
        if (!rule) return false;
        if (rule.startsWith('.')) return name.endsWith(rule);
        if (rule.endsWith('/*')) return type.startsWith(rule.slice(0, -1));
        return type === rule;
    });
}

function inputNear(el) {
    for (let depth = 0; el && el !== document.body && depth <= MAX_DEPTH; depth++, el = el.parentElement) {
        if (el.matches && el.matches('input[type="file"]')) return el.disabled ? null : el;
        const inputs = el.querySelectorAll ? el.querySelectorAll('input[type="file"]:not([disabled])') : [];
        if (inputs.length === 1) return inputs[0];
        if (inputs.length > 1) return null; // ambiguous: several fields in one area
    }
    return null;
}

export function installGlobalPaste() {
    let hovered = null;
    document.addEventListener('mouseover', e => { hovered = e.target; }, { passive: true });

    window.addEventListener('paste', e => {
        // Already taken by a field that handles paste itself.
        if (e.defaultPrevented) return;
        const target = e.target;
        const isFileInput = target && target.matches && target.matches('input[type="file"]');
        if (!isFileInput && isTextTarget(target)) return;

        const active = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
        const input = inputNear(active) || inputNear(hovered);
        if (!input) return;

        const files = filesFromPaste(e).filter(f => acceptOk(input, f));
        if (!files.length) return;
        e.preventDefault();

        const dt = new DataTransfer();
        (input.multiple ? files : files.slice(0, 1)).forEach(f => dt.items.add(f));
        input.files = dt.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));

        // A brief flash on the field, so the admin sees where the image went.
        const box = input.closest('.form-group, .hb-image-upload, .file-input-div') || input.parentElement;
        if (box) {
            box.classList.add('paste-flash');
            setTimeout(() => box.classList.remove('paste-flash'), 700);
        }
    });
}
