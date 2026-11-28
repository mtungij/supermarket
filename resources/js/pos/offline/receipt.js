/**
 * Offline receipt (58/80 mm), printed without the network through a hidden
 * iframe (srcdoc). It never shows a server sale number: only the local
 * reference, and it is always marked PENDING SYNC.
 */
import { t, dateTime } from './i18n';
import * as D from './decimal';

const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** The status line printed on the receipt: never claims more than the server confirmed. */
function banner(record) {
    const srv = record.sync?.server;
    if (record.status === 'synced' && srv?.sale_number) {
        return { title: t('r_synced', { ref: srv.sale_number }), sub: t('r_synced_sub', { time: dateTime(srv.recorded_at) }), synced: true };
    }
    if (record.status === 'needs_review') return { title: t('r_review'), sub: t('r_review_sub') };
    if (record.status === 'rejected') return { title: t('r_not_recorded'), sub: t('r_not_recorded_sub') };
    return { title: t('r_pending'), sub: t('r_pending_sub') };
}

export function html(record, settings, width = 80) {
    const s = record.sale;
    const b = banner(record);
    const r = settings.receipt || {};
    const w = width === 58 ? 58 : 80;
    const row = (a, b, cls = '') => `<div class="row ${cls}"><span>${a}</span><span>${b}</span></div>`;
    const items = s.lines.map((l) => `<div class="item"><div>${esc(l.name)}</div>
        ${row(`${esc(D.trim(l.quantity))} ${esc(l.unit_name)} × ${esc(D.format(l.unit_price))}`, esc(D.format(l.total)))}
        ${D.isPositive(l.discount) ? row(esc(t('r_discount')), `−${esc(D.format(l.discount))}`, 'muted') : ''}</div>`).join('');

    return `<!doctype html><html lang="${esc(document.documentElement.lang)}"><head><meta charset="utf-8"><title>${esc(s.local_ref)}</title><style>
        @page { size: ${w}mm auto; margin: 0; }
        * { box-sizing: border-box; } html, body { margin: 0; background: #fff; color: #000; }
        body { font: ${w === 58 ? '11px' : '12px'}/1.35 ui-monospace, "DejaVu Sans Mono", Menlo, Consolas, monospace; }
        .receipt { width: ${w}mm; padding: 3mm ${w === 58 ? '2mm' : '3mm'}; margin: 0 auto; overflow-wrap: anywhere; }
        .center { text-align: center; } .bold { font-weight: 700; } .big { font-size: 1.35em; } .muted { font-size: .9em; }
        .row { display: flex; justify-content: space-between; gap: 2mm; } .row > :last-child { text-align: right; white-space: nowrap; }
        .rule { border-top: 1px dashed #000; margin: 2mm 0; } .item { margin: 1mm 0; }
        .pending { border: 2px solid #000; padding: 1.5mm; margin: 2mm 0; text-align: center; font-weight: 700; }
    </style></head><body><div class="receipt" data-offline-receipt>
        <div class="center muted">ShopPilot POS</div>
        <div class="center"><div class="bold big">${esc(r.company || s.company_name)}</div><div>${esc(r.branch || s.branch_name)}</div>
            ${r.address ? `<div class="muted">${esc(r.address)}</div>` : ''}
            <div class="muted">${esc([r.phone, r.email].filter(Boolean).join(' · '))}</div></div>
        <div class="pending" data-pending-banner data-receipt-status="${esc(record.status)}">${esc(b.title)}<br><span class="muted">${esc(b.sub)}</span></div>
        ${b.synced ? `<div class="center muted">${esc(t('r_copy_of', { ref: s.local_ref }))}</div>` : ''}
        ${row(esc(t('r_ref')), `<span class="bold">${esc(s.local_ref)}</span>`)}
        ${row(esc(t('r_date')), esc(dateTime(s.created_at, settings.timezone)))}
        ${row(esc(t('cashier')), esc(s.cashier_name))}
        ${row(esc(t('r_register')), esc(s.device_name))}
        <div class="rule"></div>${items}<div class="rule"></div>
        ${row(esc(t('r_subtotal')), esc(D.format(s.totals.subtotal)))}
        ${D.isPositive(s.totals.discount) ? row(esc(t('r_discount')), `−${esc(D.format(s.totals.discount))}`) : ''}
        ${D.isPositive(s.totals.tax) ? row(esc(s.prices_include_tax ? t('r_vat_incl') : t('r_vat')), esc(D.format(s.totals.tax))) : ''}
        ${row(esc(t('r_total')), `${esc(s.currency)} ${esc(D.format(s.totals.total))}`, 'bold big')}
        <div class="rule"></div>
        ${row(esc(t('r_cash')), esc(D.format(s.payment.tendered)))}
        ${row(esc(t('r_change')), esc(D.format(s.payment.change)), 'bold')}
        <div class="rule"></div>
        <div class="pending">${esc(b.title)}</div>
        <div class="center">${esc(r.footer || '')}</div>
        <div class="center muted">${esc(s.client_uuid)}</div>
    </div></body></html>`;
}

/** Print with no network: hidden iframe, srcdoc, print on load. */
export function print(record, settings, width) {
    document.getElementById('offline-receipt-frame')?.remove();
    const frame = document.createElement('iframe');
    frame.id = 'offline-receipt-frame';
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
    frame.addEventListener('load', () => { try { frame.contentWindow.focus(); frame.contentWindow.print(); } catch (_) { /* printing blocked */ } }, { once: true });
    frame.srcdoc = html(record, settings, width);
    document.body.appendChild(frame);
    return frame;
}
