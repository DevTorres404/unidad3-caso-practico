# Explicit manual entry point. Creating this file does not seed any database.
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$demoAnchor = [DateTimeOffset]::UtcNow.ToString('o')

Push-Location -LiteralPath $projectRoot
try {
    foreach ($service in @('events-service', 'availability-service', 'bookings-service', 'payments-service', 'api-gateway')) {
        & docker compose exec -T -e "DEMO_SEED_ANCHOR=$demoAnchor" $service php artisan db:seed --force
        if ($LASTEXITCODE -ne 0) {
            throw "Demo seeding failed in $service. Remaining services were not seeded."
        }
    }
} finally {
    Pop-Location
}
