<?php
/**
 * ComePay — Agent application handler
 * Receives the modal form and emails agentbanking@comepayapp.com
 *
 * SECURITY: this endpoint receives a BVN. Serve it over HTTPS only.
 *
 * Sends via PHPMailer over a direct SMTP+TLS connection (using PHP's own
 * OpenSSL) rather than the server's local mail()/sendmail — see contact.php
 * for why. Shares the same mail-config.php credentials.
 */

declare(strict_types=1);

require_once __DIR__ . '/phpmailer/src/Exception.php';
require_once __DIR__ . '/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/phpmailer/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Bad request']);
    exit;
}

// ── collect + trim ──
$field = static fn(string $k): string => trim((string)($data[$k] ?? ''));

$ref     = $field('reference');
$name    = $field('fullName');
$phone   = $field('phone');
$email   = $field('email');
$address = $field('address');
$state   = $field('state');
$bvn     = preg_replace('/\D/', '', $field('bvn'));

// ── server-side validation (never trust the browser) ──
$errors = [];

if (mb_strlen($name) < 2)                        $errors[] = 'name';
if (!filter_var($email, FILTER_VALIDATE_EMAIL))  $errors[] = 'email';
if (mb_strlen($address) < 10)                    $errors[] = 'address';
if ($state === '')                               $errors[] = 'state';
if (!preg_match('/^\d{11}$/', $bvn))             $errors[] = 'bvn';

$digits = preg_replace('/\D/', '', $phone);
$phoneOk = (strlen($digits) === 11 && $digits[0] === '0')
        || (strlen($digits) === 13 && str_starts_with($digits, '234'));
if (!$phoneOk)                                   $errors[] = 'phone';

if ($errors) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'fields' => $errors]);
    exit;
}

// ── basic rate limit: max 3 applications per IP per hour ──
$ip    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$store = sys_get_temp_dir() . '/cp_agent_' . md5($ip);
$hits  = file_exists($store) ? (array)json_decode((string)file_get_contents($store), true) : [];
$hits  = array_values(array_filter($hits, static fn($t) => $t > time() - 3600));
if (count($hits) >= 3) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Too many applications. Please try again later.']);
    exit;
}
$hits[] = time();
file_put_contents($store, json_encode($hits));

// ── mask the BVN in the notification email ──
// Sending a full BVN by plain email is a data-protection risk.
// Store it encrypted and let staff look it up in your admin panel instead.
$bvnMasked = substr($bvn, 0, 3) . '******' . substr($bvn, -2);

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$subject = "New agent application — {$name} ({$ref})";
$body = "<html><body style=\"font-family:Arial,sans-serif;color:#111\">"
      . "<h2 style=\"color:#033579\">New ComePay Agent Application</h2>"
      . "<table cellpadding=\"7\" style=\"border-collapse:collapse;font-size:14px\">"
      . "<tr><td><b>Reference</b></td><td>{$esc($ref)}</td></tr>"
      . "<tr><td><b>Full name</b></td><td>{$esc($name)}</td></tr>"
      . "<tr><td><b>Phone</b></td><td>{$esc($phone)}</td></tr>"
      . "<tr><td><b>Email</b></td><td>{$esc($email)}</td></tr>"
      . "<tr><td><b>Address</b></td><td>" . nl2br($esc($address)) . "</td></tr>"
      . "<tr><td><b>State</b></td><td>{$esc($state)}</td></tr>"
      . "<tr><td><b>BVN</b></td><td>{$esc($bvnMasked)} <i>(full BVN in admin panel)</i></td></tr>"
      . "<tr><td><b>Submitted</b></td><td>" . date('d M Y, H:i') . " WAT</td></tr>"
      . "<tr><td><b>IP</b></td><td>{$esc($ip)}</td></tr>"
      . "</table></body></html>";

$cfg  = require __DIR__ . '/mail-config.php';
$sent = false;
$mailError = null;

$mailer = new PHPMailer(true);
try {
    $mailer->isSMTP();
    $mailer->Host       = $cfg['host'];
    $mailer->Port       = $cfg['port'];
    $mailer->SMTPAuth   = true;
    $mailer->Username   = $cfg['username'];
    $mailer->Password   = $cfg['password'];
    $mailer->SMTPSecure = $cfg['encryption']; // 'ssl' (465) or 'tls' (587)

    // Many budget/shared hosts serve mail TLS with a certificate issued for
    // the shared server's hostname, not the customer's own domain — so
    // strict verification fails even though the connection itself is fine.
    $mailer->SMTPOptions = [
        'ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ],
    ];

    $mailer->setFrom($cfg['from_email'], $cfg['from_name']);
    $mailer->addAddress('agentbanking@comepayapp.com');
    $mailer->addReplyTo($email, $name);

    $mailer->isHTML(true);
    $mailer->Subject = $subject;
    $mailer->Body    = $body;

    $mailer->send();
    $sent = true;
} catch (PHPMailerException $e) {
    $mailError = $mailer->ErrorInfo;
    error_log('ComePay agent application mail error: ' . $mailError);
}

// ── also record it so nothing is lost if mail fails ──
// TODO: replace with a real DB insert, and encrypt the BVN column.
$log = __DIR__ . '/agent-applications.log';
file_put_contents(
    $log,
    json_encode([
        'ref' => $ref, 'name' => $name, 'phone' => $phone, 'email' => $email,
        'address' => $address, 'state' => $state, 'bvn' => $bvn,
        'at' => date('c'), 'ip' => $ip, 'mailed' => $sent, 'mailError' => $mailError,
    ]) . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

echo json_encode(['ok' => true, 'reference' => $ref]);
