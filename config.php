<?php
return [
    'site_name' => 'Бурение скважин Ростов-на-Дону',
    'recipient_email' => 'info@rostovbur.ru',
    'from_email' => 'no-reply@rostovbur.ru',
    'mail_subject' => 'Новая заявка с сайта',

    'smartcaptcha_enabled' => true,
    'smartcaptcha_secret_key' => '',

    'lead_storage_path' => __DIR__ . '/leads/leads.sqlite',
    'lead_csv_path' => __DIR__ . '/leads/leads.csv',
    'lead_log_path' => __DIR__ . '/leads/lead-errors.log',
    'min_submit_seconds' => 3,
    'max_message_length' => 2000,
];