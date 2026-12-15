<?php
session_start();
require_once __DIR__ . '/db.php';
header('Content-Type: application/json; charset=UTF-8');

function loginResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    loginResponse(['success' => false, 'message' => 'Please log in through Kynvra.'], 405);
}

$email = strtolower(trim($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($email === '' || $password === '') {
    loginResponse(['success' => false, 'message' => 'Enter your email and password.'], 422);
}

$sql = 'SELECT u.id, u.email, u.password, u.role, u.email_verified,
               p.full_name, p.height, p.weight, p.goal, p.experience, p.coach_focus
        FROM users u
        LEFT JOIN profiles p ON u.id = p.user_id
        WHERE u.email = ?
        LIMIT 1';

$stmt = $conn->prepare($sql);
if (!$stmt) loginResponse(['success' => false, 'message' => 'Database query failed.'], 500);
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user || !password_verify($password, $user['password'])) {
    loginResponse(['success' => false, 'message' => 'Incorrect email or password.'], 401);
}

if ((int) $user['email_verified'] !== 1) {
    loginResponse([
        'success' => false,
        'requires_verification' => true,
        'email' => $user['email'],
        'message' => 'Please verify your email before logging in. Enter your code or request a new one.'
    ], 403);
}

session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['email'] = $user['email'];
$_SESSION['role'] = $user['role'];

loginResponse([
    'success' => true,
    'message' => 'Login successful.',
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
