// Allow-list HTML cleaner for v-html. Same rules as the
// server's App\Support\SafeHtml: listed tags and attributes only, safe link and image
// targets, no event handlers, scripts, frames, forms or embedded objects.
const ALLOWED = new Set(['a', 'b', 'strong', 'i', 'em', 'u', 's', 'span', 'small', 'br', 'sup', 'sub', 'p', 'div',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'hr',
    'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col', 'img', 'figure', 'figcaption']);
const DROP = new Set(['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input',
    'button', 'textarea', 'select', 'option', 'svg', 'math', 'link', 'meta', 'base', 'template', 'noscript']);
const ATTRS = new Set(['href', 'title', 'target', 'rel', 'src', 'alt', 'width', 'height', 'style', 'class',
    'colspan', 'rowspan', 'align', 'dir', 'lang']);

function safeUrl(url, image) {
    const u = String(url || '').replace(/[\u0000- ]+/g, '').toLowerCase();
    if (u === '' || u[0] === '#' || u[0] === '/' || u.startsWith('./') || u.startsWith('../')) return true;
    if (/^(https?:|mailto:|tel:)/.test(u)) return true;
    if (image && /^data:image\/(png|jpe?g|gif|webp);base64,/.test(u)) return true;
    return !/^[a-z][a-z0-9+.-]*:/.test(u);
}

function walk(node) {
    Array.from(node.childNodes).forEach((child) => {
        if (child.nodeType === 8) { child.remove(); return; } // comment
        if (child.nodeType !== 1) return;
        const tag = child.tagName.toLowerCase();
        if (DROP.has(tag)) { child.remove(); return; }
        walk(child);
        if (!ALLOWED.has(tag)) {
            while (child.firstChild) node.insertBefore(child.firstChild, child);
            child.remove();
            return;
        }
        Array.from(child.attributes).forEach((attr) => {
            const name = attr.name.toLowerCase();
            let keep = ATTRS.has(name);
            if (keep && (name === 'href' || name === 'src')) keep = safeUrl(attr.value, name === 'src');
            if (keep && name === 'style') keep = !/url\s*\(|expression\s*\(|@import|javascript:|behavior\s*:/i.test(attr.value);
            if (!keep) child.removeAttribute(attr.name);
        });
        if (tag === 'a' && (child.getAttribute('target') || '').toLowerCase() === '_blank') {
            child.setAttribute('rel', 'noopener noreferrer');
        }
    });
}

export function safeHtml(html) {
    if (html === null || html === undefined) return '';
    const text = String(html);
    if (!/[<&]/.test(text)) return text;
    // A template element's content is inert: nothing in it loads or runs while parsing.
    const tpl = document.createElement('template');
    tpl.innerHTML = text;
    walk(tpl.content);
    const box = document.createElement('div');
    box.appendChild(tpl.content.cloneNode(true));
    return box.innerHTML;
}

export default safeHtml;
