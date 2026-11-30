// Opening WhatsApp / SMS with a message prefilled from a template (same rules as the old app).

/** Bangladesh numbers -> international digits (01XXXXXXXXX -> 8801XXXXXXXXX). */
export function waNumber(phone) {
    let d = String(phone).replace(/\D/g, '');
    if (d.startsWith('00')) d = d.slice(2);
    if (d.startsWith('0')) d = '880' + d.slice(1);
    return d;
}

/** Fills {name}, {phone}, ... from `data`; unknown placeholders are left as they are. */
export function fillTemplate(body, data) {
    return String(body).replace(/\{(\w+)\}/g, (m, k) => (k in data ? (data[k] ?? '') : m));
}

/** Placeholders a template can use, with labels for the editor. */
export const TEMPLATE_FIELDS = [
    ['name', 'Business name'], ['phone', 'Phone'], ['address', 'Address'],
    ['business_type', 'Business type'], ['district', 'District'], ['thana', 'Thana'], ['map_url', 'Map link'],
    ['company', 'My company (from settings)'], ['contact', 'My contact (from settings)'],
];

export const DEFAULT_MESSAGE = 'Hello {name}';

/** Opens WhatsApp (app or web) or the SMS app. Call it straight from a click handler so popups are allowed. */
export function launchChannel(channel, phone, text, whatsappMode) {
    if (channel === 'sms') {
        window.location.href = `sms:+${waNumber(phone)}?body=${encodeURIComponent(text)}`;
        return;
    }
    const q = `phone=${waNumber(phone)}&text=${encodeURIComponent(text)}`;
    if (whatsappMode === 'app') window.location.href = 'whatsapp://send?' + q;
    else window.open('https://web.whatsapp.com/send?' + q, 'whatsapp_web');
}
