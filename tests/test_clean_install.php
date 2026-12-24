<?php
declare(strict_types=1);

$databasePath = sys_get_temp_dir() . '/seku-portal-test-' . bin2hex(random_bytes(6)) . '.sqlite';
putenv('SEKU_SQLITE_PATH=' . $databasePath);
putenv('SEKU_INITIAL_DATA_SQL=');
putenv('SEKU_ENABLE_DEMO_TRANSCRIPTS=0');
putenv('SESSION_SECRET=local-test-key-only');
register_shutdown_function(static function () use ($databasePath): void {
    foreach ([$databasePath, $databasePath . '-wal', $databasePath . '-shm'] as $path) {
        if (is_file($path)) unlink($path);
    }
});

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/data-quality-ml.php';
require_once dirname(__DIR__) . '/countdown.php';

function expectTest(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$db = getDB();
$schoolCount = (int)$db->query("SELECT COUNT(*) FROM schools WHERE is_active=1")->fetchColumn();
$departmentCount = (int)$db->query("SELECT COUNT(*) FROM departments WHERE is_active=1")->fetchColumn();
$studentCount = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();
$electionCount = (int)$db->query("SELECT COUNT(*) FROM elections")->fetchColumn();
$scienceDepartment = $db->query("SELECT dept_id, school_id FROM departments
    WHERE dept_name='Department of Science and Computing' AND admission_prefix='G128' LIMIT 1")->fetch();

expectTest($schoolCount === 8, 'clean setup creates the eight active schools');
expectTest($departmentCount === 33, 'clean setup creates the full active department catalog');
expectTest($studentCount === 4, 'clean setup seeds four example deferred students');
expectTest($electionCount === 1, 'clean setup creates the starter election');
expectTest((bool)$scienceDepartment, 'clean setup includes Science and Computing at G128');

$deferredCount = (int)$db->query("SELECT COUNT(*) FROM students WHERE is_deferred=1 AND deferment_cleared_at IS NULL")->fetchColumn();
expectTest($deferredCount === 4, 'all four example deferred students start awaiting Chief Registrar activation');
$exampleDeferred = $db->query("SELECT * FROM students WHERE admission_number='G128/9001/2026' LIMIT 1")->fetch();
expectTest((bool)$exampleDeferred, 'a known example deferred admission number is available');
expectTest(isDeferredApplicationBlocked($exampleDeferred), 'an uncleared deferred student is blocked from candidate applications');
expectTest(
    str_contains(getDeferredApplicationBlockMessage(), 'Deferment Student Applicants Approval Seat'),
    'the block message directs the student to the Chief Registrar approval seat'
);
$deferredBeforeReport = checkVoterEligibility($db, (int)$exampleDeferred['student_id']);
expectTest(!$deferredBeforeReport['eligible'], 'a deferred student must report to school before voting');
$db->prepare("UPDATE students SET reported_to_school=1, academic_status='Active', registered_current_semester=1 WHERE student_id=?")
    ->execute([(int)$exampleDeferred['student_id']]);
$deferredAfterReport = checkVoterEligibility($db, (int)$exampleDeferred['student_id']);
expectTest($deferredAfterReport['eligible'], 'reporting to school lets a deferred student vote');
$deferredAverage = getStudentAcademicAverage($db, (int)$exampleDeferred['student_id']);
expectTest(($deferredAverage['average_percent'] ?? 0) >= 50, 'example deferred students have a C-average record for normal applicant checks');
$db->prepare("UPDATE students SET deferment_cleared_at=datetime('now'), deferment_cleared_by='Test Chief Registrar' WHERE student_id=?")
    ->execute([(int)$exampleDeferred['student_id']]);
$clearedDeferred = $db->query("SELECT * FROM students WHERE student_id=" . (int)$exampleDeferred['student_id'])->fetch();
expectTest(!isDeferredApplicationBlocked($clearedDeferred), 'Chief Registrar activation removes the candidate application block');
$semesterRange = getElectionSemesterDateRanges([
    'semester_start_date' => '2026-09-01',
    'second_semester_start_date' => '2027-01-15',
]);
expectTest($semesterRange !== null, 'the semester calendar builds date ranges');
expectTest($semesterRange['first_end']->format('Y-m-d') === '2027-01-15', 'the first-semester end date is the second-semester start date');
expectTest($semesterRange['second_start']->format('Y-m-d') === '2027-01-15', 'the second semester starts on the Chief Registrar first-semester end date');
expectTest($semesterRange['second_end']->format('Y-m-d') === '2027-05-14', 'the second semester lasts four calendar months');
$countdownElection = [
    'vote_session'       => 'none',
    'app_open_start'     => '2026-12-21 09:00:00',
    'app_open_end'       => '2026-12-22 09:00:00',
    'session1_start_time'=> '2026-12-23 09:00:00',
    'session1_end_time'  => '2026-12-24 09:00:00',
    'session2_start_time'=> '2026-12-25 09:00:00',
    'session2_end_time'  => '2026-12-26 09:00:00',
];
$countdownNow = strtotime('2026-12-21 10:00:00');
$countdownPhases = getElectionCountdownPhases($countdownElection, true);
$cdApp = getCountdownPhaseState($countdownPhases[0], $countdownNow);
expectTest($cdApp['state'] === 'closing' && str_starts_with($cdApp['text'], 'Applications close in'), 'the application countdown shows time until applications close');
$cdS1 = getCountdownPhaseState($countdownPhases[1], $countdownNow);
expectTest($cdS1['state'] === 'upcoming' && str_starts_with($cdS1['text'], 'Session 1 opens in'), 'the Session 1 countdown shows time until it begins');
$countdownElection['vote_session'] = 'session1';
$cdS1Live = getCountdownPhaseState(getElectionCountdownPhases($countdownElection, false)[1], $countdownNow);
expectTest($cdS1Live['state'] === 'closing' && str_starts_with($cdS1Live['text'], 'Session 1 closes in'), 'the Session 1 countdown changes to time until it ends');
$countdownElection['vote_session'] = 'session2';
$cdS2Live = getCountdownPhaseState(getElectionCountdownPhases($countdownElection, false)[2], strtotime('2026-12-25 10:00:00'));
expectTest($cdS2Live['state'] === 'closing' && str_starts_with($cdS2Live['text'], 'Session 2 closes in'), 'the Session 2 countdown shows time until it ends');
$countdownElection['vote_session'] = 'session2_closed';
$cdS2Done = getCountdownPhaseState(getElectionCountdownPhases($countdownElection, false)[2], strtotime('2026-12-27 10:00:00'));
expectTest($cdS2Done['state'] === 'closed', 'the Session 2 countdown shows ended after it closes');
$countdownHtml = renderElectionCountdowns($countdownElection, false);
expectTest(str_contains($countdownHtml, 'Election Countdowns') && str_contains($countdownHtml, 'data-cd-phase'), 'the countdown widget renders its cards and script');
expectTest(
    runLocalDataQualityReview($db)['status'] === 'insufficient_data',
    'the ML panel reports insufficient data when the roster is empty'
);
expectTest(
    generateCertificateAccessToken(12, 3, 4) === generateCertificateAccessToken(12, 3, 4),
    'certificate links use a stable HMAC for the same scoped certificate'
);
expectTest(
    generateCertificateAccessToken(12, 3, 4) !== generateCertificateAccessToken(12, 3, 5),
    'certificate tokens are scoped to the specific position'
);

$deptId = (int)$scienceDepartment['dept_id'];
$schoolId = (int)$scienceDepartment['school_id'];
$admissionNumber = 'G126/0001/2024';
$studentInsert = $db->prepare("INSERT INTO students
    (admission_number, first_name, surname, gender, nationality, national_id, tribe, email, phone,
     school_id, dept_id, year_of_study, semester, grade, semester_fee, registration_date)
    VALUES (?, 'Demo', 'Student', 'X', 'Test', ?, 'Test', ?, '0700000000', ?, ?, 1, 1, 'A', 0, '2026-12-04')");
$studentInsert->execute([
    $admissionNumber,
    'TEST-ID-0001',
    'student-0001@example.test',
    $schoolId,
    $deptId,
]);

$db->prepare("UPDATE departments SET dept_name='Department of ICT', dept_code='G126',
    admission_prefix='G126' WHERE dept_id=?")->execute([$deptId]);
$db->prepare("UPDATE positions SET position_name='Department of ICT Delegate'
    WHERE dept_id=? AND position_type='Delegate'")->execute([$deptId]);
$db->exec("DELETE FROM schema_migrations
    WHERE migration_id IN ('seku-ict-admission-prefix-g128-v1', 'seku-ict-department-science-computing-v1')");
syncIctAdmissionPrefixG128($db);
syncScienceAndComputingDepartmentName($db);

$preserved = $db->prepare("SELECT s.admission_number, d.dept_id, d.dept_name, d.admission_prefix,
    p.position_name
    FROM students s
    JOIN departments d ON d.dept_id=s.dept_id
    JOIN positions p ON p.dept_id=d.dept_id AND p.position_type='Delegate'
    WHERE s.admission_number=? LIMIT 1");
$preserved->execute([$admissionNumber]);
$migratedRecord = $preserved->fetch();
expectTest((bool)$migratedRecord, 'department migration retains the student and delegate position');
expectTest($migratedRecord['admission_number'] === $admissionNumber, 'historical admission numbers remain unchanged');
expectTest((int)$migratedRecord['dept_id'] === $deptId, 'the existing department identity is retained');
expectTest($migratedRecord['dept_name'] === 'Department of Science and Computing', 'the department label is renamed');
expectTest($migratedRecord['admission_prefix'] === 'G128', 'the department catalog prefix remains G128');
expectTest(
    $migratedRecord['position_name'] === 'Department of Science and Computing Delegate',
    'delegate position labels follow the renamed department'
);

$departmentRows = $db->query("SELECT dept_id, school_id FROM departments
    WHERE is_active=1 ORDER BY sort_order, dept_name LIMIT 8")->fetchAll();
$fakeStudent = $db->prepare("INSERT INTO students
    (admission_number, first_name, surname, gender, nationality, national_id, tribe, email, phone,
     school_id, dept_id, year_of_study, semester, grade, semester_fee, registration_date)
    VALUES (?, 'Test', 'Record', 'X', 'Test', ?, 'Test', ?, ?, ?, ?, 1, 1, 'A', 0, '2026-12-04')");
$sequence = 2;
foreach ($departmentRows as $index => $departmentRow) {
    $deptIdForReview = (int)$departmentRow['dept_id'];
    $countStmt = $db->prepare("SELECT COUNT(*) FROM students WHERE dept_id=?");
    $countStmt->execute([$deptIdForReview]);
    $existingCount = (int)$countStmt->fetchColumn();
    while ($existingCount < 5) {
        $phone = $index === 7 ? '' : '070000' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT);
        $fakeStudent->execute([
            'TEST/' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT) . '/2026',
            'TEST-ID-' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT),
            'review-' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT) . '@example.test',
            $phone,
            (int)$departmentRow['school_id'],
            $deptIdForReview,
        ]);
        $existingCount++;
        $sequence++;
    }
}

$review = runLocalDataQualityReview($db);
expectTest(($review['status'] ?? '') === 'ok', 'local ML runs when at least eight departments have enough records');
expectTest((int)($review['assessed_departments'] ?? 0) >= 8, 'ML uses only departments meeting the minimum record count');
expectTest(is_array($review['anomalies'] ?? null), 'ML returns a structured advisory result');
foreach (($review['anomalies'] ?? []) as $anomaly) {
    expectTest(
        !array_key_exists('email', $anomaly)
        && !array_key_exists('phone', $anomaly)
        && !array_key_exists('admission_number', $anomaly)
        && !array_key_exists('student_name', $anomaly),
        'ML response contains no individual student information'
    );
}

fwrite(STDOUT, "PASS: clean install, department migration, certificate tokens, and local ML review\n");
