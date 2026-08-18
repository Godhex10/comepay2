<?php
/**
 * Shared SMTP configuration for PHPMailer-based mail sending.
 *
 * SECURITY: this file contains a real mailbox password. Do not commit it to
 * a public repository, and rotate the password if it is ever exposed
 * (chat log, screenshot, git history, etc).
 */

return [
    'host'       => 'comepayapp.com',
    'port'       => 465,
    'encryption' => 'ssl', // implicit TLS on port 465 — PHPMailer::ENCRYPTION_SMTPS
    'username'   => 'contact@comepayapp.com',
    'password'   => '@ComePay12',
    'from_email' => 'noreply@comepayapp.com',
    'from_name'  => 'ComePay Website',
];
