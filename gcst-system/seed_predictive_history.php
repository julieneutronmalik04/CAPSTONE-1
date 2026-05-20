<?php

require_once __DIR__ . '/backend/config/db.php';

$pdo = getDB();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$seedMarker = 'Historical analytics seed';
$today = new DateTimeImmutable('2026-05-20');
$startDate = $today->modify('-89 days');
$endDate = $today->modify('-1 day');

function fetchRows(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function fetchValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function chooseWeighted(array $items, int $seed): array
{
    $totalWeight = array_sum(array_column($items, 'weight'));
    $cursor = $seed % max(1, $totalWeight);
    foreach ($items as $item) {
        $cursor -= (int) $item['weight'];
        if ($cursor < 0) {
            return $item;
        }
    }
    return $items[0];
}

function addMinutes(string $time, int $minutes): string
{
    return (new DateTimeImmutable('2000-01-01 ' . $time))
        ->modify("+{$minutes} minutes")
        ->format('H:i:s');
}

function reservationVolume(int $dayIndex, int $weekday): int
{
    if ($weekday >= 6) {
        return $dayIndex % 11 === 0 ? 1 : 0;
    }

    $base = match (true) {
        $dayIndex < 25 => 1,
        $dayIndex < 55 => 2,
        default => 3,
    };

    if (in_array($weekday, [2, 3, 4], true)) {
        $base++;
    }
    if ($dayIndex % 9 === 0) {
        $base++;
    }

    return min(5, $base);
}

function borrowingVolume(int $dayIndex, int $weekday): int
{
    if ($weekday >= 6) {
        return $dayIndex % 13 === 0 ? 1 : 0;
    }

    $base = match (true) {
        $dayIndex < 30 => 1,
        $dayIndex < 60 => 2,
        default => 3,
    };

    if (in_array($weekday, [1, 3], true)) {
        $base++;
    }
    if ($dayIndex % 10 === 0) {
        $base++;
    }

    return min(5, $base);
}

$alreadySeeded = (int) fetchValue(
    $pdo,
    "SELECT COUNT(*) FROM activity_log WHERE action = 'SEED_PREDICTIVE_HISTORY' AND details LIKE ?",
    ["%{$seedMarker}%"]
);

if ($alreadySeeded > 0) {
    echo "Predictive analytics historical seed already exists. No new rows inserted.\n";
    exit;
}

$facultyUsers = fetchRows(
    $pdo,
    "SELECT id, full_name FROM users WHERE role = 'faculty' AND is_active = 1 ORDER BY id"
);
$adminId = fetchValue($pdo, "SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1") ?: null;
$maintenanceId = fetchValue($pdo, "SELECT id FROM users WHERE role = 'maintenance' AND is_active = 1 ORDER BY id LIMIT 1") ?: null;

$rooms = fetchRows(
    $pdo,
    "SELECT id, room_code, room_name, type, capacity, location
     FROM rooms
     WHERE type IN ('Classroom', 'Laboratory', 'Lecture Hall', 'Conference Room')
       AND status <> 'Under Maintenance'
       AND capacity >= 15
     ORDER BY id"
);

$equipment = fetchRows(
    $pdo,
    "SELECT id, equip_code, name, status
     FROM equipment
     ORDER BY id"
);

if (count($facultyUsers) < 1 || count($rooms) < 5 || count($equipment) < 3) {
    throw new RuntimeException('Not enough users, rooms, or equipment to seed realistic analytics history.');
}

$highDemandCodes = ['GA-310', 'GA-309', 'GD-201', 'GA-407', 'AVR'];
$moderateDemandCodes = ['GA-401', 'GA-403', 'GB-201', 'GB-301', 'GC-301', 'GC-302', 'GLS C-201', 'GD-203'];

$weightedRooms = [];
foreach ($rooms as $room) {
    $weight = 1;
    if (in_array($room['room_code'], $highDemandCodes, true)) {
        $weight = 9;
    } elseif (in_array($room['room_code'], $moderateDemandCodes, true)) {
        $weight = 4;
    } elseif (($room['type'] ?? '') === 'Laboratory') {
        $weight = 5;
    }
    $room['weight'] = $weight;
    $weightedRooms[] = $room;
}

$equipmentWeights = [
    'EQ-001' => 9,
    'EQ-002' => 7,
    'EQ-003' => 8,
    'EQ-004' => 6,
    'EQ-005' => 5,
    'EQ-006' => 4,
    'EQ-008' => 4,
];
$weightedEquipment = [];
foreach ($equipment as $item) {
    $item['weight'] = $equipmentWeights[$item['equip_code']] ?? 1;
    $weightedEquipment[] = $item;
}

$reservationSlots = [
    ['07:30:00', 90],
    ['09:30:00', 90],
    ['11:00:00', 90],
    ['13:00:00', 120],
    ['15:15:00', 90],
    ['17:00:00', 90],
];

$borrowSlots = [
    ['08:00:00', 4],
    ['09:30:00', 3],
    ['11:00:00', 5],
    ['13:30:00', 4],
    ['15:00:00', 3],
];

$reservationInsert = $pdo->prepare(
    "INSERT INTO reservations
     (res_id, res_code, faculty_id, faculty_name, room_id, room_code, room_name, res_date,
      time_start, time_end, purpose, attendees, status, admin_note, reviewed_by, reviewed_at, created_at, updated_at)
     VALUES
     (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);

$borrowInsert = $pdo->prepare(
    "INSERT INTO borrowed
     (equipment_id, borrower_name, department, borrow_date, time_out, expected_return_date,
      expected_return_time, purpose, status, actual_time_in, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);

$conditionInsert = $pdo->prepare(
    "INSERT INTO condition_reports
     (report_code, equipment_id, issue, severity, action_needed, reported_by, status,
      resolution_note, resolved_at, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);

$activityInsert = $pdo->prepare(
    "INSERT INTO activity_log (user_id, action, target, details, ip_address, created_at)
     VALUES (?, ?, ?, ?, ?, ?)"
);

$adminNotificationInsert = $pdo->prepare(
    "INSERT INTO admin_notifications (user_id, type, title, body, link_ref, is_read, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?)"
);

$maintenanceNotificationInsert = $pdo->prepare(
    "INSERT INTO maintenance_notifications (user_id, type, title, body, link_ref, is_read, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?)"
);

$predictionUpsert = $pdo->prepare(
    "INSERT INTO equipment_predictions
     (equipment_id, usage_count, usage_hours, condition_reports, severe_reports, health_score,
      health_status, lifecycle_percent, maintenance_prediction, is_consumable, burn_rate_days,
      reorder_within_days, replenishment_message, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE
       usage_count = VALUES(usage_count),
       usage_hours = VALUES(usage_hours),
       condition_reports = VALUES(condition_reports),
       severe_reports = VALUES(severe_reports),
       health_score = VALUES(health_score),
       health_status = VALUES(health_status),
       lifecycle_percent = VALUES(lifecycle_percent),
       maintenance_prediction = VALUES(maintenance_prediction),
       is_consumable = VALUES(is_consumable),
       burn_rate_days = VALUES(burn_rate_days),
       reorder_within_days = VALUES(reorder_within_days),
       replenishment_message = VALUES(replenishment_message),
       updated_at = VALUES(updated_at)"
);

$departments = ['IT Department', 'Education Department', 'Criminology Department', 'General Education', 'Research Office'];
$purposes = [
    'Lecture session',
    'Laboratory activity',
    'Department meeting',
    'Practical demonstration',
    'Student consultation',
    'Capstone review',
    'Skills assessment',
];
$equipmentPurposes = [
    'Class presentation',
    'Laboratory demonstration',
    'Seminar audio support',
    'Faculty workshop',
    'Student activity documentation',
    'Department meeting setup',
];

$reservationCount = 0;
$borrowCount = 0;
$conditionCount = 0;
$activityCount = 0;
$notificationCount = 0;

$usedRoomSlots = [];
$usedEquipmentSlots = [];
$equipmentUsage = [];
$equipmentHours = [];
$equipmentConditionReports = [];
$equipmentSevereReports = [];

$pdo->beginTransaction();

try {
    for ($dayIndex = 0, $date = $startDate; $date <= $endDate; $dayIndex++, $date = $date->modify('+1 day')) {
        $dateValue = $date->format('Y-m-d');
        $weekday = (int) $date->format('N');

        $dailyReservations = reservationVolume($dayIndex, $weekday);
        for ($i = 0; $i < $dailyReservations; $i++) {
            $room = chooseWeighted($weightedRooms, ($dayIndex * 17) + ($i * 11));
            $slot = $reservationSlots[($dayIndex + $i) % count($reservationSlots)];

            $attempt = 0;
            while (isset($usedRoomSlots[$dateValue][$room['id']][$slot[0]]) && $attempt < 10) {
                $room = chooseWeighted($weightedRooms, ($dayIndex * 23) + ($i * 13) + $attempt);
                $slot = $reservationSlots[($dayIndex + $i + $attempt) % count($reservationSlots)];
                $attempt++;
            }
            if (isset($usedRoomSlots[$dateValue][$room['id']][$slot[0]])) {
                continue;
            }
            $usedRoomSlots[$dateValue][$room['id']][$slot[0]] = true;

            $faculty = $facultyUsers[($dayIndex + $i) % count($facultyUsers)];
            $start = $slot[0];
            $end = addMinutes($start, $slot[1]);
            $createdAt = $date->modify('-' . (2 + (($dayIndex + $i) % 5)) . ' days')->setTime(9 + ($i % 4), 10 + ($dayIndex % 40), 0);
            $status = (($dayIndex + $i) % 17 === 0) ? 'Rejected' : ((($dayIndex + $i) % 29 === 0) ? 'Pending' : 'Approved');
            $reviewedAt = in_array($status, ['Approved', 'Rejected'], true)
                ? $createdAt->modify('+' . (2 + ($i % 5)) . ' hours')->format('Y-m-d H:i:s')
                : null;
            $attendees = min((int) $room['capacity'], max(8, 18 + (($dayIndex * 3 + $i * 7) % max(12, (int) $room['capacity']))));
            $code = 'HRES' . $date->format('ymd') . sprintf('%02d', $i + 1);

            $reservationInsert->execute([
                $code,
                $code,
                (int) $faculty['id'],
                $faculty['full_name'],
                (int) $room['id'],
                $room['room_code'],
                $room['room_name'],
                $dateValue,
                $start,
                $end,
                $seedMarker . ': ' . $purposes[($dayIndex + $i) % count($purposes)],
                $attendees,
                $status,
                $status === 'Rejected' ? 'Historical test record: alternate room suggested.' : null,
                in_array($status, ['Approved', 'Rejected'], true) ? $adminId : null,
                $reviewedAt,
                $createdAt->format('Y-m-d H:i:s'),
                $reviewedAt ?: $createdAt->format('Y-m-d H:i:s'),
            ]);
            $reservationCount++;

            if ($reservationCount % 8 === 0) {
                $activityInsert->execute([
                    (int) $faculty['id'],
                    'RESERVATION_CREATE',
                    'reservation:' . $code,
                    $seedMarker . ': reservation request for ' . $room['room_code'],
                    '127.0.0.1',
                    $createdAt->format('Y-m-d H:i:s'),
                ]);
                $activityCount++;
            }
        }

        $dailyBorrowings = borrowingVolume($dayIndex, $weekday);
        for ($i = 0; $i < $dailyBorrowings; $i++) {
            $item = chooseWeighted($weightedEquipment, ($dayIndex * 19) + ($i * 7));
            $slot = $borrowSlots[($dayIndex + $i) % count($borrowSlots)];

            $attempt = 0;
            while (isset($usedEquipmentSlots[$dateValue][$item['id']][$slot[0]]) && $attempt < 10) {
                $item = chooseWeighted($weightedEquipment, ($dayIndex * 31) + ($i * 5) + $attempt);
                $slot = $borrowSlots[($dayIndex + $i + $attempt) % count($borrowSlots)];
                $attempt++;
            }
            if (isset($usedEquipmentSlots[$dateValue][$item['id']][$slot[0]])) {
                continue;
            }
            $usedEquipmentSlots[$dateValue][$item['id']][$slot[0]] = true;

            $faculty = $facultyUsers[($dayIndex + $i + 1) % count($facultyUsers)];
            $hours = $slot[1];
            $expectedReturn = (new DateTimeImmutable($dateValue . ' ' . $slot[0]))->modify("+{$hours} hours");
            $isRecentActive = $date >= $today->modify('-3 days') && ($i + $dayIndex) % 4 === 0;
            $isDamagedReturn = !$isRecentActive && ($dayIndex + $i) % 23 === 0;
            $status = $isRecentActive ? 'Borrowed' : ($isDamagedReturn ? 'Returned (Damaged)' : 'Returned');
            $actualReturn = $status === 'Borrowed'
                ? null
                : $expectedReturn->modify('+' . (($dayIndex + $i) % 35) . ' minutes')->format('Y-m-d H:i:s');
            $createdAt = (new DateTimeImmutable($dateValue . ' ' . $slot[0]))->modify('-20 minutes');

            $borrowInsert->execute([
                (int) $item['id'],
                $faculty['full_name'],
                $departments[($dayIndex + $i) % count($departments)],
                $dateValue,
                $slot[0],
                $expectedReturn->format('Y-m-d'),
                $expectedReturn->format('H:i:s'),
                $seedMarker . ': ' . $equipmentPurposes[($dayIndex + $i) % count($equipmentPurposes)],
                $status,
                $actualReturn,
                $createdAt->format('Y-m-d H:i:s'),
            ]);
            $borrowCount++;

            $equipmentUsage[$item['id']] = ($equipmentUsage[$item['id']] ?? 0) + 1;
            $equipmentHours[$item['id']] = ($equipmentHours[$item['id']] ?? 0) + $hours;

            if ($isDamagedReturn) {
                $reportCode = 'HCR' . $date->format('ymd') . sprintf('%02d', $i + 1);
                $severity = ($dayIndex % 46 === 0) ? 'High' : 'Medium';
                $conditionInsert->execute([
                    $reportCode,
                    (int) $item['id'],
                    $seedMarker . ': wear observed after frequent classroom use.',
                    $severity,
                    $severity === 'High' ? 'Repair' : 'Monitor',
                    $maintenanceId ?: $adminId ?: (int) $faculty['id'],
                    $severity === 'High' ? 'In Progress' : 'Resolved',
                    $severity === 'High' ? null : 'Checked during historical maintenance cycle.',
                    $severity === 'High' ? null : (new DateTimeImmutable($dateValue . ' 16:30:00'))->format('Y-m-d H:i:s'),
                    (new DateTimeImmutable($dateValue . ' 16:00:00'))->format('Y-m-d H:i:s'),
                ]);
                $conditionCount++;
                $equipmentConditionReports[$item['id']] = ($equipmentConditionReports[$item['id']] ?? 0) + 1;
                if ($severity === 'High') {
                    $equipmentSevereReports[$item['id']] = ($equipmentSevereReports[$item['id']] ?? 0) + 1;
                }

                $maintenanceNotificationInsert->execute([
                    $maintenanceId ?: null,
                    'condition_report',
                    'Equipment condition follow-up',
                    "{$item['equip_code']} needs review after frequent historical use.",
                    'equipment',
                    1,
                    (new DateTimeImmutable($dateValue . ' 16:05:00'))->format('Y-m-d H:i:s'),
                ]);
                $notificationCount++;
            }

            if ($borrowCount % 10 === 0) {
                $activityInsert->execute([
                    $maintenanceId ?: null,
                    'EQUIPMENT_BORROW',
                    'equipment:' . $item['equip_code'],
                    $seedMarker . ': borrowed by ' . $faculty['full_name'],
                    '127.0.0.1',
                    $createdAt->format('Y-m-d H:i:s'),
                ]);
                $activityCount++;
            }
        }
    }

    foreach ($equipment as $item) {
        $usage = (int) ($equipmentUsage[$item['id']] ?? 0);
        $hours = (float) ($equipmentHours[$item['id']] ?? 0);
        $reports = (int) ($equipmentConditionReports[$item['id']] ?? 0);
        $severeReports = (int) ($equipmentSevereReports[$item['id']] ?? 0);
        $health = max(35, 100 - (int) floor($usage * 0.7) - ($reports * 8) - ($severeReports * 10));
        $healthStatus = $health < 60 ? 'Critical' : ($health < 78 ? 'Watch' : 'Healthy');
        $lifecycle = max(25, 100 - (int) floor($hours / 8) - ($reports * 6));
        $maintenancePrediction = ($health < 72 || $usage >= 35) ? 'Maintenance Predicted: Next Month' : null;
        $isConsumable = in_array($item['equip_code'], ['EQ-005'], true) ? 1 : 0;
        $burnRateDays = $isConsumable ? max(7, round(90 / max(1, $usage), 2)) : null;
        $reorderWithin = $isConsumable && $usage >= 12 ? 15 : null;
        $replenishmentMessage = $reorderWithin ? 'Historical usage indicates reorder within 15 days.' : null;

        $predictionUpsert->execute([
            (int) $item['id'],
            $usage,
            $hours,
            $reports,
            $severeReports,
            $health,
            $healthStatus,
            $lifecycle,
            $maintenancePrediction,
            $isConsumable,
            $burnRateDays,
            $reorderWithin,
            $replenishmentMessage,
            $endDate->format('Y-m-d') . ' 18:00:00',
        ]);
    }

    $adminNotificationInsert->execute([
        $adminId ?: null,
        'analytics_seed',
        'Historical analytics data loaded',
        'Predictive analytics now has 90 days of realistic reservation and equipment history.',
        'visual-dashboard',
        1,
        $today->format('Y-m-d') . ' 08:00:00',
    ]);
    $notificationCount++;

    $activityInsert->execute([
        $adminId ?: null,
        'SEED_PREDICTIVE_HISTORY',
        'predictive_analytics',
        "{$seedMarker}: inserted {$reservationCount} reservations, {$borrowCount} borrowings, {$conditionCount} condition reports, and updated equipment predictions.",
        '127.0.0.1',
        $today->format('Y-m-d') . ' 08:05:00',
    ]);
    $activityCount++;

    $pdo->commit();

    echo "Predictive analytics historical seed complete.\n";
    echo "Reservations inserted: {$reservationCount}\n";
    echo "Borrowing records inserted: {$borrowCount}\n";
    echo "Condition reports inserted: {$conditionCount}\n";
    echo "Equipment predictions updated: " . count($equipment) . "\n";
    echo "Activity log rows inserted: {$activityCount}\n";
    echo "Notification rows inserted: {$notificationCount}\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
}

