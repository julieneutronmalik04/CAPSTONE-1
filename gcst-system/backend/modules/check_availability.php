<?php

header('Content-Type: application/json');
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/session.php';

requireLogin('faculty');

$pdo = getDB();

try {
    $roomRef = get('room_id');
    $resDate = get('res_date');
    $timeStart = get('time_start');
    $timeEnd = get('time_end');
    $attendees = (int) get('attendees', '0');

    if ($roomRef === '') {
        jsonResponse(false, 'Room is required.');
    }

    $roomCols = $pdo->query("SHOW COLUMNS FROM rooms")->fetchAll(PDO::FETCH_COLUMN);
    $roomCodeCol = in_array('room_code', $roomCols, true) ? 'room_code' : 'room_id';
    $roomSelectCols = "id, room_name, capacity, status, $roomCodeCol AS room_code";

    $roomStmt = $pdo->prepare("SELECT $roomSelectCols FROM rooms WHERE $roomCodeCol = ? LIMIT 1");
    $roomStmt->execute([$roomRef]);
    $room = $roomStmt->fetch(PDO::FETCH_ASSOC);

    if (!$room) {
        jsonResponse(false, 'Room not found.');
    }

    $capacity = (int) $room['capacity'];
    $capacityExceeded = $attendees > 0 && $attendees > $capacity;
    $conflict = false;

    if ($resDate !== '' && $timeStart !== '' && $timeEnd !== '' && $timeStart < $timeEnd) {
        $resCols = $pdo->query("SHOW COLUMNS FROM reservations")->fetchAll(PDO::FETCH_COLUMN);
        $reservationRoomCol = in_array('room_code', $resCols, true) ? 'room_code' : 'room_id';
        $reservationDateCol = in_array('res_date', $resCols, true) ? 'res_date' : (in_array('reservation_date', $resCols, true) ? 'reservation_date' : 'res_date');
        $reservationStartCol = in_array('time_start', $resCols, true) ? 'time_start' : (in_array('start_time', $resCols, true) ? 'start_time' : 'time_start');
        $reservationEndCol = in_array('time_end', $resCols, true) ? 'time_end' : (in_array('end_time', $resCols, true) ? 'end_time' : 'time_end');

        $roomMatchValue = $reservationRoomCol === 'room_code' ? $room['room_code'] : (int) $room['id'];
        $conflictStmt = $pdo->prepare(
            "SELECT id FROM reservations
             WHERE $reservationRoomCol = ?
               AND $reservationDateCol = ?
               AND status IN ('Approved', 'Pending')
               AND $reservationStartCol < ?
               AND $reservationEndCol > ?
             LIMIT 1"
        );
        $conflictStmt->execute([$roomMatchValue, $resDate, $timeEnd, $timeStart]);
        $conflict = (bool) $conflictStmt->fetch();
    }

    jsonResponse(true, 'OK', [
        'room' => [
            'id' => (int) $room['id'],
            'room_code' => $room['room_code'],
            'room_name' => $room['room_name'],
            'capacity' => $capacity,
            'status' => $room['status'],
        ],
        'capacity_exceeded' => $capacityExceeded,
        'capacity' => $capacity,
        'conflict' => $conflict,
    ]);
} catch (Throwable $e) {
    error_log('[GCST] check_availability failed: ' . $e->getMessage());
    jsonResponse(false, 'Could not check room availability.');
}

