<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/brevo_mail.php';

header('Content-Type: application/json; charset=UTF-8');

function registerResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function issueKynvraOtp(mysqli $conn, int $userId, string $email, string $name): array
{
    // Limit code requests to five per account per hour.
    $limit = $conn->prepare("SELECT COUNT(*) AS total FROM otp_verifications WHERE user_id = ? AND created_at >= (NOW() - INTERVAL 1 HOUR)");
    if (!$limit) {
        return ['success' => false, 'message' => 'Could not check verification request limit.'];
    }
    $limit->bind_param('i', $userId);
    $limit->execute();
    $count = (int) ($limit->get_result()->fetch_assoc()['total'] ?? 0);
    $limit->close();

    if ($count >= 5) {
        return ['success' => false, 'message' => 'Too many code requests. Please try again in one hour.'];
    }

    $otp = (string) random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    // Expire older codes before creating a new code.
    $expireOld = $conn->prepare('UPDATE otp_verifications SET expires_at = NOW() WHERE user_id = ? AND verified_at IS NULL');
    if (!$expireOld) {
        return ['success' => false, 'message' => 'Could not prepare the verification code.'];
    }
    $expireOld->bind_param('i', $userId);
    $expireOld->execute();
    $expireOld->close();

    $insert = $conn->prepare('INSERT INTO otp_verifications (user_id, email, otp_hash, expires_at, attempts) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 0)');
    if (!$insert) {
        return ['success' => false, 'message' => 'Could not save the verification code.'];
    }
    $insert->bind_param('iss', $userId, $email, $otpHash);
    if (!$insert->execute()) {
        $insert->close();
        return ['success' => false, 'message' => 'Could not save the verification code.'];
    }
    $insert->close();

    return sendKynvraOtpEmail($email, $name, $otp);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    registerResponse(['success' => false, 'message' => 'Use the registration form to create an account.'], 405);
}

$action = trim($_POST['action'] ?? 'register');

// The same endpoint also handles the Resend Code button.
if ($action === 'resend_otp') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        registerResponse(['success' => false, 'message' => 'Enter a valid email address.'], 422);
    }

    $stmt = $conn->prepare('SELECT u.id, u.email, u.email_verified, p.full_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.email = ? LIMIT 1');
    if (!$stmt) registerResponse(['success' => false, 'message' => 'Database query failed.'], 500);
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user) registerResponse(['success' => false, 'message' => 'No account was found for this email.'], 404);
    if ((int) $user['email_verified'] === 1) {
        registerResponse(['success' => false, 'message' => 'This email is already verified. Please log in.'], 409);
    }

    $sent = issueKynvraOtp($conn, (int) $user['id'], $user['email'], (string) ($user['full_name'] ?? ''));
    if (!$sent['success']) registerResponse(['success' => false, 'requires_verification' => true, 'message' => $sent['message']], 400);
    registerResponse(['success' => true, 'requires_verification' => true, 'email' => $email, 'message' => 'A new verification code has been sent.']);
}

$email = strtolower(trim($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
$role = trim($_POST['role'] ?? 'member');
$fullName = trim($_POST['full_name'] ?? '');
$height = filter_var($_POST['height'] ?? null, FILTER_VALIDATE_FLOAT);
$weight = filter_var($_POST['weight'] ?? null, FILTER_VALIDATE_FLOAT);
$goal = trim($_POST['goal'] ?? '');
$coachFocus = trim($_POST['coach_focus'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) registerResponse(['success' => false, 'message' => 'Please enter a valid email address.'], 422);
if (strlen($password) < 6) registerResponse(['success' => false, 'message' => 'Password must be at least 6 characters.'], 422);
if (!in_array($role, ['member', 'coach'], true)) registerResponse(['success' => false, 'message' => 'Choose a valid account role.'], 422);
if ($fullName === '') registerResponse(['success' => false, 'message' => 'Please enter your name.'], 422);
if ($height === false || $height < 50 || $height > 250) registerResponse(['success' => false, 'message' => 'Please enter a valid height.'], 422);
if ($weight === false || $weight < 1 || $weight > 500) registerResponse(['success' => false, 'message' => 'Please enter a valid weight.'], 422);
if ($goal === '') registerResponse(['success' => false, 'message' => 'Please choose a goal or coaching specialty.'], 422);

// Do not replace the password or profile of an existing unverified account.
$existingStmt = $conn->prepare('SELECT id, email_verified FROM users WHERE email = ? LIMIT 1');
if (!$existingStmt) registerResponse(['success' => false, 'message' => 'Database query failed.'], 500);
$existingStmt->bind_param('s', $email);
$existingStmt->execute();
$existing = $existingStmt->get_result()->fetch_assoc();
$existingStmt->close();

if ($existing) {
    if ((int) $existing['email_verified'] === 1) {
        registerResponse(['success' => false, 'message' => 'An account with this email already exists. Please log in instead.'], 409);
    }

    $userId = (int) $existing['id'];
    $sent = issueKynvraOtp($conn, $userId, $email, $fullName);
    if (!$sent['success']) {
        registerResponse(['success' => false, 'requires_verification' => true, 'email' => $email, 'message' => $sent['message']], 400);
    }
    registerResponse(['success' => true, 'requires_verification' => true, 'email' => $email, 'message' => 'This account still needs email verification. A new code has been sent.']);
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$conn->begin_transaction();

try {
    $insertUser = $conn->prepare('INSERT INTO users (email, password, role, email_verified) VALUES (?, ?, ?, 0)');
    if (!$insertUser) throw new Exception('Could not prepare account creation.');
    $insertUser->bind_param('sss', $email, $passwordHash, $role);
    if (!$insertUser->execute()) throw new Exception('Could not create the account.');
    $userId = (int) $conn->insert_id;
    $insertUser->close();

    $insertProfile = $conn->prepare('INSERT INTO profiles (user_id, full_name, height, weight, goal, coach_focus) VALUES (?, ?, ?, ?, ?, ?)');
    if (!$insertProfile) throw new Exception('Could not prepare profile creation.');
    $insertProfile->bind_param('isddss', $userId, $fullName, $height, $weight, $goal, $coachFocus);
    if (!$insertProfile->execute()) throw new Exception('Could not save the profile.');
    $insertProfile->close();

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Kynvra registration error: ' . $e->getMessage());
    registerResponse(['success' => false, 'message' => 'Account creation failed. Check the database connection and table structure.'], 500);
}

$sent = issueKynvraOtp($conn, $userId, $email, $fullName);
if (!$sent['success']) {
    registerResponse([
        'success' => false,
        'requires_verification' => true,
        'account_created' => true,
        'email' => $email,
        'message' => 'Your account was created, but the verification email could not be sent. ' . $sent['message'] . ' Check the settings, then use Resend Code.'
    ], 502);
}

registerResponse([
    'success' => true,
    'requires_verification' => true,
    'email' => $email,
    'message' => 'Your account was created. Enter the six-digit code sent to your email.'
]);
