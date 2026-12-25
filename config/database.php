<?php
date_default_timezone_set("Asia/Kuala_Lumpur");
$db_host = "localhost";
$db_user = "root";
$db_pass = "1234"; 
$db_name = "ermsDB";

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$conn->set_charset("utf8mb4");
$conn->query("SET time_zone = '+08:00'");
?>
