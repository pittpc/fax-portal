<?php
/*
 * Fax Portal configuration.
 * Copy to config.php (next to this file, outside the web root) and fill in the first section.
 */

return [

    // ------------------------------------------------------------------
    // Server settings: only here, never on the Settings page
    // ------------------------------------------------------------------

    'db' => [
        'host' => 'localhost',
        'name' => 'fax_portal',
        'user' => 'fax_portal',
        'pass' => '',
    ],

    // Where fax PDFs (and secret.key, which encrypts saved passwords and, for clients who have it on, fax documents) are kept.
    // Must be outside the web root and writable by PHP. Back it up with the database.
    'storage_path' => __DIR__ . '/storage',

    // Where secret.key is, if not in the storage folder. With encrypted faxes, keep it apart from them:
    // on HestiaCP, /home/USER/web/fax.example.com/private/secret.key (move the file there first).
    'secret_key_path' => '',

    // qpdf joins the cover page and documents into one PDF (apt install qpdf)
    'qpdf_path' => '/usr/bin/qpdf',

    // Set to the LibreOffice binary (e.g. /usr/bin/soffice) to also accept Word, Excel, text and TIFF files.
    // Leave empty to accept PDF and pictures only.
    'soffice_path' => '',

    // ------------------------------------------------------------------
    // Everything below is set in Admin > Settings once you can sign in.
    // These are only starting values: anything saved there takes priority. The dashboard lists the ones
    // that still have to be filled in.
    // ------------------------------------------------------------------

    'app_name'       => 'Fax Portal',
    'company_name'   => 'Your Company',
    'base_url'       => 'https://fax.example.com',
    'support_email'  => '',
    'support_phone'  => '',
    'timezone'       => 'America/New_York',

    'skyetel' => [
        'sid'           => '',
        'secret'        => '',
        'base_url'      => 'https://api.skyetel.com/v1',
        'number_format' => '11',
        'timezone'      => 'UTC',
    ],

    'mail' => [
        'from_email'  => 'fax@example.com',
        'from_name'   => 'Fax Portal',
        'smtp_host'   => '',
        'smtp_port'   => 587,
        'smtp_secure' => 'tls',
        'smtp_user'   => '',
        'smtp_pass'   => '',
    ],

    // Also email problem alerts (a client's fax machine stopped printing) to this address, a helpdesk for example
    'alerts_email'          => '',

    'max_upload_mb'         => 20,
    'max_pages'             => 100,
    'allow_pdf_attachments' => true,
    'retention_days'        => 0,
    'junk_counts'           => false,
    'session_idle_minutes'  => 120,
    // Two-step sign-in: require it for admins, and how long "Don't ask on this computer" lasts (0 = always ask)
    'two_step_admins'        => false,
    'two_step_remember_days' => 30,
    'trusted_proxies'       => [],
    'trust_this_server'     => true,
    'initial_import_pages'  => 1,
    // Notifications only go to Google, Apple, Mozilla and Microsoft. More services to allow, as 'host' or 'host:port'
    'push_services'         => [],
    'cover_notice'          => 'CONFIDENTIALITY NOTICE: This fax may contain confidential or privileged information intended only for the recipient named above. If you received it in error, please notify the sender by phone and destroy all copies. Any review, use or distribution by anyone else is prohibited.',
];
