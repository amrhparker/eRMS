<?php
session_start();
session_unset();
session_destroy();
header(isset($_GET['timeout']) ? "Location: login.php?timeout=1" : "Location: login.php");
exit();
?>