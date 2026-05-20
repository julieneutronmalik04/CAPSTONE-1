<?php
header('Content-Type: application/json');
ini_set('display_errors', 0);
error_reporting(E_ALL);

try {
    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/../config/session.php';

    requireLogin();

    $method = $_SERVER['REQUEST_METHOD'];
    $role = getRole();
    $uid = getUserId();
    $pdo = getDB();


    function nextResCode(PDO $pdo): string
    {
        $cols = $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN);
        $col = in_array('res_code', $cols, true) ? 'res_code' : 'res_id';
        $stmt = $pdo->query("SELECT $col FROM reservations ORDER BY id DESC LIMIT 1");
        $last = $stmt->fetchColumn();
        if (!$last)
            return 'RES-001';
        preg_match('/(\d+)$/', $last, $m);
        return 'RES-' . str_pad((int) ($m[1] ?? 0) + 1, 3, '0', STR_PAD_LEFT);
    }

    function notifyReservation(PDO $pdo, string $type, string $title, string $body, int $targetUserId = 0, string $targetRole = ''): void
    {
        try {
            // Notify all admins
            try {
                $pdo->prepare(
                    'INSERT INTO admin_notifications (user_id, type, title, body, link_ref) VALUES (NULL, ?, ?, ?, ?)'
                )->execute([$type, $title, $body, 'reservations']);
            } catch (PDOException) {
                // Fallback to single notifications table if role-specific doesn't exist
                $pdo->prepare(
                    'INSERT INTO notifications (user_id, type, title, body, link_ref) VALUES (NULL, ?, ?, ?, ?)'
                )->execute([$type, $title, $body, 'reservations']);
            }

            // Notify specific target user
            if ($targetUserId > 0 && !empty($targetRole)) {
                $table = $targetRole === 'faculty' ? 'faculty_notifications' :
                         ($targetRole === 'maintenance' ? 'maintenance_notifications' : 'notifications');
                try {
                    $pdo->prepare(
                        "INSERT INTO $table (user_id, type, title, body, link_ref) VALUES (?, ?, ?, ?, ?)"
                    )->execute([$targetUserId, $type, $title, $body, 'my-reservations']);
                } catch (PDOException) {
                    // Fallback if table doesn't exist
                    $pdo->prepare(
                        'INSERT INTO notifications (user_id, type, title, body, link_ref) VALUES (?, ?, ?, ?, ?)'
                    )->execute([$targetUserId, $type, $title, $body, 'my-reservations']);
                }
            }
        } catch (PDOException $e) {
            error_log('[GCST] notifyReservation failed: ' . $e->getMessage());
        }
    }

    function ensureClassSchedulesTableForConflicts(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS class_schedules (
                id INT AUTO_INCREMENT PRIMARY KEY,
                year_section VARCHAR(80) NOT NULL,
                subject_name VARCHAR(160) NOT NULL,
                day_of_week VARCHAR(3) NOT NULL,
                start_time TIME NOT NULL,
                end_time TIME NOT NULL,
                room_code VARCHAR(50) NOT NULL,
                room_name VARCHAR(160) NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_schedule_lookup (room_code, day_of_week, start_time, end_time),
                INDEX idx_schedule_section (year_section)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    function classScheduleDayFromDate(string $date): string
    {
        return [
            'Mon' => 'M',
            'Tue' => 'T',
            'Wed' => 'W',
            'Thu' => 'Th',
            'Fri' => 'F',
            'Sat' => 'S',
        ][date('D', strtotime($date))] ?? '';
    }

    function attachClassScheduleConflicts(PDO $pdo, array $reservations): array
    {
        if (!$reservations) {
            return $reservations;
        }

        ensureClassSchedulesTableForConflicts($pdo);

        $roomCols = $pdo->query("SHOW COLUMNS FROM rooms")->fetchAll(PDO::FETCH_COLUMN);
        $roomCodeCol = in_array('room_code', $roomCols, true) ? 'room_code' : 'room_id';
        $roomLookup = $pdo->prepare("SELECT $roomCodeCol AS room_code FROM rooms WHERE id = ? OR $roomCodeCol = ? LIMIT 1");

        $stmt = $pdo->prepare(
            "SELECT year_section, subject_name, start_time, end_time, room_code
             FROM class_schedules
             WHERE room_code = ? AND day_of_week = ?
               AND start_time < ? AND end_time > ?
             ORDER BY start_time ASC
             LIMIT 1"
        );

        foreach ($reservations as &$reservation) {
            $day = classScheduleDayFromDate((string) ($reservation['res_date'] ?? ''));
            $roomRef = (string) ($reservation['display_room_id'] ?? $reservation['room_code'] ?? $reservation['room_id'] ?? '');
            if (!$day || empty($reservation['time_start']) || empty($reservation['time_end'])) {
                $reservation['schedule_conflict'] = null;
                continue;
            }

            $roomCandidates = array_filter(array_unique([
                $roomRef,
                (string) ($reservation['room_code'] ?? ''),
                (string) ($reservation['room_id'] ?? ''),
            ]));

            if ($roomRef !== '') {
                $roomLookup->execute([(int) $roomRef, $roomRef]);
                $canonicalRoomCode = $roomLookup->fetchColumn();
                if ($canonicalRoomCode) {
                    $roomCandidates[] = (string) $canonicalRoomCode;
                }
            }

            $conflict = null;
            foreach (array_unique($roomCandidates) as $candidate) {
                $stmt->execute([$candidate, $day, $reservation['time_end'], $reservation['time_start']]);
                $conflict = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($conflict) {
                    break;
                }
            }

            $reservation['schedule_conflict'] = $conflict;
            $reservation['schedule_conflict_label'] = $conflict
                ? 'Conflict with ' . $conflict['year_section'] . ' Regular Class'
                : null;
        }
        unset($reservation);

        return $reservations;
    }

    if ($method === 'GET') {
        $cols = $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN);
        $resIdCol = in_array('res_code', $cols, true) ? 'res_code' : 'res_id';
        $roomCodeCol = in_array('room_code', $cols, true) ? 'room_code' : 'room_id';

        $id = (int) get('id');
        $search = get('search');
        $status = get('status');
        $date = get('date');

        if ($id) {
            $stmt = $pdo->prepare(
                "SELECT *, $resIdCol AS display_res_id, $roomCodeCol AS display_room_id FROM reservations WHERE id = ? LIMIT 1"
            );
            $stmt->execute([$id]);
            $r = $stmt->fetch();
            if (!$r)
                jsonResponse(false, 'Reservation not found.', [], 404);
            if ($role === 'faculty' && (int) $r['faculty_id'] !== $uid) {
                jsonResponse(false, 'Access denied.', [], 403);
            }
            jsonResponse(true, 'OK', ['reservation' => $r]);
            exit;
        }

        $upcoming = get('upcoming');
        if ($upcoming) {
            $sql = "SELECT *, $resIdCol AS display_res_id, $roomCodeCol AS display_room_id FROM reservations WHERE res_date >= CURRENT_DATE AND status = 'Approved'";
            if ($role === 'faculty') {
                $sql .= " AND faculty_id = " . (int)$uid;
            }
            $sql .= " ORDER BY res_date ASC, time_start ASC LIMIT 5";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute();
            $reservations = $stmt->fetchAll();
            if ($role === 'admin') {
                $reservations = attachClassScheduleConflicts($pdo, $reservations);
            }
            
            // For admin dashboard stats, we might still want the stats even in upcoming preview, but typically preview doesn't use stats. 
            // We'll return them just in case.
            $stats = null;
            if ($role === 'admin') {
                $raw = $pdo->query("SELECT status, COUNT(*) c FROM reservations GROUP BY status")->fetchAll();
                $stats = ['total' => 0, 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0, 'Cancelled' => 0];
                foreach ($raw as $r) {
                    $stats[$r['status']] = (int) $r['c'];
                    $stats['total'] += (int) $r['c'];
                }
            }
            jsonResponse(true, 'OK', ['reservations' => $reservations, 'stats' => $stats]);
            exit;
        }

        $sql = "SELECT *, $resIdCol AS display_res_id, $roomCodeCol AS display_room_id FROM reservations WHERE 1=1";
        $params = [];

        if ($role === 'faculty') {
            $sql .= ' AND faculty_id = ?';
            $params[] = $uid;
        }
        if ($search !== '') {
            $sql .= " AND ($resIdCol LIKE ? OR faculty_name LIKE ? OR $roomCodeCol LIKE ? OR room_name LIKE ? OR purpose LIKE ?)";
            $like = "%$search%";
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ($status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        if ($date !== '') {
            $sql .= ' AND res_date = ?';
            $params[] = $date;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $reservations = $stmt->fetchAll();
        if ($role === 'admin') {
            $reservations = attachClassScheduleConflicts($pdo, $reservations);
        }

        $stats = null;
        if ($role === 'admin') {
            $raw = $pdo->query("SELECT status, COUNT(*) c FROM reservations GROUP BY status")->fetchAll();
            $stats = ['total' => 0, 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0, 'Cancelled' => 0];
            foreach ($raw as $r) {
                $stats[$r['status']] = (int) $r['c'];
                $stats['total'] += (int) $r['c'];
            }
        }

        jsonResponse(true, 'OK', ['reservations' => $reservations, 'stats' => $stats]);
        exit;
    }

    if ($method === 'POST') {
        requireLogin('faculty');

        $body = null;
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body)) {
                jsonResponse(false, 'Invalid JSON payload.');
            }
        }

        $room_ref = $_POST['room_id'] ?? $_POST['room_code'] ?? $_POST['room'] ?? $body['room_id'] ?? $body['room_code'] ?? $body['room'] ?? null;
        $res_date = $_POST['res_date'] ?? $_POST['reservation_date'] ?? $body['res_date'] ?? $body['reservation_date'] ?? null;
        $time_start = $_POST['time_start'] ?? $_POST['start_time'] ?? $body['time_start'] ?? $body['start_time'] ?? null;
        $time_end = $_POST['time_end'] ?? $_POST['end_time'] ?? $body['time_end'] ?? $body['end_time'] ?? null;
        $purpose = $_POST['purpose'] ?? $body['purpose'] ?? null;
        $attendees = isset($_POST['attendees'])
            ? (int) $_POST['attendees']
            : (int) ($body['attendees'] ?? 1);

        if (!$room_ref || !$res_date || !$time_start || !$time_end) {
            jsonResponse(false, 'Missing required fields. room_id, res_date, time_start and time_end are required.');
        }

        if ($time_start >= $time_end) {
            jsonResponse(false, 'End time must be after start time.');
        }

        if (strtotime($res_date) < strtotime(date('Y-m-d'))) {
            jsonResponse(false, 'Reservation date cannot be in the past.');
        }

        $roomCols = $pdo->query("SHOW COLUMNS FROM rooms")->fetchAll(PDO::FETCH_COLUMN);
        $roomCol = in_array('room_code', $roomCols, true) ? 'room_code' : 'room_id';
        $selectCols = 'id, room_name, status, capacity';
        if (in_array('room_code', $roomCols, true)) {
            $selectCols .= ', room_code';
        }

        $roomStmt = $pdo->prepare("SELECT $selectCols FROM rooms WHERE $roomCol = ? LIMIT 1");
        $roomStmt->execute([$room_ref]);
        $room = $roomStmt->fetch(PDO::FETCH_ASSOC);

        if (!$room) {
            jsonResponse(false, 'Room not found.');
        }

        if ($room['status'] === 'Under Maintenance') {
            jsonResponse(false, 'Selected room is currently under maintenance.');
        }

        if ($attendees > (int) $room['capacity']) {
            jsonResponse(false, "Room capacity is {$room['capacity']} — attendees exceed capacity.");
        }

        $resCols = $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN);
        $reservationRoomCol = in_array('room_code', $resCols, true) ? 'room_code' : 'room_id';
        $reservationDateCol = in_array('res_date', $resCols, true) ? 'res_date' : (in_array('reservation_date', $resCols, true) ? 'reservation_date' : 'res_date');
        $reservationStartCol = in_array('time_start', $resCols, true) ? 'time_start' : (in_array('start_time', $resCols, true) ? 'start_time' : 'time_start');
        $reservationEndCol = in_array('time_end', $resCols, true) ? 'time_end' : (in_array('end_time', $resCols, true) ? 'end_time' : 'time_end');
        $reservationRoomInsertCol = $reservationRoomCol === 'room_code' ? 'room_code' : 'room_id';

        $roomMatchValue = $reservationRoomCol === 'room_code'
            ? ($room['room_code'] ?? $room_ref)
            : (int) $room['id'];

        $conflict = $pdo->prepare(
            "SELECT id FROM reservations
             WHERE $reservationRoomCol = ? AND $reservationDateCol = ? AND status IN ('Approved', 'Pending')
               AND $reservationStartCol < ? AND $reservationEndCol > ?
             LIMIT 1"
        );
        $conflict->execute([$roomMatchValue, $res_date, $time_end, $time_start]);
        if ($conflict->fetch()) {
            jsonResponse(false, 'That room is already reserved during the selected time slot.');
        }

        $columns = [
            'faculty_id',
            'faculty_name',
            $reservationRoomInsertCol,
            'room_name',
            $reservationDateCol,
            $reservationStartCol,
            $reservationEndCol,
            'purpose',
            'attendees',
            'status',
        ];
        $params = [
            $uid,
            getUserName(),
            $reservationRoomInsertCol === 'room_code' ? ($room['room_code'] ?? $room_ref) : (int) $room['id'],
            $room['room_name'],
            $res_date,
            $time_start,
            $time_end,
            $purpose ?: null,
            $attendees,
            'Pending'
        ];

        if (in_array('res_code', $resCols, true)) {
            array_unshift($columns, 'res_code');
            array_unshift($params, nextResCode($pdo));
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $stmt = $pdo->prepare('INSERT INTO reservations (' . implode(', ', $columns) . ") VALUES ($placeholders)");

        try {
            $stmt->execute($params);
        } catch (PDOException $e) {
            jsonResponse(false, $e->getMessage());
        }

        $newId = (int) $pdo->lastInsertId();

        notifyReservation(
            $pdo,
            'reservation_new',
            'New Reservation Request',
            getUserName() . " requested {$room['room_name']} on " . date('M d, Y', strtotime($res_date)) . " ($time_start–$time_end)."
        );

        logActivity($pdo, 'SUBMIT_RESERVATION', "res:$newId", "Reservation by " . getUserName());

        jsonResponse(true, 'Reservation submitted! Awaiting admin approval.', ['reservation_id' => $newId]);
        exit;
    }

    if ($method === 'PATCH') {
        $b = bodyJson();
        $id = (int) ($b['id'] ?? 0);
        $action = $b['action'] ?? '';
        $admin_note = clean($b['admin_note'] ?? '');

        if (!$id) {
            jsonResponse(false, 'Reservation ID required.');
        }

        // Faculty can only cancel/archive their own reservations
        if ($role === 'faculty') {
            $chk = $pdo->prepare('SELECT faculty_id FROM reservations WHERE id = ? LIMIT 1');
            $chk->execute([$id]);
            $res_owner = $chk->fetchColumn();
            if ((int) $res_owner !== $uid) {
                jsonResponse(false, 'Access denied.', [], 403);
            }
        }

        // Admin-only actions
        if (in_array($action, ['approve', 'reject'], true)) {
            requireLogin('admin');
        }

        if (!in_array($action, ['approve', 'reject', 'cancel', 'archive'], true)) {
            jsonResponse(false, 'Valid actions: approve, reject, cancel, archive.');
        }

        $resStmt = $pdo->prepare('SELECT * FROM reservations WHERE id = ? LIMIT 1');
        $resStmt->execute([$id]);
        $res = $resStmt->fetch();
        if (!$res) {
            jsonResponse(false, 'Reservation not found.');
        }

        // Status validation
        if ($action === 'archive') {
            if ($res['status'] !== 'Approved' && $res['status'] !== 'Completed') {
                jsonResponse(false, 'Can only archive completed or approved past reservations.');
            }
        } elseif ($action === 'cancel') {
            if ($res['status'] === 'Cancelled') {
                jsonResponse(false, 'Reservation is already cancelled.');
            }
        } elseif (in_array($action, ['approve', 'reject'])) {
            if ($res['status'] !== 'Pending') {
                jsonResponse(false, "Reservation is already {$res['status']}.");
            }
        }

        // Handle archive action
        if ($action === 'archive') {
            try {
                $archived = in_array('archived', $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN), true) ? 1 : 0;
                if ($archived) {
                    $pdo->prepare('UPDATE reservations SET archived = 1, updated_at = NOW() WHERE id = ?')->execute([$id]);
                } else {
                    $pdo->prepare('UPDATE reservations SET status = "Archived", updated_at = NOW() WHERE id = ?')->execute([$id]);
                }
            } catch (PDOException $e) {
                jsonResponse(false, 'Failed to archive: ' . $e->getMessage());
            }
            logActivity($pdo, 'ARCHIVE_RESERVATION', "res:$id", "Archived by " . getUserName());
            jsonResponse(true, 'Reservation archived.');
            exit;
        }

        // Handle cancel action
        if ($action === 'cancel') {
            if (in_array('cancelled_at', $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN), true)) {
                $pdo->prepare('UPDATE reservations SET status = "Cancelled", cancelled_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$id]);
            } else {
                $pdo->prepare('UPDATE reservations SET status = "Cancelled", updated_at = NOW() WHERE id = ?')->execute([$id]);
            }

            // Notify admin if cancelled by faculty
            if ($role === 'faculty') {
                $facultyName = getUserName();
                try {
                    $pdo->prepare(
                        'INSERT INTO admin_notifications (user_id, type, title, body, link_ref) VALUES (NULL, ?, ?, ?, ?)'
                    )->execute(['reservation_cancel', 'Reservation Cancelled', "$facultyName cancelled reservation #{$id}", 'reservations']);
                } catch (PDOException) {
                    try {
                        $pdo->prepare(
                            'INSERT INTO notifications (user_id, type, title, body, link_ref) VALUES (NULL, ?, ?, ?, ?)'
                        )->execute(['reservation_cancel', 'Reservation Cancelled', "$facultyName cancelled reservation #{$id}", 'reservations']);
                    } catch (PDOException) {}
                }
            }

            logActivity($pdo, 'CANCEL_RESERVATION', "res:$id", "Cancelled by " . getUserName());
            jsonResponse(true, 'Reservation cancelled.');
            exit;
        }

        // Handle admin approve/reject/cancel
        $newStatus = match ($action) {
            'approve' => 'Approved',
            'reject' => 'Rejected',
            'cancel' => 'Cancelled',
        };

        if ($newStatus === 'Approved') {
            $resCols = $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN);
            $roomCodeCol = in_array('room_code', $resCols, true) ? 'room_code' : 'room_id';
            $roomRef = $res['room_code'] ?? $res['room_id'] ?? '';
            $conflict = $pdo->prepare(
                "SELECT id FROM reservations
                 WHERE $roomCodeCol = ? AND res_date = ? AND status = 'Approved'
                   AND id != ? AND time_start < ? AND time_end > ?
                 LIMIT 1"
            );
            $conflict->execute([$roomRef, $res['res_date'], $id, $res['time_end'], $res['time_start']]);
            if ($conflict->fetch()) {
                jsonResponse(false, 'Conflict: another approved reservation overlaps this time slot.');
            }
        }

        $pdo->prepare(
            'UPDATE reservations SET status = ?, admin_note = ?, reviewed_by = ?, reviewed_at = NOW(), updated_at = NOW() WHERE id = ?'
        )->execute([$newStatus, $admin_note ?: null, getUserId(), $id]);

        $facultyId = (int) ($res['faculty_id'] ?? 0);
        $roomLabel = $res['room_name'] ?? ($res['room_code'] ?? '');
        $resLabel = $res['res_code'] ?? ($res['res_id'] ?? "#{$id}");

        notifyReservation(
            $pdo,
            "reservation_$action",
            "Reservation $newStatus",
            "Reservation $resLabel for $roomLabel has been $newStatus." . ($admin_note ? " Note: $admin_note" : ''),
            $facultyId,
            'faculty'  
        );

        logActivity($pdo, strtoupper("RES_$action"), "res:$id", "$resLabel → $newStatus");
        jsonResponse(true, "Reservation $newStatus.");
        exit;
    }

    if ($method === 'DELETE') {
        requireLogin('admin');

        parse_str(file_get_contents('php://input'), $b);
        $id = (int) ($b['id'] ?? 0);
        if (!$id)
            jsonResponse(false, 'Reservation ID required.');

        $pdo->prepare('DELETE FROM reservations WHERE id = ?')->execute([$id]);
        logActivity($pdo, 'DELETE_RESERVATION', "res:$id");
        jsonResponse(true, 'Reservation deleted.');
    }

    jsonResponse(false, 'Method not allowed.', [], 405);

} catch (Throwable $e) {
    error_log("[GCST Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Internal Server Error: ' . $e->getMessage()
    ]);
    exit;
}
