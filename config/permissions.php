<?php

// Every permission a user can be given. Admins implicitly have all of them, and only admins change them.
// 'paid' => true marks actions Meta charges for.
// Same keys as the old Express app, so imported users keep exactly what they had.
return [
    'list' => [
        'collector.run' => ['group' => 'Collector', 'label' => 'Run the Google Maps collector'],
        'businesses.view' => ['group' => 'Collector', 'label' => 'View the business list'],
        'businesses.edit' => ['group' => 'Collector', 'label' => 'Add businesses, activate/deactivate, mark "no WhatsApp"'],
        'businesses.export' => ['group' => 'Collector', 'label' => 'Export CSV'],
        'crm.view' => ['group' => 'CRM', 'label' => 'View CRM (contact history)'],
        'crm.write' => ['group' => 'CRM', 'label' => 'Add notes and log messages'],
        'templates.manage' => ['group' => 'CRM', 'label' => 'Create / edit message templates'],
        // WhatsApp messages. Meta's rule: a reply within 24 hours of the customer's last message ("free window")
        // costs nothing; anything else (templates, bulk) is charged by Meta, so it is a separate permission.
        'inbox.view' => ['group' => 'WhatsApp messages', 'label' => 'View WhatsApp chats and call history'],
        'inbox.send' => ['group' => 'WhatsApp messages', 'label' => 'Reply in the free 24-hour window (text messages)'],
        'inbox.ad_window' => ['group' => 'WhatsApp messages', 'label' => 'Mark a chat as an ad customer (opens the free 7-day ad window by hand)'],
        'inbox.tag' => ['group' => 'WhatsApp messages', 'label' => 'Set or change a chat\'s status, project, business type and source'],
        'inbox.not_interested' => ['group' => 'WhatsApp messages', 'label' => 'Message or call customers marked "Not interested" (chat, files, templates, forwards, bulk, calls)'],
        'inbox.delete' => ['group' => 'WhatsApp messages', 'label' => 'Delete messages from the CRM inbox (the customer still keeps them on WhatsApp)'],
        'ai.teach' => ['group' => 'WhatsApp messages', 'label' => 'Teach the AI reply: save answers as examples, answer the questions it could not'],
        'whatsapp.paid' => ['group' => 'WhatsApp messages', 'label' => 'Send paid messages: templates, outside the 24-hour window', 'paid' => true],
        'bulk.send' => ['group' => 'WhatsApp messages', 'label' => 'Bulk WhatsApp sending + submit templates to Meta (also needs "paid messages")', 'paid' => true],
        // WhatsApp calls: a customer calling us is free; us calling a customer is charged per minute by Meta.
        'calls.receive' => ['group' => 'WhatsApp calls', 'label' => 'Receive WhatsApp calls (free)'],
        'calls.make' => ['group' => 'WhatsApp calls', 'label' => 'Make WhatsApp calls / ask call permission', 'paid' => true],
        'calls.recordings' => ['group' => 'WhatsApp calls', 'label' => 'Listen to call recordings'],
        'logs.view' => ['group' => 'Admin', 'label' => 'View the activity log'],
        'users.manage' => ['group' => 'Admin', 'label' => 'Manage users (add, reset password, delete). Only an admin changes permissions.'],
        'settings.manage' => ['group' => 'Admin', 'label' => 'Change system settings (min delay, backups)'],
    ],

    // What a plain user could do before permissions existed in the old app.
    'default_user' => [
        'collector.run', 'businesses.view', 'businesses.edit', 'businesses.export', 'crm.view', 'crm.write', 'templates.manage',
    ],
];
