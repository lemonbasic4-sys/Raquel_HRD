<?php
// Run by import-fresh.ps1 after the four base seeds, before presentation data.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

try {
    $databaseName = $argv[1] ?? DB_NAME;
    if (!preg_match('/^raquel_[A-Za-z0-9_]+$/', $databaseName)) {
        throw new RuntimeException('Invalid database name.');
    }
    $conn->select_db($databaseName);
    ensureAnnualEvaluationSchema($conn);
    if (!ensureOrganizationEvaluationPackageSchema($conn) ||
        !ensureHistoricalImportSchema($conn) ||
        !ensureCareerProgressionMovements($conn)) {
        throw new RuntimeException('Evaluation schema preparation failed.');
    }
    $requiredColumns = ['is_historical', 'record_source', 'legacy_reference', 'historical_remarks'];
    $columns = getEvaluationsTableColumns($conn);
    foreach ($requiredColumns as $column) {
        if (!isset($columns[$column])) {
            throw new RuntimeException("Missing evaluations column: $column");
        }
    }
    $careerColumns = getCareerProgressionMovementColumns($conn);
    foreach (['initiated_by_name', 'initiated_by_role', 'initiated_via', 'request_source'] as $column) {
        if (!isset($careerColumns[$column])) {
            throw new RuntimeException("Missing career_movements column: $column");
        }
    }
    echo "Evaluation schema ready.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
