<?php
require_once 'config/db.php';

date_default_timezone_set('Asia/Manila');

echo "Database connected successfully!";
echo "<br>PHP Server Date and Time: " . date("Y-m-d H:i:s");
?>