<?php

// Customer / template categories (key => label). The key is stored; add a line here for a new business type.
return [
    'categories' => [
        'school' => 'School',
        'hospital' => 'Hospital',
        'doctor' => "Doctor's chamber",
        'supershop' => 'Supershop',
        'tiles' => 'Tiles',
        'other' => 'Other',
    ],

    // How far a customer is (key => label), set by hand in the inbox. Shown in this order.
    'statuses' => [
        'most_interested' => 'Most interested',
        'interested' => 'Interested',
        'follow_up' => 'Follow up later',
        'demo_done' => 'Demo done',
        'customer' => 'Became customer',
        'not_interested' => 'Not interested',
    ],

    // Where a customer came from (key => label). An ad sets 'ad' by itself; the others are chosen by hand.
    'sources' => [
        'ad' => 'Facebook / Instagram ad',
        'website' => 'Website',
        'facebook_page' => 'Facebook page',
        'phone' => 'Phone call',
        'referral' => 'Referral',
        'other' => 'Other',
    ],
];
