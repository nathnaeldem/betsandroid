<?php
// Database configuration
$dbHost = 'localhost';
$dbName = 'shopmgmt';
$dbUser = 'nyvjzrsb_shopmgmt';
$dbPass = '69rLztX2x4R6bmPAUbxY';

// Connect to the database
$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName);

// Check for connection errors
if ($mysqli->connect_error) {
    die("Connection failed: " . $mysqli->connect_error);
}

header('Content-Type: text/plain');
header('Content-Disposition: attachment; filename="' . $dbName . '.sql"');

$tables = array();
$result = $mysqli->query("SHOW TABLES");
while ($row = $result->fetch_row()) {
    $tables[] = $row[0];
}

$sqlScript = "";
foreach ($tables as $table) {
    // Drop table if exists statement
    $sqlScript .= "DROP TABLE IF EXISTS `$table`;\n\n";

    // Table structure
    $query = "SHOW CREATE TABLE `$table`";
    $result = $mysqli->query($query);
    $row = $result->fetch_row();
    $sqlScript .= $row[1] . ";\n\n";

    // Get table data
    $query = "SELECT * FROM `$table`";
    $result = $mysqli->query($query);

    $columnCount = $result->field_count;

    // Format data as INSERT statements
    for ($i = 0; $i < $result->num_rows; $i++) {
        $row = $result->fetch_row();
        $sqlScript .= "INSERT INTO `$table` VALUES(";
        for ($j = 0; $j < $columnCount; $j++) {
            if (isset($row[$j])) {
                $sqlScript .= '"' . $mysqli->real_escape_string($row[$j]) . '"';
            } else {
                $sqlScript .= 'NULL';
            }
            if ($j < ($columnCount - 1)) {
                $sqlScript .= ',';
            }
        }
        $sqlScript .= ");\n";
    }
    $sqlScript .= "\n";
}

echo $sqlScript;
$mysqli->close();
?>
