<?php
require_once __DIR__ . '/backend/config/db.php';

$pdo = getDB();

// Create users table if it doesn't exist
$createUsersTableSQL = "CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100),
    role ENUM('admin', 'faculty', 'maintenance') DEFAULT 'faculty',
    is_active BOOLEAN DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)";

$pdo->exec($createUsersTableSQL);
echo "✅ Users table exists or was created.\n\n";

// Check if admin user exists
$stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND role = ?");
$stmt->execute(['admin', 'admin']);

if ($stmt->fetch()) {
    echo "✅ Admin user already exists with username 'admin'\n";
} else {
    // Create admin user with password 'admin' (hashed with bcrypt)
    $hashedPassword = password_hash('admin', PASSWORD_BCRYPT);
    $insertStmt = $pdo->prepare("INSERT INTO users (username, password, full_name, role, is_active) VALUES (?, ?, ?, ?, ?)");
    $insertStmt->execute(['admin', $hashedPassword, 'Administrator', 'admin', 1]);
    echo "✅ Created admin user:\n";
    echo "   Username: admin\n";
    echo "   Password: admin\n";
}

echo "\n✅ Setup complete! You can now log in.\n";
?>
