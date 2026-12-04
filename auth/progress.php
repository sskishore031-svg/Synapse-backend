<?php
// Unified Subject Progress API Endpoint (Lessons + Quizzes = 100%)
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-User-Email, X-User-Id, ngrok-skip-browser-warning");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$dbPath = file_exists(__DIR__ . '/config/db.php') ? __DIR__ . '/config/db.php' : __DIR__ . '/../config/db.php';
require_once $dbPath;

$input = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $_GET['action'] ?? $input['action'] ?? $_POST['action'] ?? 'summary';
$userId = $_GET['user_id'] ?? $_GET['id'] ?? $input['user_id'] ?? $input['id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? null;
$email = trim($_GET['email'] ?? $input['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? '');

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_progress` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `subject_id` INT NOT NULL,
            `chapter_id` INT NOT NULL,
            `lesson_completed` TINYINT(1) NOT NULL DEFAULT 0,
            `quiz_completed` TINYINT(1) NOT NULL DEFAULT 0,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_user_chapter_progress` (`user_id`, `chapter_id`),
            INDEX `idx_user_progress_uid` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_study_sessions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `subject_id` INT NOT NULL DEFAULT 0,
            `chapter_id` INT NOT NULL DEFAULT 0,
            `minutes_spent` INT NOT NULL DEFAULT 15,
            `activity_date` DATE NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_user_study_sessions_uid_date` (`user_id`, `activity_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $user = null;
    if (!empty($userId)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();
    } elseif (!empty($email)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
    } else {
        $stmt = $pdo->query("SELECT id, name, email FROM users ORDER BY id DESC LIMIT 1");
        $user = $stmt->fetch();
    }

    if (!$user) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'User not found.']);
        exit();
    }

    $uid = (int)$user['id'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'complete_lesson' || $action === 'complete_quiz')) {
        $chapterId = (int)($input['chapter_id'] ?? $_POST['chapter_id'] ?? 0);
        $subjectId = (int)($input['subject_id'] ?? $_POST['subject_id'] ?? ($chapterId > 0 ? floor($chapterId / 100) : 0));

        if ($chapterId > 0) {
            if ($action === 'complete_lesson') {
                $stmt = $pdo->prepare("
                    INSERT INTO user_progress (user_id, subject_id, chapter_id, lesson_completed)
                    VALUES (:uid, :sid, :cid, 1)
                    ON DUPLICATE KEY UPDATE lesson_completed = 1, subject_id = VALUES(subject_id)
                ");
                $stmt->execute(['uid' => $uid, 'sid' => $subjectId, 'cid' => $chapterId]);

                $mins = max(1, (int)($input['minutes_spent'] ?? 15));
                $ss = $pdo->prepare("INSERT INTO user_study_sessions (user_id, subject_id, chapter_id, minutes_spent, activity_date) VALUES (:uid, :sid, :cid, :mins, CURDATE())");
                $ss->execute(['uid' => $uid, 'sid' => $subjectId, 'cid' => $chapterId, 'mins' => $mins]);

                try {
                    $cc = $pdo->prepare("
                        INSERT INTO user_chapter_completions (user_id, subject_id, chapter_id, completed_at)
                        VALUES (:uid, :sid, :cid, CURRENT_TIMESTAMP)
                        ON DUPLICATE KEY UPDATE completed_at = CURRENT_TIMESTAMP
                    ");
                    $cc->execute(['uid' => $uid, 'sid' => (string)$subjectId, 'cid' => $chapterId]);
                } catch (Exception $e) {}
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO user_progress (user_id, subject_id, chapter_id, quiz_completed)
                    VALUES (:uid, :sid, :cid, 1)
                    ON DUPLICATE KEY UPDATE quiz_completed = 1, subject_id = VALUES(subject_id)
                ");
                $stmt->execute(['uid' => $uid, 'sid' => $subjectId, 'cid' => $chapterId]);

                $mins = max(1, (int)($input['minutes_spent'] ?? 10));
                $ss = $pdo->prepare("INSERT INTO user_study_sessions (user_id, subject_id, chapter_id, minutes_spent, activity_date) VALUES (:uid, :sid, :cid, :mins, CURDATE())");
                $ss->execute(['uid' => $uid, 'sid' => $subjectId, 'cid' => $chapterId, 'mins' => $mins]);
            }
        }
    }

    // Aggregate completed lessons & quizzes from user_progress + user_chapter_completions
    $lessonIds = [];
    $quizIds = [];

    $upStmt = $pdo->prepare("SELECT chapter_id, lesson_completed, quiz_completed FROM user_progress WHERE user_id = :uid");
    $upStmt->execute(['uid' => $uid]);
    foreach ($upStmt->fetchAll() ?: [] as $row) {
        $cid = (int)$row['chapter_id'];
        if (!empty($row['lesson_completed'])) $lessonIds[$cid] = true;
        if (!empty($row['quiz_completed'])) $quizIds[$cid] = true;
    }

    try {
        $ccStmt = $pdo->prepare("SELECT chapter_id FROM user_chapter_completions WHERE user_id = :uid");
        $ccStmt->execute(['uid' => $uid]);
        foreach ($ccStmt->fetchAll() ?: [] as $row) {
            $cid = (int)$row['chapter_id'];
            if ($cid > 0) $lessonIds[$cid] = true;
        }
    } catch (Exception $e) {}

    $subjects = [];
    $totalChaptersPerSubject = 5;
    foreach ([101, 102, 103, 104, 105, 106, 107, 108] as $sid) {
        $doneLessons = 0;
        $doneQuizzes = 0;
        foreach (array_keys($lessonIds) as $cid) {
            if ((int)floor($cid / 100) === $sid) $doneLessons++;
        }
        foreach (array_keys($quizIds) as $cid) {
            if ((int)floor($cid / 100) === $sid) $doneQuizzes++;
        }
        $doneLessons = min($totalChaptersPerSubject, $doneLessons);
        $doneQuizzes = min($totalChaptersPerSubject, $doneQuizzes);
        $pct = (int)round((($doneLessons + $doneQuizzes) / ($totalChaptersPerSubject * 2)) * 100);

        $subjects[(string)$sid] = [
            'subject_id' => $sid,
            'completed_lessons' => $doneLessons,
            'total_lessons' => $totalChaptersPerSubject,
            'completed_quizzes' => $doneQuizzes,
            'total_quizzes' => $totalChaptersPerSubject,
            'progress_percent' => $pct,
        ];
    }

    // Backfill user_study_sessions once if user has completed lessons/quizzes but 0 logged sessions
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM user_study_sessions WHERE user_id = :uid");
    $cntStmt->execute(['uid' => $uid]);
    if ((int)$cntStmt->fetchColumn() === 0 && (count($lessonIds) > 0 || count($quizIds) > 0)) {
        $backfillMins = count($lessonIds) * 15 + count($quizIds) * 10;
        $bf = $pdo->prepare("INSERT INTO user_study_sessions (user_id, subject_id, chapter_id, minutes_spent, activity_date) VALUES (:uid, 0, 0, :mins, CURDATE())");
        $bf->execute(['uid' => $uid, 'mins' => $backfillMins]);
    }

    // Build 7-day weekly_minutes [Mon..Sun] for current week
    $weeklyMinutes = [0, 0, 0, 0, 0, 0, 0];
    $wkStmt = $pdo->prepare("
        SELECT WEEKDAY(activity_date) AS wd, SUM(minutes_spent) AS mins
        FROM user_study_sessions
        WHERE user_id = :uid AND YEARWEEK(activity_date, 1) = YEARWEEK(CURDATE(), 1)
        GROUP BY WEEKDAY(activity_date)
    ");
    $wkStmt->execute(['uid' => $uid]);
    foreach ($wkStmt->fetchAll() ?: [] as $row) {
        $wd = (int)$row['wd'];
        if ($wd >= 0 && $wd <= 6) {
            $weeklyMinutes[$wd] = (int)$row['mins'];
        }
    }

    echo json_encode([
        'status' => 'success',
        'success' => true,
        'completed_lessons' => array_values(array_map('intval', array_keys($lessonIds))),
        'completed_quizzes' => array_values(array_map('intval', array_keys($quizIds))),
        'subjects' => $subjects,
        'weekly_minutes' => $weeklyMinutes,
        'total_weekly_minutes' => array_sum($weeklyMinutes),
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Progress error: ' . $e->getMessage()]);
}
