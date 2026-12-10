<?php
require_once __DIR__ . '/admin/auth.php';
require_once __DIR__ . '/admin/form-guard.php';
require_once __DIR__ . '/admin/mailer.php';
require_once __DIR__ . '/admin/email-code.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

header('Content-Type: application/json');
// Must be set on every response, not just the OPTIONS preflight — see
// membership-handler.php for why.
header('Access-Control-Allow-Origin: https://alabamafalcons.org');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(200); exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); echo json_encode(['error'=>'Method not allowed']); exit();
}

$input = file_get_contents('php://input');
$data  = json_decode($input, true);
if (!$data) { http_response_code(400); echo json_encode(['error'=>'Invalid input']); exit(); }

// Honeypot — bots fill this hidden field, real visitors never see it.
// Pretend a code was sent so bots don't learn to avoid the field. Nothing is
// saved or emailed.
if (honeypot_tripped($data)) {
    echo json_encode(['success' => true, 'challengeId' => bin2hex(random_bytes(24)), 'codeLength' => EMAIL_CODE_LENGTH]);
    exit;
}

$pdo = get_pdo();

function s(array $d, string $k, int $max = 255): string { return mb_substr(trim((string)($d[$k] ?? '')), 0, $max); }
function sanitize_hdr(string $v): string { return str_replace(["\r","\n"], '', $v); }

// Two steps, like the other public forms (see admin/email-code.php):
//   1. The form POSTs its fields. We check them and email a code to the
//      address typed. Nothing is saved and no one else is emailed yet.
//   2. The page POSTs { action: 'verify', challengeId, code }. Only then is
//      the submission saved and the officers notified.
// The submission is held in the code's binding (server-side session), so
// step 2 can't swap in different details. Bots that fill the form with
// scraped addresses never see the code, so nothing reaches the General
// Interest list. Added 2026-12-10 after ~90 bot entries.
if (($data['action'] ?? '') === 'verify') {
    $binding = email_code_handle_verify($pdo, 'volunteer_interest', $data, 'info@alabamafalcons.org');
    $sub = $binding['submission'] ?? null;
    if (!is_array($sub)) {
        echo json_encode(['success' => false, 'error' => 'That code has expired. Please submit the form again.']);
        exit;
    }
} else {
    if (rate_limited($pdo, 'volunteer_form')) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Too many submissions from your network. Please try again later or email us directly at info@alabamafalcons.org.']);
        exit;
    }

    $areas_raw = $data['areas'] ?? null;
    $sub = [
        'name'         => s($data, 'name', 150),
        'email'        => s($data, 'email', 254),
        'phone'        => s($data, 'phone', 50),
        'areas'        => is_array($areas_raw)
            ? mb_substr(implode(', ', array_filter(array_map(fn($v) => is_string($v) ? trim($v) : '', $areas_raw))), 0, 255)
            : s($data, 'areas'),
        'availability' => s($data, 'availability'),
        'cadet_info'   => s($data, 'cadetInfo'),
        'comments'     => s($data, 'comments', 2000),
    ];

    if (!$sub['name'] || !$sub['email']) { http_response_code(400); echo json_encode(['error'=>'Name and email are required.']); exit(); }
    if (!filter_var($sub['email'], FILTER_VALIDATE_EMAIL)) { http_response_code(400); echo json_encode(['error'=>'Invalid email address.']); exit(); }

    // Always exits: responds with the challenge id (or a send error).
    email_code_respond_issued($pdo, 'volunteer_interest',
        ['email' => strtolower($sub['email']), 'submission' => $sub],
        $sub['email'], 'finish submitting your volunteer interest form', 'info@alabamafalcons.org');
}

$name         = $sub['name'];
$email        = $sub['email'];
$phone        = $sub['phone'];
$areas        = $sub['areas'];
$availability = $sub['availability'];
$cadet_info   = $sub['cadet_info'];
$comments     = $sub['comments'];

// Save to DB
try {
    $pdo->prepare('INSERT INTO volunteers (name,email,phone,areas,availability,cadet_info,comments) VALUES (?,?,?,?,?,?,?)')
        ->execute([$name,$email,$phone,$areas,$availability,$cadet_info,$comments]);
} catch (Exception $e) {
    error_log('volunteer-handler DB error: '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'A server error occurred. Please try again or email us directly at info@alabamafalcons.org.']);
    exit;
}

// Email notification
$subject  = sanitize_hdr('New Volunteer Interest: ' . $name);
$body     = "USAFA Parents Club of Alabama\nNew Volunteer Interest Submission\n" . str_repeat('─',48) . "\n\n"
           . "Name:         $name\n"
           . "Email:        $email\n"
           . ($phone        ? "Phone:        $phone\n"        : '')
           . ($areas        ? "Areas:        $areas\n"        : '')
           . ($availability ? "Availability: $availability\n" : '')
           . ($cadet_info   ? "Cadet Info:   $cadet_info\n"  : '')
           . ($comments     ? "\nComments:\n$comments\n"      : '')
           . "\n" . str_repeat('─',48) . "\nalabamafalcons.org/admin/";

foreach (['secretary@alabamafalcons.org', 'president@alabamafalcons.org'] as $notify_to) {
    $mail = new PHPMailer(true);
    try {
        configure_smtp_relay($mail);
        $mail->setFrom(CLUB_FROM_EMAIL, CLUB_NAME);
        $mail->addReplyTo($email);
        $mail->addAddress($notify_to);
        $mail->isHTML(false);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->send();
    } catch (PHPMailerException $e) {
        error_log("volunteer-handler: PHPMailer error (notify $notify_to) - " . $mail->ErrorInfo);
    }
}

// Confirmation to volunteer
$conf = "Thank you for your interest in volunteering with the USAFA Parents Club of Alabama!\n\n"
      . "We've received your information and a club officer will be in touch soon.\n\n"
      . "Your submission:\n"
      . "  Areas of interest: " . ($areas ?: 'Not specified') . "\n"
      . "  Availability: " . ($availability ?: 'Not specified') . "\n\n"
      . "Aim High · Fly · Fight · Win\n"
      . "USAFA Parents Club of Alabama\nalabamafalcons.org";
$conf_mail = new PHPMailer(true);
try {
    configure_smtp_relay($conf_mail);
    $conf_mail->setFrom(CLUB_FROM_EMAIL, CLUB_NAME);
    $conf_mail->addAddress($email);
    $conf_mail->isHTML(false);
    $conf_mail->Subject = 'Volunteer Interest Received — USAFA Parents Club of Alabama';
    $conf_mail->Body    = $conf;
    $conf_mail->send();
} catch (PHPMailerException $e) {
    error_log('volunteer-handler: PHPMailer error (confirmation) - ' . $conf_mail->ErrorInfo);
}

http_response_code(200);
echo json_encode(['success'=>true,'message'=>'Thank you! We\'ll be in touch soon.']);
