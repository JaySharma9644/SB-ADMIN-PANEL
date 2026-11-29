/**
 * Table export: one sheet of rows to CSV, Excel, PDF, print or the clipboard.
 *
 * Every exporter takes the same shape, so a datatable and a card listing share them:
 *   { title: 'Customers', headers: ['Name', 'Email'], rows: [['Ann', 'a@x.io'], ...] }
 * Cells are plain strings; a line break inside a cell is kept.
 *
 * Excel and PDF libraries are loaded only when someone picks that format, so the
 * admin bundle does not carry them on every page.
 */

// Under window.baseUrl, so an install in a sub-folder still finds them.
const fontUrl = name => String(window.baseUrl || '').replace(/\/+$/, '') + '/assets/fonts/export/' + name;
const FONT_REGULAR = fontUrl('NotoSans-Regular.ttf');
const FONT_BOLD = fontUrl('NotoSans-Bold.ttf');

/** Safe file name from a title, with today's date: "customers-2026-11-14". */
export function exportFileName(title) {
    const base = String(title || 'export')
        .toLowerCase()
        .normalize('NFKD')
        .replace(/[^\p{L}\p{N}]+/gu, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60) || 'export';
    const d = new Date();
    const pad = n => String(n).padStart(2, '0');
    return `${base}-${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function download(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/*
 * A cell a spreadsheet would run as a formula (=, +, -, @, tab, CR) is prefixed with an
 * apostrophe. A customer name such as =HYPERLINK(...) must stay text when the admin opens
 * the file. Plain negative numbers are left alone so amounts still read as numbers.
 */
function neutralise(value) {
    const s = value == null ? '' : String(value);
    if (/^[=+\-@\t\r]/.test(s) && !/^-?\d[\d,]*(\.\d+)?$/.test(s)) {
        return "'" + s;
    }
    return s;
}

export function toCsv({ title, headers, rows }) {
    const esc = v => {
        const s = neutralise(v);
        return /[",\n\r]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    };
    const lines = [headers.map(esc).join(',')].concat(rows.map(r => r.map(esc).join(',')));
    // BOM so Excel opens UTF-8 (₹, accents, non-Latin names) correctly.
    download(new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }), exportFileName(title) + '.csv');
}

export async function toExcel({ title, headers, rows }) {
    const mod = await import('exceljs');
    const ExcelJS = mod.default || mod;
    const wb = new ExcelJS.Workbook();
    const ws = wb.addWorksheet(String(title || 'Sheet').replace(/[\\/?*[\]:]/g, ' ').slice(0, 31) || 'Sheet');
    ws.addRow(headers);
    rows.forEach(r => ws.addRow(r.map(neutralise)));
    const head = ws.getRow(1);
    head.font = { bold: true };
    head.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF1F4F9' } };
    ws.views = [{ state: 'frozen', ySplit: 1 }];
    headers.forEach((h, i) => {
        const longest = rows.reduce((m, r) => {
            const lines = String(r[i] ?? '').split('\n');
            return Math.max(m, ...lines.map(l => l.length));
        }, String(h).length);
        const col = ws.getColumn(i + 1);
        col.width = Math.min(60, Math.max(10, longest + 2));
        col.alignment = { vertical: 'top', wrapText: true };
    });
    const buf = await wb.xlsx.writeBuffer();
    download(new Blob([buf], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), exportFileName(title) + '.xlsx');
}

async function fontBase64(url) {
    const res = await fetch(url);
    if (!res.ok) throw new Error('font');
    const bytes = new Uint8Array(await res.arrayBuffer());
    let bin = '';
    for (let i = 0; i < bytes.length; i += 0x8000) {
        bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    }
    return btoa(bin);
}

export async function toPdf({ title, headers, rows }) {
    const [{ jsPDF }, autoTableMod] = await Promise.all([import('jspdf'), import('jspdf-autotable')]);
    const autoTable = autoTableMod.default || autoTableMod.autoTable;
    // Landscape once a table is wide; the page then fits more columns legibly.
    const doc = new jsPDF({ orientation: headers.length > 5 ? 'landscape' : 'portrait', unit: 'pt', format: 'a4' });

    // The built-in PDF fonts are Latin-1 only, so ₹ and most names outside Western Europe
    // would print as garbage. Noto Sans covers Latin, Greek, Cyrillic and currency signs.
    let font = 'helvetica';
    try {
        const [regular, bold] = await Promise.all([fontBase64(FONT_REGULAR), fontBase64(FONT_BOLD)]);
        doc.addFileToVFS('NotoSans-Regular.ttf', regular);
        doc.addFont('NotoSans-Regular.ttf', 'NotoSans', 'normal');
        doc.addFileToVFS('NotoSans-Bold.ttf', bold);
        doc.addFont('NotoSans-Bold.ttf', 'NotoSans', 'bold');
        font = 'NotoSans';
    } catch (e) {
        // Fall back to the built-in font rather than fail the export.
    }

    doc.setFont(font, 'bold');
    doc.setFontSize(13);
    doc.text(String(title || ''), 40, 36);
    doc.setFont(font, 'normal');
    doc.setFontSize(8);
    doc.setTextColor(120);
    doc.text(new Date().toLocaleString(), 40, 50);

    autoTable(doc, {
        head: [headers],
        body: rows,
        startY: 60,
        margin: { left: 40, right: 40 },
        styles: { font, fontSize: 8, cellPadding: 4, overflow: 'linebreak', valign: 'top' },
        headStyles: { font, fontStyle: 'bold', fillColor: [241, 244, 249], textColor: [37, 57, 111] },
        alternateRowStyles: { fillColor: [250, 251, 253] },
    });
    doc.save(exportFileName(title) + '.pdf');
}

const escHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export function toPrint({ title, headers, rows }) {
    const dir = document.documentElement.getAttribute('dir') || 'ltr';
    const html = `<!doctype html><html dir="${escHtml(dir)}"><head><meta charset="utf-8"><title>${escHtml(title)}</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1f2937;margin:24px}
h1{font-size:18px;margin:0 0 4px}.meta{font-size:11px;color:#6b7280;margin-bottom:14px}
table{width:100%;border-collapse:collapse;font-size:11px}
th,td{border:1px solid #e5e7eb;padding:5px 7px;text-align:start;vertical-align:top;white-space:pre-line}
th{background:#f1f4f9;color:#25396f}tr:nth-child(even) td{background:#fafbfd}
thead{display:table-header-group}tr{page-break-inside:avoid}
</style></head><body><h1>${escHtml(title)}</h1><div class="meta">${escHtml(new Date().toLocaleString())} · ${rows.length}</div>
<table><thead><tr>${headers.map(h => `<th>${escHtml(h)}</th>`).join('')}</tr></thead>
<tbody>${rows.map(r => `<tr>${r.map(c => `<td>${escHtml(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></body></html>`;

    // A hidden frame, not a pop-up: pop-up blockers do not get in the way.
    const frame = document.createElement('iframe');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
    document.body.appendChild(frame);
    const doc = frame.contentWindow.document;
    doc.open();
    doc.write(html);
    doc.close();
    setTimeout(() => {
        frame.contentWindow.focus();
        frame.contentWindow.print();
        setTimeout(() => frame.remove(), 1000);
    }, 250);
}

export async function toClipboard({ headers, rows }) {
    // Tab-separated, so it pastes into Excel / Sheets as columns. Tabs and line breaks
    // inside a cell would split it, so they become spaces here.
    const clean = v => String(v ?? '').replace(/[\t\r\n]+/g, ' ');
    const text = [headers.map(clean).join('\t')].concat(rows.map(r => r.map(clean).join('\t'))).join('\n');
    if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        return;
    }
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
    document.body.appendChild(ta);
    ta.select();
    document.execCommand('copy');
    ta.remove();
}

export const EXPORTERS = { excel: toExcel, csv: toCsv, pdf: toPdf, print: toPrint, copy: toClipboard };

/**
 * Card listings have no table to read, so they describe their columns:
 *   [{ label: 'Name', value: item => item.name }, ...]
 */
export function sheetFromColumns(title, columns, items) {
    return {
        title,
        headers: columns.map(c => c.label),
        rows: (items || []).map(item => columns.map(c => {
            const v = typeof c.value === 'function' ? c.value(item) : item?.[c.value];
            return v == null ? '' : String(v);
        })),
    };
}
