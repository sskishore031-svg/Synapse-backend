<?php
/**
 * Shared helper computing real per-user streak days and unlocked milestones/badges
 * for a given user ID so new accounts always start at 0 (never hardcoded 3 days / 5 milestones).
 */
function synapse_compute_user_profile_stats($pdo, int $userId): array {
    $quizCount = 0;
    try {
        $qStmt = $pdo->prepare("SELECT COUNT(*) FROM quiz_records WHERE user_id = :uid");
        $qStmt->execute(['uid' => $userId]);
        $quizCount = (int)$qStmt->fetchColumn();
    } catch (Exception $e) {}

    $notesCount = 0;
    try {
        $nStmt = $pdo->prepare("SELECT COUNT(*) FROM study_notes WHERE user_id = :uid");
        $nStmt->execute(['uid' => $userId]);
        $notesCount = (int)$nStmt->fetchColumn();
    } catch (Exception $e) {}

    $compCount = 0;
    try {
        $cStmt = $pdo->prepare("SELECT COUNT(DISTINCT chapter_id) FROM user_chapter_completions WHERE user_id = :uid");
        $cStmt->execute(['uid' => $userId]);
        $compCount = (int)$cStmt->fetchColumn();
    } catch (Exception $e) {}

    $lessonDoneCount = 0;
    try {
        $lStmt = $pdo->prepare("SELECT COUNT(*) FROM user_lesson_progress WHERE user_id = :uid AND is_completed = 1");
        $lStmt->execute(['uid' => $userId]);
        $lessonDoneCount = (int)$lStmt->fetchColumn();
    } catch (Exception $e) {}

    $streakDays = 0;
    try {
        $stStmt = $pdo->prepare("SELECT streak_days FROM user_learning_stats WHERE user_id = :uid LIMIT 1");
        $stStmt->execute(['uid' => $userId]);
        $stRow = $stStmt->fetch(PDO::FETCH_ASSOC);
        if ($stRow) {
            $streakDays = max(0, (int)($stRow['streak_days'] ?? 0));
        }
    } catch (Exception $e) {}

    if ($streakDays === 0) {
        try {
            $sStmt = $pdo->prepare("SELECT COUNT(DISTINCT study_date) FROM study_sessions WHERE user_id = :uid");
            $sStmt->execute(['uid' => $userId]);
            $streakDays = max(0, (int)$sStmt->fetchColumn());
        } catch (Exception $e) {}
    }

    $unlockedMap = [];
    try {
        $uStmt = $pdo->prepare("SELECT badge_id FROM user_achievements WHERE user_id = :uid");
        $uStmt->execute(['uid' => $userId]);
        while ($r = $uStmt->fetch(PDO::FETCH_ASSOC)) {
            $unlockedMap[(int)$r['badge_id']] = true;
        }
    } catch (Exception $e) {}

    $effectiveComp = max($compCount, $lessonDoneCount);
    $badgeStates = [
        1 => ($effectiveComp > 0 || isset($unlockedMap[1])),
        2 => ($streakDays >= 3 || isset($unlockedMap[2])),
        3 => ($quizCount > 0 || isset($unlockedMap[3])),
        4 => ($notesCount > 0 || isset($unlockedMap[4])),
        5 => (($effectiveComp >= 3 && $quizCount >= 1) || isset($unlockedMap[5])),
        6 => ($streakDays > 0 || $effectiveComp > 0 || isset($unlockedMap[6])),
        7 => ($effectiveComp >= 5 || isset($unlockedMap[7])),
        8 => isset($unlockedMap[8]),
    ];
    $unlockedCount = count(array_filter($badgeStates));
    $milestoneTotal = $unlockedCount > 0 ? $unlockedCount : ($quizCount + $notesCount + $effectiveComp);

    return [
        'quiz_count' => $quizCount,
        'notes_count' => $notesCount,
        'streak_days' => $streakDays,
        'user_streak' => $streakDays . ' Day Streak 🔥',
        'milestones_count' => $milestoneTotal,
        'achievements_count' => $milestoneTotal . ' milestones',
    ];
}
