<?php
session_start();
if (!empty($_SESSION['user_id']) && !empty($_SESSION['user_name'])) {
    header("Location: dashboard.php");
} else {
    session_unset();
    session_destroy();
    header("Location: login.php");
}
exit();
?>
