<?php
// ==============================================================================
// Sync Progress API Endpoint - Synapse AI Backend
// Route: GET/POST /auth/sync_progress.php or /sync_progress.php
// Strict Per-User Push & Pull Restoration for Lesson Progress, Quiz Attempts,
// Notes, Streak, Study Goal, and Study Minutes.
// ==============================================================================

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

function normalizeSyncTrack($raw) {
    $trackId = strtolower(trim((string)$raw));
    if (strpos($trackId, 'python') !== false || $trackId === '101') return 'python';
    if (strpos($trackId, 'sql') !== false || strpos($trackId, 'database') !== false || $trackId === '102') return 'sql';
    if (strpos($trackId, 'ai') !== false || strpos($trackId, 'tech') !== false || $trackId === '103') return 'ai';
    if (strpos($trackId, 'aptitude') !== false || strpos($trackId, 'quant') !== false || $trackId === '104') return 'aptitude';
    if (strpos($trackId, 'dsa') !== false || strpos($trackId, 'algorithm') !== false || strpos($trackId, 'data structure') !== false || $trackId === '105') return 'dsa';
    if (strpos($trackId, 'java') !== false || strpos($trackId, 'oops') !== false || $trackId === '106') return 'java_oops';
    if (strpos($trackId, 'os') !== false || strpos($trackId, 'cn') !== false || strpos($trackId, 'network') !== false || $trackId === '107') return 'os_cn';
    if (strpos($trackId, 'android') !== false || strpos($trackId, 'compose') !== false || $trackId === '108') return 'android_dev';
    return !empty($trackId) ? $trackId : 'python';
}

// Ensure required tables & columns exist safely
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_lesson_progress` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `track_id` VARCHAR(50) NOT NULL,
            `lesson_id` VARCHAR(50) NOT NULL,
            `chapter_index` INT NOT NULL DEFAULT 1,
            `lesson_completed` TINYINT(1) NOT NULL DEFAULT 0,
            `quiz_completed` TINYINT(1) NOT NULL DEFAULT 0,
            `concept_done` TINYINT(1) NOT NULL DEFAULT 0,
            `quiz_done` TINYINT(1) NOT NULL DEFAULT 0,
            `is_completed` TINYINT(1) NOT NULL DEFAULT 1,
            `completed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_user_track_lesson` (`user_id`, `track_id`, `lesson_id`),
            INDEX `idx_user_track` (`user_id`, `track_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try { $pdo->exec("ALTER TABLE user_lesson_progress ADD COLUMN chapter_index INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE user_lesson_progress ADD COLUMN concept_done TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE user_lesson_progress ADD COLUMN quiz_done TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_chapter_completions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `subject_id` VARCHAR(50) NOT NULL,
            `chapter_id` INT NOT NULL,
            `completed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_user_sub_chap` (`user_id`, `subject_id`, `chapter_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_learning_stats` (
            `user_id` INT PRIMARY KEY,
            `streak_days` INT NOT NULL DEFAULT 0,
            `last_active_date` VARCHAR(20) DEFAULT NULL,
            `study_goal` VARCHAR(100) NOT NULL DEFAULT '25 min / day',
            `study_minutes` INT NOT NULL DEFAULT 0,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_quiz_attempts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `subject_id` VARCHAR(80) NOT NULL,
            `chapter_id` VARCHAR(50) NOT NULL,
            `score` INT NOT NULL DEFAULT 0,
            `total_questions` INT NOT NULL DEFAULT 5,
            `completed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_uqa_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_stats` (
            `user_id` INT PRIMARY KEY,
            `streak_days` INT NOT NULL DEFAULT 0,
            `overall_percentage` INT NOT NULL DEFAULT 0,
            `completed_lessons` INT NOT NULL DEFAULT 0,
            `last_active_date` VARCHAR(20) DEFAULT NULL,
            `study_goal` VARCHAR(100) NOT NULL DEFAULT '25 min / day',
            `study_minutes` INT NOT NULL DEFAULT 0,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `quiz_records` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `subject_id` VARCHAR(80) NOT NULL,
            `chapter_id` VARCHAR(50) DEFAULT NULL,
            `score` INT NOT NULL DEFAULT 0,
            `total_questions` INT NOT NULL DEFAULT 5,
            `completed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
} catch (Exception $e) {}

// Identify User strictly — NEVER fall back to user_id=1 or ORDER BY id DESC LIMIT 1
$rawBody = file_get_contents("php://input");
$input = (!empty($rawBody)) ? (json_decode($rawBody, true) ?? []) : [];
$userId = $_GET['user_id'] ?? $_GET['id'] ?? $input['user_id'] ?? $input['id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? null;
$email = trim($_GET['email'] ?? $input['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? '');

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
if (empty($email) && !empty($authHeader)) {
    if (preg_match('/(?:Bearer\s+)?(\S+@\S+)/i', $authHeader, $matches)) {
        $email = $matches[1];
    }
}

$user = null;
try {
    if (!empty($userId) && intval($userId) > 0) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => intval($userId)]);
        $user = $stmt->fetch();
    } elseif (!empty($email)) {
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();
    }
} catch (Exception $e) {}

if (!$user) {
    echo json_encode([
        'status' => 'success',
        'userId' => 0,
        'lesson_progress' => [],
        'quiz_attempts' => [],
        'user_notes' => [],
        'streak' => 0,
        'last_active_date' => null,
        'study_goal' => '25 min / day',
        'study_minutes' => 0,
        'data' => [],
        'message' => 'User not identified — returning empty progress.'
    ]);
    exit();
}

$uid = (int)$user['id'];
$action = strtolower(trim($_GET['action'] ?? $input['action'] ?? $_POST['action'] ?? (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 'sync_progress' : 'get_progress')));

// ==============================================================================
// ACTION: "pull" OR "get_progress" — Restore exact user state from MySQL
// ==============================================================================
if ($action === 'pull' || $action === 'get_progress') {
    try {
        // 1. Lesson progress rows
        $stmt = $pdo->prepare("
            SELECT track_id as trackId, lesson_id as lessonId, chapter_index as chapterIndex,
                   lesson_completed as lessonCompleted,
                   COALESCE(concept_done, lesson_completed) as conceptDone,
                   quiz_completed as quizCompleted,
                   COALESCE(quiz_done, quiz_completed) as quizDone,
                   is_completed as isCompleted,
                   UNIX_TIMESTAMP(completed_at) * 1000 as completedAt
            FROM user_lesson_progress
            WHERE user_id = :uid AND (is_completed = 1 OR concept_done = 1 OR quiz_done = 1)
            ORDER BY completed_at ASC
        ");
        $stmt->execute(['uid' => $uid]);
        $lessonRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $progressList = array_map(function($r) use ($uid) {
            return [
                'lessonId'        => (string)$r['lessonId'],
                'trackId'         => (string)$r['trackId'],
                'userId'          => (string)$uid,
                'chapterIndex'    => max(1, (int)($r['chapterIndex'] ?? 1)),
                'conceptDone'     => (bool)$r['conceptDone'],
                'quizDone'        => (bool)$r['quizDone'],
                'lessonCompleted' => (bool)$r['lessonCompleted'],
                'quizCompleted'   => (bool)$r['quizCompleted'],
                'isCompleted'     => (bool)$r['isCompleted'],
                'completedAt'     => (int)$r['completedAt']
            ];
        }, $lessonRows);

        // Also include Web-marked completions from user_chapter_completions
        try {
            $seenKeys = [];
            foreach ($progressList as $p) {
                $seenKeys[$p['trackId'] . ':' . $p['chapterIndex']] = true;
            }
            $wcStmt = $pdo->prepare("SELECT subject_id, chapter_id, UNIX_TIMESTAMP(completed_at) * 1000 as completedAt FROM user_chapter_completions WHERE user_id = :uid");
            $wcStmt->execute(['uid' => $uid]);
            while ($wc = $wcStmt->fetch(PDO::FETCH_ASSOC)) {
                $sid = (string)$wc['subject_id'];
                $cid = max(1, (int)$wc['chapter_id']);
                $k = $sid . ':' . $cid;
                if (!isset($seenKeys[$k])) {
                    $seenKeys[$k] = true;
                    $progressList[] = [
                        'lessonId'        => $sid . '_ch_' . $cid,
                        'trackId'         => $sid,
                        'userId'          => (string)$uid,
                        'chapterIndex'    => $cid,
                        'conceptDone'     => true,
                        'quizDone'        => false,
                        'lessonCompleted' => true,
                        'quizCompleted'   => false,
                        'isCompleted'     => true,
                        'completedAt'     => (int)($wc['completedAt'] ?? (time() * 1000))
                    ];
                }
            }
        } catch (Exception $e) {}

        // 2. Quiz attempts
        $quizAttempts = [];
        try {
            $qStmt = $pdo->prepare("
                SELECT id, subject_id, chapter_id, score, total_questions,
                       UNIX_TIMESTAMP(completed_at) * 1000 as completedAt
                FROM quiz_records
                WHERE user_id = :uid
                ORDER BY completed_at DESC
            ");
            $qStmt->execute(['uid' => $uid]);
            while ($qr = $qStmt->fetch(PDO::FETCH_ASSOC)) {
                $quizAttempts[] = [
                    'id'             => (int)$qr['id'],
                    'userId'         => $uid,
                    'subjectId'      => (string)($qr['subject_id'] ?? ''),
                    'chapterId'      => (string)($qr['chapter_id'] ?? '1'),
                    'score'          => (int)($qr['score'] ?? 0),
                    'totalQuestions' => max(1, (int)($qr['total_questions'] ?? 5)),
                    'completedAt'    => (int)($qr['completedAt'] ?? (time() * 1000))
                ];
            }
        } catch (Exception $e) {}

        // 3. User notes
        $userNotes = [];
        try {
            $nStmt = $pdo->prepare("
                SELECT id, subject_id, chapter_id, chapter_title, note_content,
                       UNIX_TIMESTAMP(created_at) * 1000 as createdAt
                FROM study_notes
                WHERE user_id = :uid
                ORDER BY created_at DESC
            ");
            $nStmt->execute(['uid' => $uid]);
            while ($nr = $nStmt->fetch(PDO::FETCH_ASSOC)) {
                $userNotes[] = [
                    'id'        => (int)$nr['id'],
                    'userId'    => $uid,
                    'subjectId' => (string)($nr['subject_id'] ?? 'general'),
                    'chapterId' => isset($nr['chapter_id']) ? (int)$nr['chapter_id'] : null,
                    'title'     => (string)($nr['chapter_title'] ?? 'Study Note'),
                    'content'   => (string)($nr['note_content'] ?? ''),
                    'createdAt' => (int)($nr['createdAt'] ?? (time() * 1000))
                ];
            }
        } catch (Exception $e) {}

        // 4. Streak, study goal, and overall completion percentage
        $streak = 0;
        $lastActiveDate = null;
        $studyGoal = '25 min / day';
        $studyMinutes = 0;
        $overallPercentage = 0;
        try {
            $sStmt = $pdo->prepare("SELECT streak_days, last_active_date, study_goal, study_minutes FROM user_learning_stats WHERE user_id = :uid LIMIT 1");
            $sStmt->execute(['uid' => $uid]);
            $stats = $sStmt->fetch(PDO::FETCH_ASSOC);
            if ($stats) {
                $streak = (int)$stats['streak_days'];
                $lastActiveDate = $stats['last_active_date'];
                $studyGoal = !empty($stats['study_goal']) ? $stats['study_goal'] : '25 min / day';
                $studyMinutes = (int)$stats['study_minutes'];
            } else {
                $usStmt = $pdo->prepare("SELECT streak_days, overall_percentage, last_active_date, study_goal, study_minutes FROM user_stats WHERE user_id = :uid LIMIT 1");
                $usStmt->execute(['uid' => $uid]);
                $usRow = $usStmt->fetch(PDO::FETCH_ASSOC);
                if ($usRow) {
                    $streak = (int)$usRow['streak_days'];
                    $overallPercentage = (int)($usRow['overall_percentage'] ?? 0);
                    $lastActiveDate = $usRow['last_active_date'];
                    $studyGoal = !empty($usRow['study_goal']) ? $usRow['study_goal'] : '25 min / day';
                    $studyMinutes = (int)$usRow['study_minutes'];
                } else {
                    $sessStmt = $pdo->prepare("SELECT COUNT(DISTINCT study_date) as cnt, IFNULL(SUM(duration_minutes), 0) as mins, MAX(study_date) as last_d FROM study_sessions WHERE user_id = :uid");
                    $sessStmt->execute(['uid' => $uid]);
                    $sess = $sessStmt->fetch(PDO::FETCH_ASSOC);
                    if ($sess) {
                        $streak = (int)($sess['cnt'] ?? 0);
                        $studyMinutes = (int)($sess['mins'] ?? 0);
                        $lastActiveDate = $sess['last_d'] ?? null;
                    }
                }
            }
        } catch (Exception $e) {}

        if (empty($quizAttempts)) {
            try {
                $uqaStmt = $pdo->prepare("
                    SELECT id, subject_id, chapter_id, score, total_questions,
                           UNIX_TIMESTAMP(completed_at) * 1000 as completedAt
                    FROM user_quiz_attempts
                    WHERE user_id = :uid
                    ORDER BY completed_at DESC
                ");
                $uqaStmt->execute(['uid' => $uid]);
                while ($qr = $uqaStmt->fetch(PDO::FETCH_ASSOC)) {
                    $quizAttempts[] = [
                        'id'             => (int)$qr['id'],
                        'userId'         => $uid,
                        'subjectId'      => (string)($qr['subject_id'] ?? ''),
                        'chapterId'      => (string)($qr['chapter_id'] ?? '1'),
                        'score'          => (int)($qr['score'] ?? 0),
                        'totalQuestions' => max(1, (int)($qr['total_questions'] ?? 5)),
                        'completedAt'    => (int)($qr['completedAt'] ?? (time() * 1000))
                    ];
                }
            } catch (Exception $e) {}
        }

        if ($overallPercentage === 0 && !empty($progressList)) {
            $credits = 0.0;
            foreach ($progressList as $lpItem) {
                $credits += (!empty($lpItem['conceptDone']) ? 0.5 : 0.0) + (!empty($lpItem['quizDone']) ? 0.5 : 0.0);
            }
            $overallPercentage = min(100, (int)round(($credits / 20.0) * 100.0));
        }

        echo json_encode([
            'status'             => 'success',
            'userId'             => $uid,
            'synced_count'       => count($progressList) + count($quizAttempts) + count($userNotes),
            'lesson_progress'    => $progressList,
            'quiz_attempts'      => $quizAttempts,
            'user_notes'         => $userNotes,
            'streak'             => $streak,
            'last_active_date'   => $lastActiveDate,
            'study_goal'         => $studyGoal,
            'study_minutes'      => $studyMinutes,
            'overall_percentage' => $overallPercentage,
            'data'               => $progressList
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to pull progress: ' . $e->getMessage()]);
    }
    exit();
}

// ==============================================================================
// ACTION: "reset"
// ==============================================================================
if ($action === 'reset' || !empty($input['reset']) || !empty($_POST['reset'])) {
    $lessonId = trim($input['lesson_id'] ?? $input['chapter_id'] ?? $_POST['lesson_id'] ?? $_POST['chapter_id'] ?? $_GET['lesson_id'] ?? '');
    $trackId = normalizeSyncTrack($input['track_id'] ?? $input['subject_id'] ?? $_POST['track_id'] ?? $_POST['subject_id'] ?? $_GET['track_id'] ?? 'python');

    try {
        if (!empty($lessonId)) {
            $delStmt = $pdo->prepare("DELETE FROM user_lesson_progress WHERE user_id = :uid AND track_id = :track AND lesson_id = :lesson");
            $delStmt->execute(['uid' => $uid, 'track' => $trackId, 'lesson' => $lessonId]);

            $numCid = (int)$lessonId;
            $compDel = $pdo->prepare("DELETE FROM user_chapter_completions WHERE user_id = :uid AND subject_id = :track AND chapter_id = :cid");
            $compDel->execute(['uid' => $uid, 'track' => $trackId, 'cid' => $numCid]);
        } else {
            $delStmt = $pdo->prepare("DELETE FROM user_lesson_progress WHERE user_id = :uid AND track_id = :track");
            $delStmt->execute(['uid' => $uid, 'track' => $trackId]);
        }

        echo json_encode([
            'status' => 'success',
            'message' => "Progress reset successfully for track $trackId",
            'data' => ['userId' => (string)$uid, 'trackId' => $trackId, 'lessonId' => $lessonId, 'isCompleted' => false]
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to reset progress: ' . $e->getMessage()]);
    }
    exit();
}

// ==============================================================================
// ACTION: "push" (Full or Partial Sync) OR "sync_progress" / "complete"
// ==============================================================================
if ($action === 'push') {
    try {
        $pdo->beginTransaction();
        $syncedCount = 0;

        // 1. Batch lesson_progress
        $lessonItems = $input['lesson_progress'] ?? [];
        if (is_array($lessonItems)) {
            $lpStmt = $pdo->prepare("
                INSERT INTO user_lesson_progress (user_id, track_id, lesson_id, chapter_index, lesson_completed, quiz_completed, concept_done, quiz_done, is_completed, completed_at)
                VALUES (:uid, :track, :lesson, :cidx, :lcomp, :qcomp, :cdone, :qdone, :iscomp, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE
                    chapter_index = VALUES(chapter_index),
                    lesson_completed = GREATEST(lesson_completed, VALUES(lesson_completed)),
                    quiz_completed = GREATEST(quiz_completed, VALUES(quiz_completed)),
                    concept_done = GREATEST(concept_done, VALUES(concept_done)),
                    quiz_done = GREATEST(quiz_done, VALUES(quiz_done)),
                    is_completed = GREATEST(is_completed, VALUES(is_completed)),
                    completed_at = CURRENT_TIMESTAMP
            ");
            $ccStmt = $pdo->prepare("
                INSERT INTO user_chapter_completions (user_id, subject_id, chapter_id, completed_at)
                VALUES (:uid, :track, :cid, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE completed_at = CURRENT_TIMESTAMP
            ");
            foreach ($lessonItems as $lp) {
                $tId = normalizeSyncTrack($lp['track_id'] ?? $lp['trackId'] ?? $lp['subject_id'] ?? 'python');
                $lId = trim((string)($lp['lesson_id'] ?? $lp['lessonId'] ?? $lp['chapter_id'] ?? '10101'));
                $cIdx = max(1, (int)($lp['chapter_index'] ?? $lp['chapterIndex'] ?? 1));
                $cDone = !empty($lp['concept_done'] ?? $lp['conceptDone'] ?? $lp['lesson_completed'] ?? $lp['lessonCompleted']) ? 1 : 0;
                $qDone = !empty($lp['quiz_done'] ?? $lp['quizDone'] ?? $lp['quiz_completed'] ?? $lp['quizCompleted']) ? 1 : 0;
                $isComp = ($cDone || $qDone || !empty($lp['is_completed'] ?? $lp['isCompleted'])) ? 1 : 0;
                $lpStmt->execute([
                    'uid' => $uid, 'track' => $tId, 'lesson' => $lId, 'cidx' => $cIdx,
                    'lcomp' => $cDone, 'qcomp' => $qDone, 'cdone' => $cDone, 'qdone' => $qDone, 'iscomp' => $isComp
                ]);
                $ccStmt->execute(['uid' => $uid, 'track' => $tId, 'cid' => (int)$lId]);
                $syncedCount++;
            }
        }

        // 2. Batch quiz_attempts (avoid duplicate insertion on same user+subject+chapter+score+total)
        $quizItems = $input['quiz_attempts'] ?? [];
        if (is_array($quizItems)) {
            $chkQ = $pdo->prepare("SELECT id FROM quiz_records WHERE user_id = :uid AND subject_id = :sid AND chapter_id = :cid AND score = :score AND total_questions = :total LIMIT 1");
            $insQ = $pdo->prepare("INSERT INTO quiz_records (user_id, subject_id, chapter_id, score, total_questions, completed_at) VALUES (:uid, :sid, :cid, :score, :total, CURRENT_TIMESTAMP)");
            $chkUqa = $pdo->prepare("SELECT id FROM user_quiz_attempts WHERE user_id = :uid AND subject_id = :sid AND chapter_id = :cid AND score = :score AND total_questions = :total LIMIT 1");
            $insUqa = $pdo->prepare("INSERT INTO user_quiz_attempts (user_id, subject_id, chapter_id, score, total_questions, completed_at) VALUES (:uid, :sid, :cid, :score, :total, CURRENT_TIMESTAMP)");
            foreach ($quizItems as $qa) {
                $sid = normalizeSyncTrack($qa['subject_id'] ?? $qa['subjectId'] ?? 'python');
                $cid = trim((string)($qa['chapter_id'] ?? $qa['chapterId'] ?? '1'));
                $score = (int)($qa['score'] ?? 0);
                $total = max(1, (int)($qa['total_questions'] ?? $qa['totalQuestions'] ?? 5));
                $chkQ->execute(['uid' => $uid, 'sid' => $sid, 'cid' => $cid, 'score' => $score, 'total' => $total]);
                if (!$chkQ->fetchColumn()) {
                    $insQ->execute(['uid' => $uid, 'sid' => $sid, 'cid' => $cid, 'score' => $score, 'total' => $total]);
                    $syncedCount++;
                }
                $chkUqa->execute(['uid' => $uid, 'sid' => $sid, 'cid' => $cid, 'score' => $score, 'total' => $total]);
                if (!$chkUqa->fetchColumn()) {
                    $insUqa->execute(['uid' => $uid, 'sid' => $sid, 'cid' => $cid, 'score' => $score, 'total' => $total]);
                }
            }
        }

        // 3. Batch user_notes (deduplicated by user_id + title)
        $noteItems = $input['user_notes'] ?? [];
        if (is_array($noteItems)) {
            $chkN = $pdo->prepare("SELECT id FROM study_notes WHERE user_id = :uid AND LOWER(TRIM(chapter_title)) = LOWER(TRIM(:title)) LIMIT 1");
            $updN = $pdo->prepare("UPDATE study_notes SET note_content = :content, subject_id = :sid, chapter_id = :cid WHERE id = :id AND user_id = :uid");
            $insN = $pdo->prepare("INSERT INTO study_notes (user_id, subject_id, chapter_id, chapter_title, note_content, created_at) VALUES (:uid, :sid, :cid, :title, :content, CURRENT_TIMESTAMP)");
            foreach ($noteItems as $n) {
                $title = trim((string)($n['title'] ?? $n['chapter_title'] ?? 'Study Note'));
                $content = trim((string)($n['content'] ?? $n['note_content'] ?? ''));
                if (empty($content)) continue;
                $sid = trim((string)($n['subject_id'] ?? $n['subjectId'] ?? 'general'));
                $cid = isset($n['chapter_id']) || isset($n['chapterId']) ? (int)($n['chapter_id'] ?? $n['chapterId']) : null;
                $chkN->execute(['uid' => $uid, 'title' => $title]);
                $existingNoteId = $chkN->fetchColumn();
                if ($existingNoteId) {
                    $updN->execute(['content' => $content, 'sid' => $sid, 'cid' => $cid, 'id' => $existingNoteId, 'uid' => $uid]);
                } else {
                    $insN->execute(['uid' => $uid, 'sid' => $sid, 'cid' => $cid, 'title' => $title, 'content' => $content]);
                }
                $syncedCount++;
            }
        }

        // 4. Streak, Study Goal, Study Minutes & Overall Percentage (upsert user_learning_stats + user_stats)
        if (isset($input['streak']) || isset($input['study_goal']) || isset($input['study_minutes']) || isset($input['last_active_date']) || isset($input['overall_percentage'])) {
            $streakVal = max(0, (int)($input['streak'] ?? 0));
            $lastDateVal = !empty($input['last_active_date']) ? trim((string)$input['last_active_date']) : date('Y-m-d');
            $goalVal = !empty($input['study_goal']) ? trim((string)$input['study_goal']) : '25 min / day';
            $minsVal = max(0, (int)($input['study_minutes'] ?? 0));
            $pctVal = max(0, min(100, (int)($input['overall_percentage'] ?? 0)));

            $stStmt = $pdo->prepare("
                INSERT INTO user_learning_stats (user_id, streak_days, last_active_date, study_goal, study_minutes, updated_at)
                VALUES (:uid, :streak, :ldate, :goal, :mins, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE
                    streak_days = GREATEST(streak_days, VALUES(streak_days)),
                    last_active_date = COALESCE(VALUES(last_active_date), last_active_date),
                    study_goal = VALUES(study_goal),
                    study_minutes = GREATEST(study_minutes, VALUES(study_minutes)),
                    updated_at = CURRENT_TIMESTAMP
            ");
            $stStmt->execute([
                'uid' => $uid, 'streak' => $streakVal, 'ldate' => $lastDateVal, 'goal' => $goalVal, 'mins' => $minsVal
            ]);

            $usStmt = $pdo->prepare("
                INSERT INTO user_stats (user_id, streak_days, overall_percentage, completed_lessons, last_active_date, study_goal, study_minutes, updated_at)
                VALUES (:uid, :streak, :pct, :clessons, :ldate, :goal, :mins, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE
                    streak_days = GREATEST(streak_days, VALUES(streak_days)),
                    overall_percentage = GREATEST(overall_percentage, VALUES(overall_percentage)),
                    completed_lessons = GREATEST(completed_lessons, VALUES(completed_lessons)),
                    last_active_date = COALESCE(VALUES(last_active_date), last_active_date),
                    study_goal = VALUES(study_goal),
                    study_minutes = GREATEST(study_minutes, VALUES(study_minutes)),
                    updated_at = CURRENT_TIMESTAMP
            ");
            $usStmt->execute([
                'uid' => $uid, 'streak' => $streakVal, 'pct' => $pctVal, 'clessons' => is_array($lessonItems) ? count($lessonItems) : 0,
                'ldate' => $lastDateVal, 'goal' => $goalVal, 'mins' => $minsVal
            ]);
            $syncedCount++;
        }

        $pdo->commit();
        echo json_encode(['status' => 'success', 'synced_count' => $syncedCount, 'userId' => $uid, 'message' => 'Full user progress pushed to MySQL cleanly.']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to push progress: ' . $e->getMessage()]);
    }
    exit();
}

// ==============================================================================
// Legacy single-row POST sync ("sync_progress" / "complete")
// ==============================================================================
$lessonId = trim($input['lesson_id'] ?? $input['chapter_id'] ?? $_POST['lesson_id'] ?? $_POST['chapter_id'] ?? $_GET['lesson_id'] ?? '10101');
$trackId = normalizeSyncTrack($input['track_id'] ?? $input['subject_id'] ?? $_POST['track_id'] ?? $_POST['subject_id'] ?? $_GET['track_id'] ?? 'python');
$chapterIndex = max(1, (int)($input['chapter_index'] ?? $input['chapterIndex'] ?? $_POST['chapter_index'] ?? 1));

$conceptDone = !empty($input['concept_done'] ?? $input['conceptDone'] ?? $input['lesson_completed'] ?? $_POST['concept_done'] ?? $_POST['conceptDone'] ?? $_POST['lesson_completed'] ?? false) ? 1 : 0;
$quizDone = !empty($input['quiz_done'] ?? $input['quizDone'] ?? $input['quiz_completed'] ?? $_POST['quiz_done'] ?? $_POST['quizDone'] ?? $_POST['quiz_completed'] ?? false) ? 1 : 0;
$lessonCompleted = $conceptDone;
$quizCompleted = $quizDone;
$isCompleted = ($conceptDone || $quizDone || !empty($input['is_completed'] ?? $_POST['is_completed'])) ? 1 : 0;

try {
    $stmt = $pdo->prepare("
        INSERT INTO user_lesson_progress (user_id, track_id, lesson_id, chapter_index, lesson_completed, quiz_completed, concept_done, quiz_done, is_completed, completed_at)
        VALUES (:uid, :track, :lesson, :cidx, :lcomp, :qcomp, :cdone, :qdone, :iscomp, CURRENT_TIMESTAMP)
        ON DUPLICATE KEY UPDATE 
            chapter_index = VALUES(chapter_index),
            lesson_completed = GREATEST(lesson_completed, VALUES(lesson_completed)),
            quiz_completed = GREATEST(quiz_completed, VALUES(quiz_completed)),
            concept_done = GREATEST(concept_done, VALUES(concept_done)),
            quiz_done = GREATEST(quiz_done, VALUES(quiz_done)),
            is_completed = 1,
            completed_at = CURRENT_TIMESTAMP
    ");
    $stmt->execute([
        'uid' => $uid,
        'track' => $trackId,
        'lesson' => $lessonId,
        'cidx' => $chapterIndex,
        'lcomp' => $lessonCompleted,
        'qcomp' => $quizCompleted,
        'cdone' => $conceptDone,
        'qdone' => $quizDone,
        'iscomp' => $isCompleted
    ]);

    $numCid = (int)$lessonId;
    $compStmt = $pdo->prepare("
        INSERT INTO user_chapter_completions (user_id, subject_id, chapter_id, completed_at)
        VALUES (:uid, :track, :cid, CURRENT_TIMESTAMP)
        ON DUPLICATE KEY UPDATE completed_at = CURRENT_TIMESTAMP
    ");
    $compStmt->execute([
        'uid' => $uid,
        'track' => $trackId,
        'cid' => $numCid
    ]);

    echo json_encode([
        'status' => 'success',
        'message' => "Progress saved successfully for track $trackId, lesson $lessonId",
        'data' => [
            'userId' => (string)$uid,
            'trackId' => $trackId,
            'lessonId' => $lessonId,
            'chapterIndex' => $chapterIndex,
            'conceptDone' => (bool)$conceptDone,
            'quizDone' => (bool)$quizDone,
            'lessonCompleted' => (bool)$lessonCompleted,
            'quizCompleted' => (bool)$quizCompleted,
            'isCompleted' => true
        ]
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to save progress: ' . $e->getMessage()]);
}
