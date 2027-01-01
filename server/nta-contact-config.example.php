<?php
/**
 * Settings for public/contact.php.
 *
 * Copy this to the web host as nta-contact-config.php, outside every web root,
 * and fill in the secret key there. Beside public_html is right: the script
 * looks one and two folders above the site's web root, so that also covers a
 * site that lives in a folder inside public_html. Never commit the filled in
 * copy.
 */
return [
    // Cloudflare dashboard > Turnstile > your widget > secret key.
    'turnstile_secret' => '',
    // Site names a passed check may come from. Live: ntacpa.com only.
    'hostnames' => ['ntacpa.com'],

    // The full inquiry goes here, and only here.
    'to' => 'contact@ntacpa.com',
    // Sender address. Keep it on ntacpa.com so SPF and DKIM match.
    'from' => 'contact@ntacpa.com',

    // Send through the mailbox above instead of PHP mail(). Fill in the mailbox
    // password here, on the host only. Empty uses mail(). cPanel > Email
    // Accounts > Connect Devices shows the SMTP host and the SSL port.
    'smtp_host' => 'mail.ntacpa.com',
    'smtp_port' => 465,
    'smtp_user' => 'contact@ntacpa.com',
    'smtp_password' => '',

    // One line "new inquiry" notice with no name or message. '' switches it off.
    'alert_to' => 'ntainc@att.net',

    // Attempts allowed per visitor in each window (seconds).
    'rate_max' => 5,
    'rate_window' => 3600,

    // Only for testing with Cloudflare's published test keys. Leave false live.
    'allow_test_keys' => false,
];
