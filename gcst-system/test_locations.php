<?php
require_once __DIR__ . '/backend/config/db.php';

$pdo = getDB();

try {
    // First, try to create the locations table if it doesn't exist
    $createTableSQL = "CREATE TABLE IF NOT EXISTS locations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        location_name VARCHAR(100) NOT NULL UNIQUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )";
    
    $pdo->exec($createTableSQL);
    echo "✅ Locations table exists or was created.\n\n";
    
    // Check if locations table has any data
    $stmt = $pdo->query("SELECT COUNT(*) as total FROM locations");
    $result = $stmt->fetch();
    $locationCount = $result['total'] ?? 0;
    
    echo "🔍 Current Location Count: " . $locationCount . "\n\n";
    
    if ($locationCount === 0) {
        echo "⚠️  No locations found! Adding test locations...\n\n";
        
        $testLocations = [
            'Building A - 1st Floor',
            'Building A - 2nd Floor',
            'Building A - 3rd Floor',
            'Building B - Ground Floor',
            'Building B - Basement',
            'Building C - Rooftop Lab',
            'Main Auditorium'
        ];
        
        $insertStmt = $pdo->prepare("INSERT INTO locations (location_name) VALUES (?)");
        foreach ($testLocations as $loc) {
            $insertStmt->execute([$loc]);
            echo "✅ Added: $loc\n";
        }
        
        echo "\n📊 Total locations added: " . count($testLocations) . "\n";
    } else {
        echo "✅ Locations found!\n\n";
        $stmt = $pdo->query("SELECT id, location_name FROM locations ORDER BY location_name ASC");
        $locations = $stmt->fetchAll();
        foreach ($locations as $loc) {
            echo "   • " . $loc['location_name'] . "\n";
        }
    }
    
    echo "\n✅ Setup complete! The dropdown should now work.\n";
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
}
?>
