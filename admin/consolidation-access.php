<?php
require_once '../includes/session-check.php';
checkRole(['Admin']);
header('Location: ' . BASE_URL . '/admin/staff-access.php', true, 303);
exit;
