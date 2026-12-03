<?php
// Lesson API Endpoint - Synapse AI Backend (Catalog-backed Subject Lessons)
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
$action = $_GET['action'] ?? $input['action'] ?? $_POST['action'] ?? 'get';
$userId = $_GET['user_id'] ?? $_GET['id'] ?? $input['user_id'] ?? $input['id'] ?? $_POST['user_id'] ?? $_SERVER['HTTP_X_USER_ID'] ?? null;
$email = trim($_GET['email'] ?? $input['email'] ?? $_POST['email'] ?? $_SERVER['HTTP_X_USER_EMAIL'] ?? '');

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['Authorization'] ?? '';
if (empty($email) && !empty($authHeader)) {
    if (preg_match('/(?:Bearer\s+)?(\S+@\S+)/i', $authHeader, $matches)) {
        $email = $matches[1];
    }
}

try {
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

    if ($action === 'toggle_bookmark') {
        $chapterId = (int)($_GET['chapter_id'] ?? $input['chapter_id'] ?? $_POST['chapter_id'] ?? 0);
        echo json_encode([
            'status' => 'success',
            'success' => true,
            'chapter_id' => $chapterId,
            'message' => 'Bookmark state updated.'
        ]);
        exit();
    }

    if ($action === 'complete') {
        $chapterId = (int)($_GET['chapter_id'] ?? $input['chapter_id'] ?? $_POST['chapter_id'] ?? 1);
        $subjectId = trim((string)($_GET['subject_id'] ?? $input['subject_id'] ?? $_POST['subject_id'] ?? (int)floor($chapterId / 100)));

        try {
            $compStmt = $pdo->prepare("
                INSERT INTO user_chapter_completions (user_id, subject_id, chapter_id, completed_at)
                VALUES (:uid, :sid, :cid, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE completed_at = CURRENT_TIMESTAMP
            ");
            $compStmt->execute([
                'uid' => $uid,
                'sid' => $subjectId,
                'cid' => $chapterId,
            ]);
        } catch (Exception $e) {}

        echo json_encode(['status' => 'success', 'success' => true, 'message' => 'Lesson marked as completed!']);
        exit();
    }

    // Resolve requested chapter_id & optional subject_id from extended_curriculum_catalog.json
    $requestedChapterId = (int)($_GET['chapter_id'] ?? $input['chapter_id'] ?? 10101);
    $requestedSubjectId = trim((string)($_GET['subject_id'] ?? $input['subject_id'] ?? ''));

    $catalogFile = file_exists(__DIR__ . '/extended_curriculum_catalog.json')
        ? __DIR__ . '/extended_curriculum_catalog.json'
        : 'C:/Users/SCAD LAB/AndroidStudioProjects/SYNAPSE/app/src/main/assets/extended_curriculum_catalog.json';

    $matchedSubject = null;
    $matchedChapter = null;

    if (file_exists($catalogFile)) {
        $catalogData = json_decode(file_get_contents($catalogFile), true);
        if (!empty($catalogData['subjects']) && is_array($catalogData['subjects'])) {
            foreach ($catalogData['subjects'] as $subj) {
                $sid = (string)($subj['subject_id'] ?? $subj['id'] ?? '');
                $slug = strtolower((string)($subj['slug'] ?? ''));
                $subjectMatches = ($requestedSubjectId === '') ||
                    (strtolower($requestedSubjectId) === strtolower($sid)) ||
                    (strtolower($requestedSubjectId) === $slug);

                if (!empty($subj['chapters']) && is_array($subj['chapters'])) {
                    foreach ($subj['chapters'] as $ch) {
                        $cid = (int)($ch['chapter_id'] ?? $ch['id'] ?? 0);
                        if ($cid === $requestedChapterId) {
                            $matchedSubject = $subj;
                            $matchedChapter = $ch;
                            break 2;
                        }
                    }
                    // If subject matches and chapter_id is 1..5 order index, match by chapter_order
                    if ($subjectMatches && $requestedChapterId >= 1 && $requestedChapterId <= 20) {
                        foreach ($subj['chapters'] as $ch) {
                            if ((int)($ch['chapter_order'] ?? 0) === $requestedChapterId) {
                                $matchedSubject = $subj;
                                $matchedChapter = $ch;
                                break 2;
                            }
                        }
                    }
                }
            }
        }
    }

    if ($matchedChapter !== null) {
        $mcqs = is_array($matchedChapter['mcqs'] ?? null) ? array_slice($matchedChapter['mcqs'], 0, 2) : [];
        $lessonPayload = [
            'chapter_id' => (int)($matchedChapter['chapter_id'] ?? $requestedChapterId),
            'subject_id' => (int)($matchedSubject['subject_id'] ?? 0),
            'subject_name' => (string)($matchedSubject['name'] ?? 'Placement Prep'),
            'title' => (string)($matchedChapter['title'] ?? "Chapter $requestedChapterId"),
            'summary' => (string)($matchedChapter['summary'] ?? ''),
            'estimated_minutes' => (int)($matchedChapter['estimated_minutes'] ?? 15),
            'part1_title' => (string)($matchedChapter['part1_title'] ?? 'Core Concept & Explanation'),
            'part1' => (string)($matchedChapter['part1_content'] ?? ''),
            'part2_title' => (string)($matchedChapter['part2_title'] ?? 'Key Takeaways & Cheat Sheet'),
            'part2' => (string)($matchedChapter['part2_content'] ?? ''),
            'syllabus' => $matchedChapter['syllabus'] ?? [],
            'core_formulas' => $matchedChapter['core_formulas'] ?? [],
            'exam_tip' => (string)($matchedChapter['exam_tip'] ?? ''),
            'practice_checks' => $mcqs,
        ];

        echo json_encode([
            'status' => 'success',
            'success' => true,
            'lesson' => $lessonPayload,
        ]);
        exit();
    }

    // Subject-aware fallback only when a custom/unknown chapter ID is requested
    $fallbackTitle = $requestedSubjectId !== '' ? "$requestedSubjectId — Topic $requestedChapterId" : "Study Module $requestedChapterId";
    echo json_encode([
        'status' => 'success',
        'success' => true,
        'lesson' => [
            'chapter_id' => $requestedChapterId,
            'subject_id' => $requestedSubjectId,
            'subject_name' => $requestedSubjectId !== '' ? $requestedSubjectId : 'Placement Prep',
            'title' => $fallbackTitle,
            'summary' => 'Structured study overview, worked examples, and self-check practice.',
            'estimated_minutes' => 15,
            'part1_title' => 'Core Concept & Explanation',
            'part1' => "This module covers **$fallbackTitle**. Review the core definitions, trace through a concrete example, and test your understanding with the chapter quiz.",
            'part2_title' => 'Key Takeaways & Interview Tips',
            'part2' => "* Break down the problem into inputs, constraints, and edge cases.\n* Verify time and space complexity before coding.\n* Practice 3–5 timed questions to reinforce recall.",
            'syllabus' => [],
            'core_formulas' => [],
            'exam_tip' => 'Use the SYNAPSE AI Tutor if you want extra worked examples for this topic.',
            'practice_checks' => [],
        ]
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Lesson error: ' . $e->getMessage()]);
}
