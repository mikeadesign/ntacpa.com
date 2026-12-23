<?php
/**
 * Settings for public/contact.php.
 *
 * Copy this to the web host as nta-contact-config.php, one level ABOVE the web
 * root (for a main domain that is beside public_html, not inside it), and fill
 * in the secret key there. Never commit the filled in copy.
 */
return [
    // Cloudflare dashboard > Turnstile > your widget > secret key.
    'turnstile_secret' => '',

    // The full inquiry goes here, and only here.
    'to' => 'contact@ntacpa.com',
    // Sender address. Keep it on ntacpa.com so SPF and DKIM match.
    'from' => 'contact@ntacpa.com',

    // One line "new inquiry" notice with no name or message. '' switches it off.
    'alert_to' => 'ntainc@att.net',

    // Attempts allowed per visitor in each window (seconds).
    'rate_max' => 5,
    'rate_window' => 3600,

    // Only for testing with Cloudflare's published test keys. Leave false live.
    'allow_test_keys' => false,
];
