<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/equipment_predictions.php';

requireLogin(['admin', 'maintenance']);
header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$pdo    = getDB();

if ($method === 'GET') {
    $status = get('status');
    $search = get('search');
    
    $sql    = "SELECT b.*, e.equip_code, e.name as equip_name,
                      CASE
                        WHEN b.status = 'Borrowed'
                         AND NOW() > TIMESTAMP(b.expected_return_date, b.expected_return_time)
                        THEN 'Overdue'
                        ELSE b.status
                      END AS current_status
               FROM borrowed b 
               JOIN equipment e ON b.equipment_id = e.id 
               WHERE 1=1";
    $params = [];
    
    if ($status !== '') {
        $sql .= " AND b.status = ?";
        $params[] = $status;
    }
    if ($search !== '') {
        $sql .= " AND (e.equip_code LIKE ? OR e.name LIKE ? OR b.borrower_name LIKE ? OR b.department LIKE ?)";
        $like = "%$search%";
        array_push($params, $like, $like, $like, $like);
    }
    
    $sql .= " ORDER BY b.created_at DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $borrowings = $stmt->fetchAll();
    
    $raw = $pdo->query(
        "SELECT
            CASE
              WHEN status = 'Borrowed'
               AND NOW() > TIMESTAMP(expected_return_date, expected_return_time)
              THEN 'Overdue'
              ELSE status
            END AS current_status,
            COUNT(*) c
         FROM borrowed
         GROUP BY current_status"
    )->fetchAll();
    $stats = ['total' => 0, 'Borrowed' => 0, 'Overdue' => 0, 'Returned' => 0, 'Returned (Damaged)' => 0];
    foreach ($raw as $r) {
        $stats[$r['current_status']] = (int)$r['c'];
        $stats['total']     += (int)$r['c'];
    }
    
    jsonResponse(true, 'OK', ['borrowings' => $borrowings, 'stats' => $stats]);
}

if ($method === 'POST') {
    $equip_code           = post('equip_code'); 
    $borrower_name        = post('borrower_name');
    $department           = post('department');
    $borrow_date          = post('borrow_date');
    $time_out             = post('time_out');
    $expected_return_date = post('expected_return_date');
    $expected_return_time = post('expected_return_time');
    $purpose              = post('purpose');

    if (!$equip_code || !$borrower_name || !$borrow_date || !$time_out || !$expected_return_date || !$expected_return_time) {
        jsonResponse(false, 'Required fields: Equipment Code, Borrower, Dates, and Times.');
    }

    $outTimestamp = strtotime("$borrow_date $time_out");
    $inTimestamp  = strtotime("$expected_return_date $expected_return_time");
    
    if ($outTimestamp >= $inTimestamp) {
        jsonResponse(false, 'Expected Return must be AFTER Time Out.');
    }

    $eqStmt = $pdo->prepare('SELECT id, name, status FROM equipment WHERE equip_code = ? LIMIT 1');
    $eqStmt->execute([$equip_code]);
    $equipment = $eqStmt->fetch();
    
    if (!$equipment) {
        jsonResponse(false, "Equipment code '$equip_code' not found.");
    }
    if ($equipment['status'] === 'Damaged' || $equipment['status'] === 'Under Repair') {
        jsonResponse(false, "Cannot borrow equipment. Current status: {$equipment['status']}");
    }

    $conflict = $pdo->prepare("
        SELECT id, borrower_name, borrow_date, time_out, expected_return_date, expected_return_time
        FROM borrowed
        WHERE equipment_id = ? AND status = 'Borrowed'
          AND TIMESTAMP(borrow_date, time_out) < ?
          AND TIMESTAMP(expected_return_date, expected_return_time) > ?
        LIMIT 1
    ");
    
    $reqEndStr   = "$expected_return_date $expected_return_time";
    $reqStartStr = "$borrow_date $time_out";
    
    $conflict->execute([$equipment['id'], $reqEndStr, $reqStartStr]);
    $overlap = $conflict->fetch();
    
    if ($overlap) {
        $overlapStart = date('M d, Y h:i A', strtotime("{$overlap['borrow_date']} {$overlap['time_out']}"));
        $overlapEnd   = date('M d, Y h:i A', strtotime("{$overlap['expected_return_date']} {$overlap['expected_return_time']}"));
        jsonResponse(false, "Scheduling Conflict: This equipment is already scheduled for {$overlap['borrower_name']} from $overlapStart to $overlapEnd.");
    }

    $stmt = $pdo->prepare(
        'INSERT INTO borrowed (
            equipment_id, borrower_name, department, 
            borrow_date, time_out, expected_return_date, expected_return_time, purpose, status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $equipment['id'],
        $borrower_name,
        $department ?: null,
        $borrow_date,
        $time_out,
        $expected_return_date,
        $expected_return_time,
        $purpose ?: null,
        'Borrowed'
    ]);
    
    $newId = (int)$pdo->lastInsertId();
    
    $pdo->prepare("UPDATE equipment SET status = 'In Use' WHERE id = ?")->execute([$equipment['id']]);
    updateEquipmentPredictions($pdo, (int)$equipment['id']);
    
    logActivity($pdo, 'CREATE_BORROWING', "borrow:$newId", "Borrower: $borrower_name, Equipment: $equip_code");
    jsonResponse(true, 'Equipment borrowing recorded successfully.');
}

if ($method === 'PATCH') {
    $b               = bodyJson();
    $id              = (int)($b['id'] ?? 0);
    $action          = $b['action'] ?? '';
    $returnCondition = $b['return_condition'] ?? 'good';

    if (!$id || $action !== 'return') {
        jsonResponse(false, 'Valid ID and action are required.');
    }
    if (!in_array($returnCondition, ['good', 'damaged'], true)) {
        jsonResponse(false, 'Returned equipment condition must be good or damaged.');
    }

    $stmt = $pdo->prepare(
        "SELECT b.status, b.equipment_id, e.equip_code, e.name AS equip_name
         FROM borrowed b
         JOIN equipment e ON e.id = b.equipment_id
         WHERE b.id = ?"
    );
    $stmt->execute([$id]);
    $borrowing = $stmt->fetch();
    
    if (!$borrowing) {
        jsonResponse(false, 'Borrowing record not found.');
    }
    if (strpos($borrowing['status'], 'Returned') === 0) {
        jsonResponse(false, 'This equipment has already been returned.');
    }

    $borrowStatus = $returnCondition === 'damaged' ? 'Returned (Damaged)' : 'Returned';
    $equipStatus  = $returnCondition === 'damaged' ? 'Damaged' : 'Available';

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE borrowed SET status = ?, actual_time_in = NOW() WHERE id = ?")->execute([$borrowStatus, $id]);

        if ($returnCondition === 'damaged') {
            $pdo->prepare("UPDATE equipment SET status = 'Damaged' WHERE id = ?")->execute([$borrowing['equipment_id']]);
        } else {
            $conflictStmt = $pdo->prepare("SELECT id FROM borrowed WHERE equipment_id = ? AND status = 'Borrowed' LIMIT 1");
            $conflictStmt->execute([$borrowing['equipment_id']]);

            if (!$conflictStmt->fetch()) {
                $pdo->prepare("UPDATE equipment SET status = 'Available' WHERE id = ? AND status = 'In Use'")->execute([$borrowing['equipment_id']]);
            } else {
                $equipStatus = 'In Use';
            }
        }

        $pdo->commit();
        updateEquipmentPredictions($pdo, (int)$borrowing['equipment_id']);
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonResponse(false, 'Unable to mark equipment as returned: ' . $e->getMessage());
    }

    logActivity($pdo, 'RETURN_EQUIPMENT', "borrow:$id", "Returned equipment ID: {$borrowing['equipment_id']} ($borrowStatus)");
    jsonResponse(true, 'Equipment marked as returned.', [
        'borrowing_status' => $borrowStatus,
        'equipment_status' => $equipStatus,
        'equipment' => [
            'id' => (int)$borrowing['equipment_id'],
            'equip_code' => $borrowing['equip_code'],
            'name' => $borrowing['equip_name'],
        ],
    ]);
}

if ($method === 'DELETE') {
    requireLogin('admin');
    parse_str(file_get_contents('php://input'), $b);
    $id = (int)($b['id'] ?? 0);
    
    if (!$id) jsonResponse(false, 'ID is required.');
    
    $pdo->prepare('DELETE FROM borrowed WHERE id = ?')->execute([$id]);
    logActivity($pdo, 'DELETE_BORROWING', "borrow:$id");
    jsonResponse(true, 'Borrowing record deleted.');
}

jsonResponse(false, 'Method not allowed.', [], 405);
