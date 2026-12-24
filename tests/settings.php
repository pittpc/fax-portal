<?php
/* The config.php the tests run with. tests/run.sh fills in the database. */

return [
    'app_name'       => 'PittPC Fax',
    'company_name'   => 'PittPC',
    'base_url'       => 'http://127.0.0.1:18080',
    'support_email'  => 'support@pittpc.com',
    'support_phone'  => '',
    'timezone'       => 'America/New_York',

    'db' => ['host' => '@HOST@', 'name' => '@DB@', 'user' => 'fax_tests', 'pass' => '@PASS@'],

    // tests/mock_skyetel.php
    'skyetel' => [
        'sid'           => 'testsid',
        'secret'        => 'testsecret',
        'base_url'      => 'http://127.0.0.1:18090/v1',
        'number_format' => '11',
        'timezone'      => 'UTC',
    ],

    // Kept in the work folder's mail/, never sent
    'mail' => [
        'from_email'  => 'fax@pittpc.com',
        'from_name'   => 'PittPC Fax',
        'smtp_host'   => '127.0.0.1',
        'smtp_port'   => 18025,
        'smtp_secure' => '',
        'smtp_user'   => '',
        'smtp_pass'   => '',
    ],

    'storage_path' => __DIR__ . '/storage',
    'qpdf_path'    => '/usr/bin/qpdf',
    'soffice_path' => '/usr/bin/soffice',

    'max_upload_mb'         => 20,
    'max_pages'             => 100,
    'allow_pdf_attachments' => true,
    'retention_days'        => 0,
    'session_idle_minutes'  => 120,
    'initial_import_pages'  => 1,
    'cover_notice'          => 'CONFIDENTIALITY NOTICE: This fax may contain confidential or privileged information intended only for the recipient named above. If you received it in error, please notify the sender by phone and destroy all copies. Any review, use or distribution by anyone else is prohibited.',

    // tests/push_service.py
    'push_services' => ['localhost:18096'],
];
