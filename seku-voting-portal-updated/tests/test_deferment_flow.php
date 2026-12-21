<?php
declare(strict_types=1);

$databasePath = sys_get_temp_dir() . '/seku-deferment-test-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('SEKU_SQLITE_PATH=' . $databasePath);
putenv('SEKU_INITIAL_DATA_SQL=');
putenv('SEKU_ENABLE_DEMO_TRANSCRIPTS=0');
putenv('SESSION_SECRET=local-test-key-only');
putenv('ML_PYTHON=' . (getenv('ML_PYTHON') ?: 'python3'));
register_shutdown_function(static function () use ($databasePath): void {
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path)) unlink($path);
    }
});

require_once dirname(__DIR__) . '/db.php';

function expectTest(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function runPage(string $sessionId, array $sessionData, string $page, string $method, array $post = []): string
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    unset($_SESSION);
    session_id($sessionId);
    session_start();
    $_SESSION = $sessionData;
    session_write_close();

    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $post;
    $_FILES = [];
    ob_start();
    include dirname(__DIR__) . '/' . $page;
    return (string)ob_get_clean();
}

$db = getDB();
$election = getActiveElection($db);
expectTest((bool)$election, 'an active election exists');
$electionId = (int)$election['election_id'];
$academicYear = getElectionAcademicYear($db, $election);

$timezone = new DateTimeZone('Africa/Nairobi');
$today = new DateTimeImmutable('today', $timezone);
$semesterStart = $today->format('Y-m-d');
$semesterEnd = $today->modify('+10 days')->format('Y-m-d');
$adminSession = [
    'admin_logged_in' => true,
    'admin_username' => 'test-admin',
    'admin_csrf' => 'admin-csrf-token',
];

$scheduleHtml = runPage('seku-admin-session-0', $adminSession, 'admin-dashboard.php', 'POST', [
    'action' => 'save_first_semester_schedule',
    'academic_year' => $academicYear,
    'semester_start_date' => $semesterStart,
    'first_semester_end_date' => $semesterEnd,
    'electoral_college_results_announced_at' => '',
    'activity_confirmed' => '1',
    'activity_signature' => 'Test Chief Registrar',
    'csrf_token' => 'admin-csrf-token',
]);
expectTest(str_contains($scheduleHtml, 'Election calendar saved'), 'the Chief Registrar schedule form saves the first-semester end date');
$savedSchedule = getElectionSemesterSchedule($db, $electionId);
expectTest(($savedSchedule['second_semester_start_date'] ?? '') === $semesterEnd, 'the first-semester end date is stored as the second-semester start date');
$savedRanges = getElectionSemesterDateRanges($savedSchedule);
expectTest(
    $savedRanges
        && $savedRanges['first_end']->format('Y-m-d') === $semesterEnd
        && $savedRanges['second_start']->format('Y-m-d') === $semesterEnd,
    'the calendar ends Semester 1 on the same date Semester 2 starts'
);

$constitutionStmt = $db->prepare("INSERT INTO constitutions
    (academic_year, version_number, original_filename, mime_type, file_size, sha256,
     file_content, uploaded_by, signer_name, is_current)
    VALUES (?, 1, 'test.pdf', 'application/pdf', 4, ?, ?, 'test-admin', 'Test Registrar', 1)");
$constitutionStmt->execute([$academicYear, hash('sha256', 'test'), 'test']);
$db->prepare("UPDATE elections SET applications_open=0, applications_ever_opened=1,
    applications_blocked_by_constitution=0 WHERE election_id=?")
    ->execute([$electionId]);

$studentStmt = $db->prepare("SELECT * FROM students WHERE admission_number='G128/9001/2026' LIMIT 1");
$studentStmt->execute();
$student = $studentStmt->fetch();
expectTest((bool)$student, 'the example deferred student G128/9001/2026 exists');
expectTest(isDeferredApplicationBlocked($student), 'the example deferred student is blocked before Chief Registrar activation');

$closedHtml = runPage('seku-admin-session-closed', $adminSession, 'admin-dashboard.php', 'POST', [
    'action' => 'activate_deferred_student',
    'admission_number' => 'G128/9001/2026',
    'certificate_verified' => '1',
    'activity_confirmed' => '1',
    'activity_signature' => 'Test Chief Registrar',
    'csrf_token' => 'admin-csrf-token',
]);
expectTest(str_contains($closedHtml, 'Application is already closed'), 'the approval seat notifies that the application is already closed');
$stillBlocked = $db->query("SELECT * FROM students WHERE admission_number='G128/9001/2026' LIMIT 1")->fetch();
expectTest(isDeferredApplicationBlocked($stillBlocked), 'a deferred student stays blocked after the application period closes');

$reopenHtml = runPage('seku-admin-session-reopen', $adminSession, 'admin-dashboard.php', 'POST', [
    'action' => 'emergency_reopen_applications',
    'emergency_reason' => 'Emergency reopening to activate a deferred student with a valid certificate.',
    'activity_confirmed' => '1',
    'activity_signature' => 'Test Chief Registrar',
    'csrf_token' => 'admin-csrf-token',
]);
expectTest(str_contains($reopenHtml, 'emergency-reopened'), 'the Chief Registrar can emergency-reopen applications');
$reopenedElection = getActiveElection($db);
expectTest((int)$reopenedElection['applications_open'] === 1, 'applications are open after emergency reopening');

$adminHtml = runPage('seku-admin-session-1', $adminSession, 'admin-dashboard.php', 'POST', [
    'action' => 'activate_deferred_student',
    'admission_number' => 'G128/9001/2026',
    'certificate_verified' => '1',
    'activity_confirmed' => '1',
    'activity_signature' => 'Test Chief Registrar',
    'csrf_token' => 'admin-csrf-token',
]);
expectTest(str_contains($adminHtml, 'is now activated for candidate application'), 'the Chief Registrar approval seat activates the deferred student during the open application period');

$activated = $db->query("SELECT * FROM students WHERE admission_number='G128/9001/2026' LIMIT 1")->fetch();
expectTest(!isDeferredApplicationBlocked($activated), 'activation removes the candidate application block');
expectTest($activated['deferment_cleared_by'] === 'Test Chief Registrar', 'the activation records the Chief Registrar signature');
$activity = $db->query("SELECT action, outcome, target_ref, signer_name FROM admin_activity_log ORDER BY activity_id DESC LIMIT 1")->fetch();
expectTest($activity['action'] === 'activate_deferred_student', 'the activation is written to the signed activity record');
expectTest($activity['outcome'] === 'completed', 'the signed activity record marks the activation completed');
expectTest($activity['target_ref'] === 'deferred-student:G128/9001/2026', 'the signed activity record stores the student reference');

$delegatePositionId = (int)$db->query("SELECT p.position_id
    FROM positions p
    JOIN students s ON s.dept_id = p.dept_id
    WHERE p.election_id = {$electionId} AND p.position_type = 'Delegate'
      AND s.admission_number = 'G128/9001/2026'
    LIMIT 1")->fetchColumn();
expectTest($delegatePositionId > 0, 'the example student has a delegate seat');

$studentHtml = runPage('seku-student-session-1', [
    'logged_in' => true,
    'user_id' => (int)$activated['student_id'],
    'admission_number' => 'G128/9001/2026',
    'candidate_csrf' => 'student-csrf-token',
], 'candidate.php', 'POST', [
    'apply' => '1',
    'csrf_token' => 'student-csrf-token',
    'position_id' => $delegatePositionId,
    'campaign_statement' => 'Test campaign for an activated deferred student.',
    'vice_chair_admission' => '',
]);
expectTest(str_contains($studentHtml, 'Application submitted and automatically approved'), 'the activated deferred student can apply under normal applicant rules');
expectTest(str_contains($studentHtml, 'Deferment clearance confirmed by the Chief Registrar'), 'the applicant checklist records the Chief Registrar clearance');
$candidate = $db->query("SELECT c.application_status, c.student_id
    FROM candidates c
    JOIN positions p ON p.position_id = c.position_id
    WHERE p.election_id = {$electionId} AND c.student_id = " . (int)$activated['student_id'] . "
    LIMIT 1")->fetch();
expectTest((bool)$candidate, 'the activated deferred student application is stored');
expectTest($candidate['application_status'] === 'Approved', 'the activated deferred student application still follows automatic system approval');

fwrite(STDOUT, "PASS: deferment activation through the Chief Registrar approval seat and candidate application flow\n");
