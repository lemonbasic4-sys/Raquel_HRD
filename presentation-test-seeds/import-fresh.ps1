# Recreates the target database and loads the full presentation dataset.
param([string]$DatabaseName = 'raquel_hrms')
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$php = 'C:\xampp\php\php.exe'
if (-not (Test-Path -LiteralPath $mysql)) { throw "MySQL client not found: $mysql" }
if (-not (Test-Path -LiteralPath $php)) { throw "PHP CLI not found: $php" }
if ($DatabaseName -notmatch '^raquel_[A-Za-z0-9_]+$') { throw 'Invalid database name.' }
if ($DatabaseName -eq 'raquel_hrms' -and (Get-Content -LiteralPath (Join-Path $root 'config/database.php') -Raw) -notmatch "define\('DB_NAME', 'raquel_hrms'\)") {
    throw 'The app is not configured for raquel_hrms. Check config/database.php first.'
}

Set-Location -LiteralPath $root
$tempDir = Join-Path ([System.IO.Path]::GetTempPath()) ('raquel-seed-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tempDir | Out-Null

function Import-Sql([string]$path, [bool]$withDatabase = $true) {
    if (-not (Test-Path -LiteralPath $path)) { throw "Missing SQL file: $path" }
    Write-Host "Importing $path"
    if ($withDatabase) {
        & $mysql --default-character-set=utf8mb4 --abort-source-on-error -u root -D $DatabaseName -e "source $path"
    } else {
        & $mysql --default-character-set=utf8mb4 --abort-source-on-error -u root -e "source $path"
    }
    if ($LASTEXITCODE -ne 0) { throw "Import failed: $path" }
}

try {
    # Full base seeds target raquel_hris in source. Copy them to a temporary
    # directory with only the database name changed for the current app.
    $baseFiles = @(
        'database/1st_schema_tables.sql',
        'database/2nd_seed_organization.sql',
        'database/3rd_seed_HR_accounts_.sql',
        'database/4th_seed_executive_portal_accounts.sql'
    )
    foreach ($file in $baseFiles) {
        $sql = (Get-Content -LiteralPath $file -Raw -Encoding UTF8).Replace('raquel_hris', $DatabaseName)
        $copy = Join-Path $tempDir (Split-Path -Leaf $file)
        [System.IO.File]::WriteAllText($copy, $sql, (New-Object System.Text.UTF8Encoding($false)))
        Import-Sql ($copy -replace '\\', '/') ($file -ne 'database/1st_schema_tables.sql')
    }

    Write-Host 'Preparing evaluation tables and historical columns'
    & $php 'presentation-test-seeds/prepare-schema.php' $DatabaseName
    if ($LASTEXITCODE -ne 0) { throw 'Evaluation schema preparation failed.' }

    $seedFiles = @(
        'presentation-test-seeds/04-validation/validate_employees.sql',
        'presentation-test-seeds/01-employee-seeds/01_employee_profiles.sql',
        'presentation-test-seeds/01-employee-seeds/02_educational_background.sql',
        'presentation-test-seeds/01-employee-seeds/03_employment_history.sql',
        'presentation-test-seeds/01-employee-seeds/04_employee_accounts.sql',
        'presentation-test-seeds/01-employee-seeds/05_complete_profile_sections.sql',
        'presentation-test-seeds/01-employee-seeds/06_regular_peer_profiles.sql',
        'presentation-test-seeds/02-evaluation-seeds/05_probationary_kra_templates.sql',
        'presentation-test-seeds/02-evaluation-seeds/06_regular_annual_kra_templates.sql',
        'presentation-test-seeds/02-evaluation-seeds/07_evaluation_cycles.sql',
        'presentation-test-seeds/02-evaluation-seeds/08_self_evaluations.sql',
        'presentation-test-seeds/02-evaluation-seeds/09_peer_360_evaluations.sql',
        'presentation-test-seeds/02-evaluation-seeds/10_supervisor_evaluations.sql',
        'presentation-test-seeds/02-evaluation-seeds/11_evaluation_approvals.sql',
        'presentation-test-seeds/02-evaluation-seeds/12_evaluation_results.sql',
        'presentation-test-seeds/02-evaluation-seeds/13_annual_2026_assignments.sql',
        'presentation-test-seeds/03-career-movement-seeds/13_regularization_history.sql',
        'presentation-test-seeds/03-career-movement-seeds/14_branch_transfers.sql',
        'presentation-test-seeds/03-career-movement-seeds/15_department_transfers.sql',
        'presentation-test-seeds/03-career-movement-seeds/16_promotions.sql'
    )
    foreach ($file in $seedFiles) { Import-Sql $file }

    Write-Host 'Validating presentation data'
    $validation = & $mysql --default-character-set=utf8mb4 --abort-source-on-error -u root -D $DatabaseName -e 'source presentation-test-seeds/04-validation/validate_all_seeds.sql'
    if ($LASTEXITCODE -ne 0) { throw 'Presentation validation SQL failed.' }
    $checks = @()
    for ($i = 0; $i -lt $validation.Count - 1; $i++) {
        if ($validation[$i] -match '^check_name\s+failures$') { $checks += $validation[$i + 1] }
    }
    if ($checks.Count -eq 0) { throw 'No validation failure checks were found.' }
    $failed = $checks | Where-Object { [int](($_ -split '\s+')[-1]) -ne 0 }
    if ($failed) { throw "Validation failed: $($failed -join ', ')" }
    Write-Host "Import finished. All $($checks.Count) failure checks passed." -ForegroundColor Green
} finally {
    Get-ChildItem -LiteralPath $tempDir -File | Remove-Item -Force
    Remove-Item -LiteralPath $tempDir -Force
}
