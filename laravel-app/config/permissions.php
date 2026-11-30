<?php

// Every permission a user can be given. Admins implicitly have all of them.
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
        'inbox.view' => ['group' => 'WhatsApp', 'label' => 'View WhatsApp chats and call history'],
        'inbox.send' => ['group' => 'WhatsApp', 'label' => 'Send WhatsApp messages (API)'],
        'calls.receive' => ['group' => 'WhatsApp', 'label' => 'Receive WhatsApp calls'],
        'calls.make' => ['group' => 'WhatsApp', 'label' => 'Make WhatsApp calls / ask call permission'],
        'calls.recordings' => ['group' => 'WhatsApp', 'label' => 'Listen to call recordings'],
        'bulk.send' => ['group' => 'WhatsApp', 'label' => 'Bulk WhatsApp sending + Meta templates'],
        'logs.view' => ['group' => 'Admin', 'label' => 'View the activity log'],
        'users.manage' => ['group' => 'Admin', 'label' => 'Manage users and permissions'],
        'settings.manage' => ['group' => 'Admin', 'label' => 'Change system settings (min delay, backups)'],
    ],

    // What a plain user could do before permissions existed in the old app.
    'default_user' => [
        'collector.run', 'businesses.view', 'businesses.edit', 'businesses.export', 'crm.view', 'crm.write', 'templates.manage',
    ],
];
