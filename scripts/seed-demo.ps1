# Explicit manual entry point. Creating this file does not seed any database.
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$demoAnchor = [DateTimeOffset]::UtcNow.ToString('o')

$dbServices = @('events-service', 'availability-service', 'bookings-service', 'payments-service')

Push-Location -LiteralPath $projectRoot
try {
    foreach ($service in $dbServices) {
        $container = "ticketing-$service"
        Write-Host "Running migrations (pgsql_admin) in $container..." -ForegroundColor Cyan
        & docker exec $container php artisan migrate --database=pgsql_admin --force
        if ($LASTEXITCODE -ne 0) {
            throw "Migrations failed in $container. Aborting demo seeding."
        }
    }

    foreach ($service in ($dbServices + @('api-gateway'))) {
        $container = "ticketing-$service"
        Write-Host "Running demo seeder in $container..." -ForegroundColor Cyan
        & docker exec -e "DEMO_SEED_ANCHOR=$demoAnchor" $container php artisan db:seed --force
        if ($LASTEXITCODE -ne 0) {
            throw "Demo seeding failed in $container. Remaining services were not seeded."
        }
    }

    Write-Host "Multitenant demo seeding completed successfully (anchor=$demoAnchor)." -ForegroundColor Green
} finally {
    Pop-Location
}
