<?php

return [
    'enabled' => true,
    'test_mode' => true,

    'host' => getenv('ERMS_SMTP_HOST') ?: 'sandbox.smtp.mailtrap.io',
    'port' => (int) (getenv('ERMS_SMTP_PORT') ?: 2525),
    'username' => getenv('ERMS_SMTP_USERNAME') ?: '',
    'password' => getenv('ERMS_SMTP_PASSWORD') ?: '',
    'encryption' => 'tls',

    'from_email' => 'no-reply@example.com',
    'from_name' => 'Sistem Pengurusan Risiko (e-RMS)',

    'test_email' => 'erms-test@example.com',
    'base_url' => 'http://127.0.0.1:8000',
    'timeout' => 10
];
