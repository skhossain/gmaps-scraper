import { ref, computed } from 'vue';
import { api } from '@/lib/http';
import { fillTemplate, launchChannel, DEFAULT_MESSAGE } from '@/lib/messaging';

/**
 * Template choice + "open WhatsApp/SMS" for the collector and CRM pages.
 * The app opens straight from the click (so the browser allows the WhatsApp Web tab), and the message
 * is saved as a draft in the CRM log at the same time.
 */
export function useMessaging(initial) {
    const templates = ref(initial.templates || []);
    const settings = ref(initial.settings || {});
    const templateId = ref(templates.value.some((t) => t.id === initial.lastTemplateId) ? initial.lastTemplateId : '');

    const template = computed(() => templates.value.find((t) => t.id === Number(templateId.value)));
    const buildMessage = (business) =>
        fillTemplate(template.value?.body || DEFAULT_MESSAGE, { ...business, company: settings.value.company, contact: settings.value.contact });

    /** Picks up template/setting edits made on the Templates page meanwhile. */
    async function reload() {
        const d = await api('GET', '/api/templates');
        templates.value = d.templates;
        settings.value = d.settings;
        if (templateId.value && !template.value) templateId.value = '';
    }

    function remember() {
        api('POST', '/api/templates/last-used', { id: templateId.value || null }).catch(() => {});
    }

    /** Opens the app and logs a draft. Resolves when the draft is saved. */
    function send(channel, business, text = buildMessage(business)) {
        const saved = api('POST', '/api/messages', { businessId: business.id, channel, body: text }, { keepalive: true });
        launchChannel(channel, business.phone, text, settings.value.whatsappMode);
        remember();
        return saved;
    }

    return { templates, settings, templateId, template, buildMessage, reload, remember, send };
}
