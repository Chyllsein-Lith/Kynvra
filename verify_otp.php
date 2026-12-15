<?php
session_start();
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=UTF-8');

function verifyResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    verifyResponse(['success' => false, 'message' => 'Use the verification form to submit your code.'], 405);
}

$email = strtolower(trim($_POST['email'] ?? ''));
$otp = trim($_POST['otp'] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\d{6}$/', $otp)) {
    verifyResponse(['success' => false, 'message' => 'Enter a valid email and six-digit verification code.'], 422);
}

$stmt = $conn->prepare("SELECT id, user_id, otp_hash, attempts, (expires_at > NOW()) AS still_valid FROM otp_verifications WHERE email = ? AND verified_at IS NULL ORDER BY id DESC LIMIT 1");
if (!$stmt) verifyResponse(['success' => false, 'message' => 'Database query failed.'], 500);
$stmt->bind_param('s', $email);
$stmt->execute();
$otpRow = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$otpRow) verifyResponse(['success' => false, 'message' => 'No active verification code was found. Use Resend Code to request another one.'], 404);
if ((int) $otpRow['still_valid'] !== 1) verifyResponse(['success' => false, 'message' => 'Your verification code has expired. Use Resend Code to get a new one.'], 410);
if ((int) $otpRow['attempts'] >= 5) verifyResponse(['success' => false, 'message' => 'Too many incorrect attempts. Use Resend Code to get a new code.'], 429);

if (!password_verify($otp, $otpRow['otp_hash'])) {
    $attempt = $conn->prepare('UPDATE otp_verifications SET attempts = attempts + 1 WHERE id = ?');
    if ($attempt) {
        $otpId = (int) $otpRow['id'];
        $attempt->bind_param('i', $otpId);
        $attempt->execute();
        $attempt->close();
    }
    $remaining = max(0, 4 - (int) $otpRow['attempts']);
    verifyResponse(['success' => false, 'message' => 'That code is incorrect. Attempts remaining: ' . $remaining . '.'], 422);
}

$userId = (int) $otpRow['user_id'];
$conn->begin_transaction();
try {
    $markCode = $conn->prepare('UPDATE otp_verifications SET verified_at = NOW() WHERE id = ? AND verified_at IS NULL');
    if (!$markCode) throw new Exception('Could not update the verification record.');
    $otpId = (int) $otpRow['id'];
    $markCode->bind_param('i', $otpId);
    if (!$markCode->execute()) throw new Exception('Could not update the verification record.');
    $markCode->close();

    $markUser = $conn->prepare('UPDATE users SET email_verified = 1 WHERE id = ?');
    if (!$markUser) throw new Exception('Could not verify the account.');
    $markUser->bind_param('i', $userId);
    if (!$markUser->execute()) throw new Exception('Could not verify the account.');
    $markUser->close();

    $expireOthers = $conn->prepare('UPDATE otp_verifications SET expires_at = NOW() WHERE user_id = ? AND id <> ? AND verified_at IS NULL');
    if ($expireOthers) {
        $expireOthers->bind_param('ii', $userId, $otpId);
        $expireOthers->execute();
        $expireOthers->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Kynvra OTP verification error: ' . $e->getMessage());
    verifyResponse(['success' => false, 'message' => 'Could not complete verification. Please try again.'], 500);
}

$userStmt = $conn->prepare('SELECT u.id, u.email, u.role, p.full_name, p.height, p.weight, p.goal, p.experience, p.coach_focus FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1');
if (!$userStmt) verifyResponse(['success' => false, 'message' => 'Your email was verified, but the account details could not be loaded. Please log in.'], 500);
$userStmt->bind_param('i', $userId);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();
$userStmt->close();

if (!$user) verifyResponse(['success' => false, 'message' => 'Your email was verified, but the account could not be loaded. Please log in.'], 500);

session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['email'] = $user['email'];
$_SESSION['role'] = $user['role'];

verifyResponse([
    'success' => true,
    'message' => 'Email verified successfully.',
    'id' => (int) $user['id'],
    'email' => $user['email'],
    'name' => $user['full_name'] ?? '',
    'height' => $user['height'] ?? null,
    'weight' => $user['weight'] ?? null,
    'goal' => $user['goal'] ?? '',
    'experience' => $user['experience'] ?? '',
    'coach_focus' => $user['coach_focus'] ?? '',
    'role' => $user['role']
]);
