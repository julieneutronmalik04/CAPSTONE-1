<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/session.php';

if (!isLoggedIn()) jsonResponse(false, 'Not authenticated.', [], 401);

jsonResponse(true, 'OK', [
    'user_id'   => getUserId(),
    'username'  => $_SESSION['username']  ?? '',
    'full_name' => getUserName(),
    'role'      => getRole(),
]);