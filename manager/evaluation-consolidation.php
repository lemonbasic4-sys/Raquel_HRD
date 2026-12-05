<?php
require_once __DIR__.'/../includes/session-check.php';
checkRole(['HR Manager']);
require __DIR__.'/../includes/evaluation-consolidation-page.php';
