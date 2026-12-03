<?php

return [
    'email' => env('PUBLIC_CONTACT_EMAIL'),
    'phone' => env('PUBLIC_CONTACT_PHONE'),
    'whatsapp' => env('PUBLIC_CONTACT_WHATSAPP'),
    'location' => env('PUBLIC_CONTACT_LOCATION'),
    'industries' => [
        'retail' => 'Retail, supermarket & general store',
        'pharmacy' => 'Pharmacy & healthcare',
        'restaurant' => 'Restaurant, bar & hospitality',
        'hotel' => 'Hotel, resort & lodging',
        'wholesale' => 'Wholesale & distribution',
        'salon' => 'Salon, spa & barbershop',
        'fuel-station' => 'Fuel station & forecourt',
        'gym-fitness' => 'Gym & fitness studio',
        'printing-branding' => 'Printing & branding',
        'agrovet' => 'Agrovet & farm supplies',
        'auto-garage' => 'Auto garage & repair shop',
        'car-hire-fleet' => 'Car hire & fleet',
        'parcel-delivery' => 'Parcel delivery & courier',
        'other' => 'Other business',
    ],
];
