<?php
$page_title = 'HR Manager Audit Trail';
require_once '../includes/session-check.php';
checkRole(['President and CEO']);
require_once '../includes/functions.php';
require_once '../includes/header.php';
require_once '../includes/audit-trail-monitor.php';
require_once '../includes/footer.php';
