<?php
// Copy outside the public document root. Never commit real credentials.
return [
    'origin' => 'https://portal.example.com',
    'database' => [
        'dsn' => 'mysql:host=localhost;dbname=REPLACE_DATABASE;charset=utf8mb4',
        'user' => 'REPLACE_USER',
        'password' => 'REPLACE_PASSWORD',
    ],
    'mail' => [
        'enabled' => true,
        'from' => 'no-reply@example.com',
        'transport' => 'smtp',
        // Set a random 32-byte base64 value in production.
        'key' => 'REPLACE_MAIL_KEY_BASE64',
        // Or set OMNIGO_SMTP_HOST / OMNIGO_SMTP_PORT / OMNIGO_SMTP_USER / OMNIGO_SMTP_SECURE.
        'host' => 'smtp.example.com',
        'port' => 465,
        'username' => 'no-reply@example.com',
        // smtps (465) or tls (587)
        'secure' => 'smtps',
    ],
    'gmail' => [
        'enabled' => false,
        'client_id' => '',
        'client_secret' => '',
        'allowed_email' => '',
        'callback_origin' => 'https://yonetim.omnigoglobal.com',
    ],
    // SHA-256 of a cryptographically random one-time setup code, entered by owner.
    'setup_token_hash' => '',
    // Test only. The CLI worker writes private snapshots, never products or marketplace stock.
    'supplier_xml_test' => [[
        'enabled' => false,
        'mode' => 'test',
        'company' => 0,
        'id' => 'supplier-test',
        'interval' => 900,
        // Local file relative to storage/supplier-xml-test/incoming. For HTTPS use url and host.
        'file' => 'supplier-sample.xml',
        'mapping' => ['record'=>'Product','sku'=>'SKU','barcode'=>'Barcode','quantity'=>'Stock','price'=>'Price'],
    ]],
];
