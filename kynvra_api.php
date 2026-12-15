
<?php
/* Kynvra API — uses the existing kynvra database and PHP session. */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/db.php';
$conn->set_charset('utf8mb4');


/* =========================
   HELPER FUNCTIONS
========================= */

function api_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function api_input(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);

    return is_array($json) ? $json : $_POST;
}

function api_user(): array {
    if (empty($_SESSION['user_id'])) {
        api_out([
            'success' => false,
            'message' => 'Please log in first.'
        ], 401);
    }

    return [
        'id' => (int) $_SESSION['user_id'],
        'email' => (string) ($_SESSION['email'] ?? ''),
        'role' => (string) ($_SESSION['role'] ?? '')
    ];
}

function api_require_role(array $user, string $role): void {
    if ($user['role'] !== $role) {
        api_out([
            'success' => false,
            'message' => 'You do not have permission to perform this action.'
        ], 403);
    }
}

function api_assigned_pair(
    mysqli $conn,
    int $coachId,
    int $clientId
): bool {

    $st = $conn->prepare("
        SELECT 1
        FROM coach_clients cc
        JOIN users c ON c.id = cc.coach_id
        JOIN users m ON m.id = cc.client_id
        WHERE cc.coach_id = ?
          AND cc.client_id = ?
          AND c.role = 'coach'
          AND m.role = 'member'
        LIMIT 1
    ");

    if (!$st) {
        api_out([
            'success' => false,
            'message' => 'Could not verify coach-client assignment.'
        ], 500);
    }

    $st->bind_param('ii', $coachId, $clientId);
    $st->execute();

    return (bool) $st->get_result()->fetch_row();
}

function api_valid_date($value): ?string {
    if ($value === null || $value === '') {
        return null;
    }

    $date = DateTime::createFromFormat('Y-m-d', (string) $value);

    return (
        $date && $date->format('Y-m-d') === (string) $value
    ) ? (string) $value : null;
}


/* =========================
   INITIALIZATION
========================= */

$action = (string) ($_GET['action'] ?? '');
$input = api_input();

/* =====================================
   KYNVRA API REQUEST LOGGING
===================================== */

register_shutdown_function(function () use ($conn, $action) {

    $method = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';

    $endpoint = basename(
        $_SERVER['PHP_SELF'] ?? 'kynvra_api.php'
    );

    $userId = isset($_SESSION['user_id'])
        ? (int) $_SESSION['user_id']
        : null;

    $status = http_response_code();

    if (!$status) {
        $status = 200;
    }

    $stmt = $conn->prepare("
        INSERT INTO api_request_logs
        (
            user_id,
            request_method,
            endpoint,
            action,
            status_code
        )
        VALUES (?, ?, ?, ?, ?)
    ");

    if ($stmt) {
        $stmt->bind_param(
            'isssi',
            $userId,
            $method,
            $endpoint,
            $action,
            $status
        );

        $stmt->execute();
        $stmt->close();
    }
});

/* =====================================
   AUTHENTICATION
===================================== */

$user = api_user();


/* =========================
   API ACTIONS
========================= */

try {

    switch ($action) {


        /* =========================
           GET LOGGED-IN USER
        ========================= */

        case 'me': {

            $st = $conn->prepare("
                SELECT
                    u.id,
                    u.email,
                    u.role,
                    p.full_name,
                    p.height,
                    p.weight,
                    p.goal,
                    p.experience,
                    p.gender,
                    p.age,
                    p.coach_focus,
                    p.coach_experience,
                    p.coach_availability,
                    p.coach_bio,
                    p.coach_style
                FROM users u
                LEFT JOIN profiles p ON p.user_id = u.id
                WHERE u.id = ?
                LIMIT 1
            ");

            $st->bind_param('i', $user['id']);
            $st->execute();

            $row = $st->get_result()->fetch_assoc();

            api_out([
                'success' => true,
                'user' => $row
            ]);
        }


        /* =========================
           GET COACHES
        ========================= */

        case 'coaches': {

            $rs = $conn->query("
                SELECT
                    u.id,
                    u.email,
                    COALESCE(
                        NULLIF(p.full_name, ''),
                        SUBSTRING_INDEX(u.email, '@', 1)
                    ) AS name,
                    p.goal,
                    p.coach_focus,
                    p.coach_experience,
                    p.coach_availability,
                    p.coach_bio,
                    p.coach_style
                FROM users u
                LEFT JOIN profiles p ON p.user_id = u.id
                WHERE u.role = 'coach'
                ORDER BY name
            ");

            api_out([
                'success' => true,
                'coaches' => $rs->fetch_all(MYSQLI_ASSOC)
            ]);
        }


        /* =========================
           GET COACH'S CLIENTS
        ========================= */

        case 'clients': {

            api_require_role($user, 'coach');

            $st = $conn->prepare("
                SELECT
                    u.id,
                    u.email,
                    COALESCE(
                        NULLIF(p.full_name, ''),
                        SUBSTRING_INDEX(u.email, '@', 1)
                    ) AS name,
                    p.goal
                FROM coach_clients cc
                JOIN users u ON u.id = cc.client_id
                LEFT JOIN profiles p ON p.user_id = u.id
                WHERE cc.coach_id = ?
                  AND u.role = 'member'
                ORDER BY name
            ");

            $st->bind_param('i', $user['id']);
            $st->execute();

            api_out([
                'success' => true,
                'clients' => $st->get_result()->fetch_all(MYSQLI_ASSOC)
            ]);
        }


        /* =========================
           ASSIGN COACH
        ========================= */

        case 'assign': {

            api_require_role($user, 'member');

            $coachId = (int) ($input['coach_id'] ?? 0);

            if ($coachId < 1) {
                api_out([
                    'success' => false,
                    'message' => 'Choose a valid coach.'
                ], 400);
            }

            $st = $conn->prepare("
                SELECT id
                FROM users
                WHERE id = ?
                  AND role = 'coach'
                LIMIT 1
            ");

            $st->bind_param('i', $coachId);
            $st->execute();

            if (!$st->get_result()->fetch_row()) {
                api_out([
                    'success' => false,
                    'message' => 'Coach account was not found.'
                ], 404);
            }

            $st = $conn->prepare("
                INSERT INTO coach_clients (client_id, coach_id)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE
                    coach_id = VALUES(coach_id),
                    updated_at = CURRENT_TIMESTAMP
            ");

            $st->bind_param('ii', $user['id'], $coachId);
            $st->execute();

            api_out([
                'success' => true,
                'message' => 'Coach assigned successfully.'
            ]);
        }


        /* =========================
           UPDATE COACH PROFILE
        ========================= */

        case 'profile': {

            api_require_role($user, 'coach');

            $focus = trim((string) ($input['focus'] ?? 'General Fitness'));
            $experience = trim((string) ($input['experience'] ?? 'Not specified'));
            $availability = trim((string) ($input['availability'] ?? 'By appointment'));
            $bio = trim((string) ($input['bio'] ?? ''));
            $style = trim((string) ($input['style'] ?? 'Supportive and goal-focused'));

            $st = $conn->prepare("
                UPDATE profiles
                SET
                    coach_focus = ?,
                    coach_experience = ?,
                    coach_availability = ?,
                    coach_bio = ?,
                    coach_style = ?
                WHERE user_id = ?
            ");

            $st->bind_param(
                'sssssi',
                $focus,
                $experience,
                $availability,
                $bio,
                $style,
                $user['id']
            );

            $st->execute();

            api_out([
                'success' => true,
                'message' => 'Coach profile updated.'
            ]);
        }


        /* =========================
           GET MESSAGES
        ========================= */

        case 'messages': {

            $a = (int) ($_GET['a'] ?? 0);
            $b = (int) ($_GET['b'] ?? 0);

            if (
                !$a ||
                !$b ||
                ($user['id'] !== $a && $user['id'] !== $b)
            ) {
                api_out([
                    'success' => false,
                    'message' => 'Invalid conversation.'
                ], 403);
            }

            $other = $user['id'] === $a ? $b : $a;

            $pair = $conn->prepare("
                SELECT id, role
                FROM users
                WHERE id IN (?, ?)
            ");

            $pair->bind_param('ii', $a, $b);
            $pair->execute();

            $roles = [];
            $rr = $pair->get_result();

            while ($r = $rr->fetch_assoc()) {
                $roles[(int) $r['id']] = $r['role'];
            }

            if (count($roles) !== 2) {
                api_out([
                    'success' => false,
                    'message' => 'Conversation user not found.'
                ], 404);
            }

            $coachId = $roles[$a] === 'coach' ? $a : $b;
            $clientId = $roles[$a] === 'member' ? $a : $b;

            if (!api_assigned_pair($conn, $coachId, $clientId)) {
                api_out([
                    'success' => false,
                    'message' => 'These accounts are not assigned to each other.'
                ], 403);
            }

            $st = $conn->prepare("
                SELECT
                    m.id,
                    m.sender_id,
                    m.receiver_id,
                    m.message,
                    m.message_type,
                    m.ref_id,
                    m.is_read,
                    m.created_at,
                    COALESCE(wp.name, np.name) AS plan_name,
                    COALESCE(wp.description, np.description) AS plan_description
                FROM messages m
                LEFT JOIN workout_programs wp
                    ON m.message_type = 'workout_plan'
                    AND wp.id = m.ref_id
                LEFT JOIN nutrition_programs np
                    ON m.message_type = 'nutrition_plan'
                    AND np.id = m.ref_id
                WHERE
                    (m.sender_id = ? AND m.receiver_id = ?)
                    OR
                    (m.sender_id = ? AND m.receiver_id = ?)
                ORDER BY m.created_at ASC, m.id ASC
            ");

            $st->bind_param('iiii', $a, $b, $b, $a);
            $st->execute();

            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

            $read = $conn->prepare("
                UPDATE messages
                SET is_read = 1
                WHERE sender_id = ?
                  AND receiver_id = ?
                  AND is_read = 0
            ");

            $read->bind_param('ii', $other, $user['id']);
            $read->execute();

            api_out([
                'success' => true,
                'messages' => $rows
            ]);
        }


        /* =========================
           SEND MESSAGE
        ========================= */

        case 'send': {

            $receiver = (int) ($input['receiver_id'] ?? 0);
            $message = trim((string) ($input['message'] ?? ''));

            if (
                $receiver < 1 ||
                $message === '' ||
                strlen($message) > 8000
            ) {
                api_out([
                    'success' => false,
                    'message' => 'Enter a valid message.'
                ], 400);
            }

            $st = $conn->prepare("
                SELECT id, role
                FROM users
                WHERE id IN (?, ?)
            ");

            $st->bind_param('ii', $user['id'], $receiver);
            $st->execute();

            $roles = [];
            $rs = $st->get_result();

            while ($r = $rs->fetch_assoc()) {
                $roles[(int) $r['id']] = $r['role'];
            }

            if (count($roles) !== 2) {
                api_out([
                    'success' => false,
                    'message' => 'Recipient not found.'
                ], 404);
            }

            $coachId = $roles[$user['id']] === 'coach'
                ? $user['id']
                : $receiver;

            $clientId = $roles[$user['id']] === 'member'
                ? $user['id']
                : $receiver;

            if (!api_assigned_pair($conn, $coachId, $clientId)) {
                api_out([
                    'success' => false,
                    'message' => 'You can only message your assigned coach or client.'
                ], 403);
            }

            $st = $conn->prepare("
                INSERT INTO messages
                    (sender_id, receiver_id, message, message_type, ref_id)
                VALUES (?, ?, ?, 'text', NULL)
            ");

            $st->bind_param('iis', $user['id'], $receiver, $message);
            $st->execute();

            api_out([
                'success' => true,
                'message' => 'Message sent.',
                'id' => $st->insert_id
            ]);
        }


        /* =========================
           COACH SENDS WORKOUT
           OR NUTRITION PLAN
        ========================= */

        case 'save_plan': {

            api_require_role($user, 'coach');

            $type = (string) ($input['type'] ?? '');
            $clientId = (int) ($input['client_id'] ?? 0);
            $plan = $input['plan'] ?? null;

            if (
                !in_array($type, ['workout', 'nutrition'], true) ||
                $clientId < 1 ||
                !is_array($plan)
            ) {
                api_out([
                    'success' => false,
                    'message' => 'Invalid plan information.'
                ], 400);
            }

            if (!api_assigned_pair($conn, $user['id'], $clientId)) {
                api_out([
                    'success' => false,
                    'message' => 'You can only send plans to your assigned clients.'
                ], 403);
            }

            $name = trim((string) ($plan['name'] ?? ''));

            if ($name === '') {
                api_out([
                    'success' => false,
                    'message' => 'Plan name is required.'
                ], 400);
            }

            $description = trim((string) ($plan['description'] ?? ''));
            $goal = trim((string) ($plan['goal'] ?? ''));

            $start = api_valid_date($plan['start_date'] ?? null);
            $end = api_valid_date($plan['end_date'] ?? null);

            if (($plan['start_date'] ?? '') !== '' && $start === null) {
                api_out([
                    'success' => false,
                    'message' => 'Start date must use YYYY-MM-DD.'
                ], 400);
            }

            if (($plan['end_date'] ?? '') !== '' && $end === null) {
                api_out([
                    'success' => false,
                    'message' => 'End date must use YYYY-MM-DD.'
                ], 400);
            }

            $conn->begin_transaction();

            try {

                if ($type === 'workout') {

                    $difficulty = trim((string) ($plan['difficulty'] ?? ''));
                    $duration = trim((string) ($plan['duration'] ?? ''));

                    $days = (
                        isset($plan['days_per_week']) &&
                        $plan['days_per_week'] !== ''
                    ) ? max(1, min(7, (int) $plan['days_per_week'])) : null;

                    $st = $conn->prepare("
                        INSERT INTO workout_programs
                        (
                            coach_id,
                            client_id,
                            name,
                            description,
                            goal,
                            difficulty,
                            duration,
                            days_per_week,
                            start_date,
                            end_date,
                            status
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'sent')
                    ");

                    $st->bind_param(
                        'iisssssiss',
                        $user['id'],
                        $clientId,
                        $name,
                        $description,
                        $goal,
                        $difficulty,
                        $duration,
                        $days,
                        $start,
                        $end
                    );

                    $st->execute();
                    $planId = (int) $st->insert_id;

                    $items = is_array($plan['exercises'] ?? null)
                        ? $plan['exercises']
                        : [];

                    foreach ($items as $i => $item) {

                        if (!is_array($item)) {
                            continue;
                        }

                        $exercise = trim((string) ($item['exercise_name'] ?? ''));

                        if ($exercise === '') {
                            continue;
                        }

                        $day = trim((string) ($item['day_name'] ?? ''));
                        $sets = ($item['sets'] ?? '') === ''
                            ? null
                            : (int) $item['sets'];

                        $reps = trim((string) ($item['reps'] ?? ''));

                        $rest = ($item['rest_seconds'] ?? '') === ''
                            ? null
                            : (int) $item['rest_seconds'];

                        $notes = trim((string) ($item['notes'] ?? ''));
                        $sort = (int) $i;

                        $ex = $conn->prepare("
                            INSERT INTO workout_program_exercises
                            (
                                program_id,
                                day_name,
                                exercise_name,
                                sets,
                                reps,
                                rest_seconds,
                                notes,
                                sort_order
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                        ");

                        $ex->bind_param(
                            'issisisi',
                            $planId,
                            $day,
                            $exercise,
                            $sets,
                            $reps,
                            $rest,
                            $notes,
                            $sort
                        );

                        $ex->execute();
                    }

                    $messageType = 'workout_plan';
                    $messageLabel = 'Workout Plan: ' . $name;

                } else {

                    $calories = (int) ($plan['calories'] ?? 0);
                    $protein = (int) ($plan['protein'] ?? 0);
                    $carbs = (int) ($plan['carbs'] ?? 0);
                    $fats = (int) ($plan['fats'] ?? 0);

                    $st = $conn->prepare("
                        INSERT INTO nutrition_programs
                        (
                            coach_id,
                            client_id,
                            name,
                            goal,
                            description,
                            calories,
                            protein,
                            carbs,
                            fats,
                            start_date,
                            end_date,
                            status
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'sent')
                    ");

                    $st->bind_param(
                        'iisssiiiiss',
                        $user['id'],
                        $clientId,
                        $name,
                        $goal,
                        $description,
                        $calories,
                        $protein,
                        $carbs,
                        $fats,
                        $start,
                        $end
                    );

                    $st->execute();
                    $planId = (int) $st->insert_id;

                    $items = is_array($plan['meals'] ?? null)
                        ? $plan['meals']
                        : [];

                    foreach ($items as $i => $item) {

                        if (!is_array($item)) {
                            continue;
                        }

                        $food = trim((string) ($item['food_name'] ?? ''));

                        if ($food === '') {
                            continue;
                        }

                        $meal = trim((string) ($item['meal_name'] ?? ''));
                        $quantity = trim((string) ($item['quantity'] ?? ''));

                        $kcal = ($item['calories'] ?? '') === ''
                            ? null
                            : (int) $item['calories'];

                        $p = ($item['protein'] ?? '') === ''
                            ? null
                            : (float) $item['protein'];

                        $c = ($item['carbs'] ?? '') === ''
                            ? null
                            : (float) $item['carbs'];

                        $f = ($item['fats'] ?? '') === ''
                            ? null
                            : (float) $item['fats'];

                        $notes = trim((string) ($item['notes'] ?? ''));
                        $sort = (int) $i;

                        $ml = $conn->prepare("
                            INSERT INTO nutrition_program_meals
                            (
                                program_id,
                                meal_name,
                                food_name,
                                quantity,
                                calories,
                                protein,
                                carbs,
                                fats,
                                notes,
                                sort_order
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");

                        $ml->bind_param(
                            'isssidddsi',
                            $planId,
                            $meal,
                            $food,
                            $quantity,
                            $kcal,
                            $p,
                            $c,
                            $f,
                            $notes,
                            $sort
                        );

                        $ml->execute();
                    }

                    $messageType = 'nutrition_plan';
                    $messageLabel = 'Nutrition Plan: ' . $name;
                }

                $msg = $conn->prepare("
                    INSERT INTO messages
                        (sender_id, receiver_id, message, message_type, ref_id)
                    VALUES (?, ?, ?, ?, ?)
                ");

                $msg->bind_param(
                    'iissi',
                    $user['id'],
                    $clientId,
                    $messageLabel,
                    $messageType,
                    $planId
                );

                $msg->execute();

                $messageId = (int) $msg->insert_id;

                $conn->commit();

                api_out([
                    'success' => true,
                    'message' => 'Plan saved and sent to the selected client.',
                    'plan_id' => $planId,
                    'message_id' => $messageId,
                    'type' => $type
                ]);

            } catch (Throwable $e) {

                $conn->rollback();
                throw $e;
            }
        }


        /* =========================
           CLIENT SAVES WORKOUT
           TO WORKOUT TRACKER
        ========================= */

        /* =========================
           CLIENT SAVES NUTRITION
           TO NUTRITION TRACKER
        ========================= */

        case 'accept_nutrition': {

            api_require_role($user, 'member');

            $planId = (int) ($input['plan_id'] ?? 0);
            if ($planId < 1) {
                api_out(['success' => false, 'message' => 'Invalid nutrition plan.'], 400);
            }

            $st = $conn->prepare("SELECT id, coach_id, client_id, name, description, calories, protein, carbs, fats FROM nutrition_programs WHERE id = ? AND client_id = ? LIMIT 1");
            $st->bind_param('ii', $planId, $user['id']);
            $st->execute();
            $plan = $st->get_result()->fetch_assoc();

            if (!$plan) {
                api_out(['success' => false, 'message' => 'This nutrition plan was not assigned to your account.'], 404);
            }

            // Use a marker to prevent a client from adding the same plan twice.
            $marker = '[coach_nutrition_plan:' . $planId . ']';
            $like = '%' . $marker . '%';
            $check = $conn->prepare("SELECT id FROM meals WHERE user_id = ? AND notes LIKE ? LIMIT 1");
            $check->bind_param('is', $user['id'], $like);
            $check->execute();
            $existing = $check->get_result()->fetch_assoc();

            if ($existing) {
                api_out([
                    'success' => true,
                    'already_added' => true,
                    'message' => 'This nutrition plan is already in your Nutrition Tracker.'
                ]);
            }

            $items = $conn->prepare("SELECT meal_name, food_name, quantity, calories, protein, carbs, fats, notes FROM nutrition_program_meals WHERE program_id = ? ORDER BY sort_order, id");
            $items->bind_param('i', $planId);
            $items->execute();
            $rows = $items->get_result()->fetch_all(MYSQLI_ASSOC);

            if (!$rows) {
                $mealName = (string) $plan['name'];
                $mealType = 'Coach Plan';
                $cal = (int) ($plan['calories'] ?? 0);
                $protein = (float) ($plan['protein'] ?? 0);
                $carbs = (float) ($plan['carbs'] ?? 0);
                $fats = (float) ($plan['fats'] ?? 0);
                $notes = $marker . "\n" . (string) ($plan['description'] ?? '');

                $ins = $conn->prepare("INSERT INTO meals (user_id, meal_name, meal_type, calories, protein, carbohydrates, fats, meal_date, notes) VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_DATE, ?)");
                $ins->bind_param('issiddds', $user['id'], $mealName, $mealType, $cal, $protein, $carbs, $fats, $notes);
                $ins->execute();
            } else {
                foreach ($rows as $i => $row) {
                    $mealName = trim((string) ($row['food_name'] ?? ''));
                    if ($mealName === '') continue;

                    $mealType = trim((string) ($row['meal_name'] ?? '')) ?: 'Coach Plan';
                    $quantity = trim((string) ($row['quantity'] ?? ''));
                    if ($quantity !== '') $mealName .= ' (' . $quantity . ')';

                    $cal = (int) ($row['calories'] ?? 0);
                    $protein = (float) ($row['protein'] ?? 0);
                    $carbs = (float) ($row['carbs'] ?? 0);
                    $fats = (float) ($row['fats'] ?? 0);
                    $notes = $marker . "\n" . trim((string) ($row['notes'] ?? ''));
                    if ($i === 0 && !empty($plan['description'])) $notes .= "\n" . $plan['description'];

                    $ins = $conn->prepare("INSERT INTO meals (user_id, meal_name, meal_type, calories, protein, carbohydrates, fats, meal_date, notes) VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_DATE, ?)");
                    $ins->bind_param('issiddds', $user['id'], $mealName, $mealType, $cal, $protein, $carbs, $fats, $notes);
                    $ins->execute();
                }
            }

            $update = $conn->prepare("UPDATE nutrition_programs SET status = 'active' WHERE id = ? AND client_id = ?");
            $update->bind_param('ii', $planId, $user['id']);
            $update->execute();

            api_out([
                'success' => true,
                'already_added' => false,
                'message' => 'Nutrition plan added to your Nutrition Tracker.'
            ]);
        }


        /* =========================
           GET CLIENT NUTRITION LOGS
        ========================= */

        case 'nutrition_logs': {

            api_require_role($user, 'member');

            $st = $conn->prepare("SELECT id, meal_name, meal_type, calories, protein, carbohydrates, fats, meal_date, notes, created_at FROM meals WHERE user_id = ? AND notes LIKE '%[coach_nutrition_plan:%' ORDER BY meal_date DESC, id DESC");
            $st->bind_param('i', $user['id']);
            $st->execute();

            api_out([
                'success' => true,
                'meals' => $st->get_result()->fetch_all(MYSQLI_ASSOC)
            ]);
        }


        case 'accept_workout': {

            api_require_role($user, 'member');

            $planId = (int) ($input['plan_id'] ?? 0);

            if ($planId < 1) {
                api_out([
                    'success' => false,
                    'message' => 'Invalid workout plan.'
                ], 400);
            }

            // Confirm that this workout belongs to the logged-in client.
            $st = $conn->prepare("
                SELECT
                    wp.id,
                    wp.coach_id,
                    wp.client_id,
                    wp.name,
                    wp.description,
                    wp.duration,
                    COALESCE(p.full_name, 'Kynvra Coach') AS coach_name
                FROM workout_programs wp
                LEFT JOIN profiles p ON p.user_id = wp.coach_id
                WHERE wp.id = ?
                  AND wp.client_id = ?
                LIMIT 1
            ");

            $st->bind_param('ii', $planId, $user['id']);
            $st->execute();

            $plan = $st->get_result()->fetch_assoc();

            if (!$plan) {
                api_out([
                    'success' => false,
                    'message' => 'This workout was not assigned to your account.'
                ], 404);
            }

            // Prevent the same plan from being saved twice.
            $marker = '[coach_plan:' . $planId . ']';
            $like = '%' . $marker . '%';

            $check = $conn->prepare("
                SELECT id
                FROM workouts
                WHERE user_id = ?
                  AND notes LIKE ?
                LIMIT 1
            ");

            $check->bind_param('is', $user['id'], $like);
            $check->execute();

            $existing = $check->get_result()->fetch_assoc();

            if ($existing) {
                api_out([
                    'success' => true,
                    'already_added' => true,
                    'workout_id' => (int) $existing['id'],
                    'message' => 'This workout is already in your Workout Tracker.'
                ]);
            }

            // Get all exercises from the coach's plan.
            $ex = $conn->prepare("
                SELECT
                    day_name,
                    exercise_name,
                    sets,
                    reps,
                    rest_seconds,
                    notes
                FROM workout_program_exercises
                WHERE program_id = ?
                ORDER BY sort_order, id
            ");

            $ex->bind_param('i', $planId);
            $ex->execute();

            $rows = $ex->get_result()->fetch_all(MYSQLI_ASSOC);

            $lines = [];

            foreach ($rows as $row) {

                $line = trim(
                    ($row['day_name']
                        ? $row['day_name'] . ' — '
                        : ''
                    ) . $row['exercise_name']
                );

                $details = [];

                if ($row['sets'] !== null && $row['sets'] !== '') {
                    $details[] = $row['sets'] . ' sets';
                }

                if ($row['reps'] !== null && $row['reps'] !== '') {
                    $details[] = $row['reps'] . ' reps';
                }

                if ($row['rest_seconds'] !== null && $row['rest_seconds'] !== '') {
                    $details[] = 'Rest ' . $row['rest_seconds'] . ' sec';
                }

                if ($details) {
                    $line .= ' (' . implode(', ', $details) . ')';
                }

                if (!empty($row['notes'])) {
                    $line .= ' — ' . $row['notes'];
                }

                $lines[] = $line;
            }

            // Store the plan and its exercises in the client's workout record.
            $notes = $marker . "\nAssigned by " . $plan['coach_name'];

            if (!empty($plan['description'])) {
                $notes .= "\n" . $plan['description'];
            }

            if ($lines) {
                $notes .= "\n\n" . implode("\n", $lines);
            }

            $durationText = (string) ($plan['duration'] ?? '');

            $duration = preg_match('/\d+/', $durationText, $match)
                ? (int) $match[0]
                : 0;

            $workoutType = 'Coach Assigned';

            $st = $conn->prepare("
                INSERT INTO workouts
                (
                    user_id,
                    workout_name,
                    workout_type,
                    duration,
                    workout_date,
                    notes
                )
                VALUES (?, ?, ?, ?, CURRENT_DATE, ?)
            ");

            $st->bind_param(
                'issis',
                $user['id'],
                $plan['name'],
                $workoutType,
                $duration,
                $notes
            );

            $st->execute();

            $workoutId = (int) $st->insert_id;

            // Mark the coach's plan as active.
            $update = $conn->prepare("
                UPDATE workout_programs
                SET status = 'active'
                WHERE id = ?
                  AND client_id = ?
            ");

            $update->bind_param('ii', $planId, $user['id']);
            $update->execute();

            api_out([
                'success' => true,
                'already_added' => false,
                'workout_id' => $workoutId,
                'message' => 'Workout added to your Workout Tracker.'
            ]);
        }


        /* =========================
           GET CLIENT WORKOUT LOGS
        ========================= */

        case 'workout_logs': {

            api_require_role($user, 'member');

            $st = $conn->prepare("
                SELECT
                    id,
                    workout_name,
                    workout_type,
                    duration,
                    workout_date,
                    notes,
                    created_at
                FROM workouts
                WHERE user_id = ?
                  AND notes LIKE '%[coach_plan:%'
                ORDER BY workout_date DESC, id DESC
            ");

            $st->bind_param('i', $user['id']);
            $st->execute();

            api_out([
                'success' => true,
                'workouts' => $st->get_result()->fetch_all(MYSQLI_ASSOC)
            ]);
        }


        /* =========================
           GET FULL PLAN DETAILS
        ========================= */

        case 'plan_detail': {

            $type = (string) ($_GET['type'] ?? '');
            $id = (int) ($_GET['id'] ?? 0);

            if (
                $id < 1 ||
                !in_array($type, ['workout', 'nutrition'], true)
            ) {
                api_out([
                    'success' => false,
                    'message' => 'Invalid plan reference.'
                ], 400);
            }

            if ($type === 'workout') {

                $st = $conn->prepare("
                    SELECT
                        wp.*,
                        u.email AS coach_email,
                        p.full_name AS coach_name,
                        EXISTS(
                            SELECT 1
                            FROM workouts wl
                            WHERE wl.user_id = ?
                              AND wl.notes LIKE CONCAT(
                                  '%[coach_plan:',
                                  wp.id,
                                  ']%'
                              )
                        ) AS is_logged
                    FROM workout_programs wp
                    JOIN users u ON u.id = wp.coach_id
                    LEFT JOIN profiles p ON p.user_id = u.id
                    WHERE wp.id = ?
                      AND (
                          wp.coach_id = ?
                          OR wp.client_id = ?
                      )
                    LIMIT 1
                ");

                $st->bind_param(
                    'iiii',
                    $user['id'],
                    $id,
                    $user['id'],
                    $user['id']
                );

            } else {

                $st = $conn->prepare("
                    SELECT
                        np.*,
                        u.email AS coach_email,
                        p.full_name AS coach_name
                    FROM nutrition_programs np
                    JOIN users u ON u.id = np.coach_id
                    LEFT JOIN profiles p ON p.user_id = u.id
                    WHERE np.id = ?
                      AND (
                          np.coach_id = ?
                          OR np.client_id = ?
                      )
                    LIMIT 1
                ");

                $st->bind_param(
                    'iii',
                    $id,
                    $user['id'],
                    $user['id']
                );
            }

            $st->execute();

            $program = $st->get_result()->fetch_assoc();

            if (!$program) {
                api_out([
                    'success' => false,
                    'message' => 'This plan is not available to your account.'
                ], 404);
            }

            if ($type === 'workout') {

                $items = $conn->prepare("
                    SELECT
                        day_name,
                        exercise_name,
                        sets,
                        reps,
                        rest_seconds,
                        notes
                    FROM workout_program_exercises
                    WHERE program_id = ?
                    ORDER BY sort_order, id
                ");

            } else {

                $items = $conn->prepare("
                    SELECT
                        meal_name,
                        food_name,
                        quantity,
                        calories,
                        protein,
                        carbs,
                        fats,
                        notes
                    FROM nutrition_program_meals
                    WHERE program_id = ?
                    ORDER BY sort_order, id
                ");
            }

            $items->bind_param('i', $id);
            $items->execute();

            api_out([
                'success' => true,
                'type' => $type,
                'plan' => $program,
                'items' => $items->get_result()->fetch_all(MYSQLI_ASSOC)
            ]);
        }


        /* =========================
           GET MY PLANS
        ========================= */

        case 'my_plans': {

    // The logged-in user's ID is cast to an integer before being used in SQL.
    $userId = (int) $user['id'];

    if ($user['role'] === 'coach') {

        $workoutSql = "
            SELECT
                id, name, description, goal, difficulty,
                duration, days_per_week, start_date, end_date,
                status, client_id, created_at
            FROM workout_programs
            WHERE coach_id = $userId
            ORDER BY created_at DESC
        ";

        $nutritionSql = "
            SELECT
                id, name, description, goal, calories,
                protein, carbs, fats, start_date, end_date,
                status, client_id, created_at
            FROM nutrition_programs
            WHERE coach_id = $userId
            ORDER BY created_at DESC
        ";

    } else {

        $workoutSql = "
            SELECT
                id, name, description, goal, difficulty,
                duration, days_per_week, start_date, end_date,
                status, coach_id, created_at
            FROM workout_programs
            WHERE client_id = $userId
            ORDER BY created_at DESC
        ";

        $nutritionSql = "
            SELECT
                id, name, description, goal, calories,
                protein, carbs, fats, start_date, end_date,
                status, coach_id, created_at
            FROM nutrition_programs
            WHERE client_id = $userId
            ORDER BY created_at DESC
        ";
    }

    $workoutResult = $conn->query($workoutSql);

    if (!$workoutResult) {
        error_log('Kynvra my_plans workout SQL error: ' . $conn->error);

        api_out([
            'success' => false,
            'message' => 'Could not load workout plans.',
            'details' => $conn->error
        ], 500);
    }

    $nutritionResult = $conn->query($nutritionSql);

    if (!$nutritionResult) {
        error_log('Kynvra my_plans nutrition SQL error: ' . $conn->error);

        api_out([
            'success' => false,
            'message' => 'Could not load nutrition plans.',
            'details' => $conn->error
        ], 500);
    }

    api_out([
        'success' => true,
        'workouts' => $workoutResult->fetch_all(MYSQLI_ASSOC),
        'nutrition' => $nutritionResult->fetch_all(MYSQLI_ASSOC)
    ]);
}


        /* =========================
           UNKNOWN ACTION
        ========================= */

        default:

            api_out([
                'success' => false,
                'message' => 'Unknown API action.'
            ], 404);
    }

} catch (Throwable $e) {

    error_log('Kynvra API error: ' . $e->getMessage());

    api_out([
        'success' => false,
        'message' => 'A database operation failed. Check the PHP error log for details.'
    ], 500);
}

?>
