<?php

declare(strict_types=1);

// ============================================================================
// HANDLERS DE ASISTENCIA SEMANAL, SESIONES PROGRAMADAS Y ASISTENCIA POR CURSO
// ============================================================================

function handleGetWeeklyAttendance(PDO $pdo): never
{
    requireRole(['admin', 'profesor']);

    $stmt = $pdo->query(
        'SELECT id, day_label, day_order, present_pct, absent_pct
         FROM attendance_stats
         ORDER BY day_order ASC'
    );

    $stats = array_map(static fn(array $s): array => [
        'id'          => (int) $s['id'],
        'day_label'   => $s['day_label'],
        'day_order'   => (int) $s['day_order'],
        'present_pct' => (int) $s['present_pct'],
        'absent_pct'  => (int) $s['absent_pct'],
    ], $stmt->fetchAll());

    jsonResponse($stats);
}

function handleGetCourseAttendance(PDO $pdo, int $courseId): never
{
    assertCourseManageAccess($pdo, $courseId);

    $sessionsStmt = $pdo->prepare(
        'SELECT id, session_date, topic
         FROM course_sessions
         WHERE course_id = :cid
         ORDER BY session_date DESC, id DESC'
    );
    $sessionsStmt->execute(['cid' => $courseId]);
    $sessions = array_map(static fn(array $s): array => [
        'id'           => (int) $s['id'],
        'session_date' => (string) $s['session_date'],
        'topic'        => $s['topic'],
    ], $sessionsStmt->fetchAll());

    $requestedDate = trim((string) ($_GET['date'] ?? ''));
    $validDates = array_column($sessions, 'session_date');

    if ($requestedDate !== '' && in_array($requestedDate, $validDates, true)) {
        $date = $requestedDate;
    } else {
        $date = $validDates[0] ?? '';
    }

    $stuStmt = $pdo->prepare(
        "SELECT DISTINCT u.id AS student_id, u.user_code, u.name
         FROM enrollments e
         INNER JOIN users u ON u.id = e.student_id
         WHERE e.course_id = :cid AND e.status = 'enrolled'
         ORDER BY u.name ASC"
    );
    $stuStmt->execute(['cid' => $courseId]);
    $enrolledStudents = $stuStmt->fetchAll();

    $statusByStudent = [];
    if ($date !== '') {
        $dayStmt = $pdo->prepare(
            'SELECT student_id, status
             FROM course_attendance
             WHERE course_id = :cid AND session_date = :session_date'
        );
        $dayStmt->execute(['cid' => $courseId, 'session_date' => $date]);
        foreach ($dayStmt->fetchAll() as $dr) {
            $statusByStudent[(int) $dr['student_id']] = $dr['status'];
        }
    }

    $pctStmt = $pdo->prepare(
        "SELECT student_id,
                COUNT(*) AS total_sessions,
                SUM(CASE WHEN status IN ('present', 'late') THEN 1 ELSE 0 END) AS attended_sessions
         FROM course_attendance
         WHERE course_id = :cid
         GROUP BY student_id"
    );
    $pctStmt->execute(['cid' => $courseId]);
    $pctByStudent = [];
    foreach ($pctStmt->fetchAll() as $pr) {
        $total = (int) $pr['total_sessions'];
        $attended = (int) $pr['attended_sessions'];
        $pctByStudent[(int) $pr['student_id']] = $total > 0 ? round(($attended / $total) * 100, 1) : 100.0;
    }

    $records = array_map(static function (array $s) use ($statusByStudent, $pctByStudent): array {
        $sid = (int) $s['student_id'];
        return [
            'student_id'     => $sid,
            'user_code'      => $s['user_code'],
            'name'           => $s['name'],
            'status'         => $statusByStudent[$sid] ?? 'present',
            'attendance_pct' => $pctByStudent[$sid] ?? 100.0,
        ];
    }, $enrolledStudents);

    jsonResponse([
        'date'     => $date,
        'sessions' => $sessions,
        'records'  => $records,
    ]);
}

function handleSaveCourseAttendance(PDO $pdo, int $courseId): never
{
    assertCourseManageAccess($pdo, $courseId);
    $body = getJsonBody();

    $date = trim((string) ($body['date'] ?? ''));
    $records = $body['records'] ?? [];

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($records)) {
        jsonResponse(['error' => 'Fecha o lista de asistencia inválida.'], 400);
    }

    // Verifica que la sesión haya sido programada por el administrador
    $sessionCheck = $pdo->prepare(
        'SELECT id FROM course_sessions WHERE course_id = :cid AND session_date = :sdate LIMIT 1'
    );
    $sessionCheck->execute(['cid' => $courseId, 'sdate' => $date]);
    if (!$sessionCheck->fetch()) {
        jsonResponse(['error' => 'Solo se puede registrar asistencia en sesiones programadas por el administrador.'], 403);
    }

    $upsert = $pdo->prepare(
        'INSERT INTO course_attendance (course_id, student_id, session_date, status)
         VALUES (:cid, :sid, :sdate, :status)
         ON DUPLICATE KEY UPDATE status = VALUES(status)'
    );

    foreach ($records as $rec) {
        $sid = (int) ($rec['student_id'] ?? 0);
        $status = (string) ($rec['status'] ?? 'present');
        if ($sid <= 0 || !in_array($status, ['present', 'late', 'absent'], true)) {
            continue;
        }
        $upsert->execute([
            'cid'    => $courseId,
            'sid'    => $sid,
            'sdate'  => $date,
            'status' => $status,
        ]);
    }

    jsonResponse(['message' => 'Asistencia guardada correctamente.', 'date' => $date]);
}

function handleCreateCourseSession(PDO $pdo, int $courseId): never
{
    $auth = requireRole(['admin']);
    $course = fetchCourseRow($pdo, $courseId);
    if ($course === null) {
        jsonResponse(['error' => 'Curso no encontrado.'], 404);
    }

    $body = getJsonBody();
    $sessionDate = trim((string) ($body['session_date'] ?? ''));
    $topic = trim((string) ($body['topic'] ?? 'Sesión de clase'));
    if ($topic === '') {
        $topic = 'Sesión de clase';
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sessionDate)) {
        jsonResponse(['error' => 'Debe indicar una fecha válida (YYYY-MM-DD).'], 400);
    }

    $dup = $pdo->prepare(
        'SELECT id FROM course_sessions WHERE course_id = :cid AND session_date = :sdate LIMIT 1'
    );
    $dup->execute(['cid' => $courseId, 'sdate' => $sessionDate]);
    if ($dup->fetch()) {
        jsonResponse(['error' => 'Ya existe una sesión programada para esa fecha.'], 409);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO course_sessions (course_id, session_date, topic, created_by)
         VALUES (:cid, :sdate, :topic, :creator)'
    );
    $stmt->execute([
        'cid'     => $courseId,
        'sdate'   => $sessionDate,
        'topic'   => $topic,
        'creator' => (int) $auth['sub'],
    ]);

    jsonResponse([
        'id'           => (int) $pdo->lastInsertId(),
        'session_date' => $sessionDate,
        'topic'        => $topic,
    ], 201);
}

function handleDeleteCourseSession(PDO $pdo, int $courseId, int $sessionId): never
{
    requireRole(['admin']);

    $stmt = $pdo->prepare('DELETE FROM course_sessions WHERE id = :id AND course_id = :cid');
    $stmt->execute(['id' => $sessionId, 'cid' => $courseId]);

    if ($stmt->rowCount() === 0) {
        jsonResponse(['error' => 'Sesión programada no encontrada.'], 404);
    }

    http_response_code(204);
    exit;
}
