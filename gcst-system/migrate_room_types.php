<?php
require_once __DIR__ . '/backend/config/db.php';

$pdo = getDB();

try {
    // Update the ENUM constraint for the type column to include new room types
    $alterSQL = "ALTER TABLE rooms 
                 MODIFY COLUMN type ENUM('Classroom','Laboratory','Conference Room','Lecture Hall','Office','Comfort Room','Canteen') 
                 NOT NULL DEFAULT 'Classroom'";
    
    $pdo->exec($alterSQL);
    echo "✅ Successfully updated the 'type' column ENUM constraint.\n\n";
    echo "New allowed types:\n";
    echo "  • Classroom\n";
    echo "  • Laboratory\n";
    echo "  • Conference Room\n";
    echo "  • Lecture Hall\n";
    echo "  • Office\n";
    echo "  • Comfort Room (NEW)\n";
    echo "  • Canteen (NEW)\n\n";
    echo "✅ The Room Directory table will now correctly display all room types.\n";
    
} catch (Exception $e) {
    echo "❌ Error updating database schema: " . $e->getMessage() . "\n";
}
?>
