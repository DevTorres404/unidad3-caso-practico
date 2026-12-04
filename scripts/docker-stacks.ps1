<#
.SYNOPSIS
    Manages the visual-grouping Docker Compose stacks for the ticketing platform.
.DESCRIPTION
    Starts, stops, restarts, or inspects the 4 grouped Compose projects
    (01-infra, 02-microservices, 03-workers-schedulers, 04-entry-frontend)
    while preserving shared network connectivity and persistent named volumes.
.PARAMETER Action
    The lifecycle action to perform: up (default), down, restart, or status.
#>

[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [ValidateSet("up", "down", "restart", "status")]
    [string]$Action = "up"
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$StacksDir = Join-Path $RepoRoot "docker\stacks"
$EnvFile = Join-Path $RepoRoot ".env"

$NetworkName = "ticketing-net"

$RequiredVolumes = @(
    "unidad3-caso-practico_events_db_data",
    "unidad3-caso-practico_availability_db_data",
    "unidad3-caso-practico_bookings_db_data",
    "unidad3-caso-practico_payments_db_data",
    "unidad3-caso-practico_redis_data",
    "unidad3-caso-practico_rabbitmq_data",
    "unidad3-caso-practico_gateway_vendor",
    "unidad3-caso-practico_events_vendor",
    "unidad3-caso-practico_availability_vendor",
    "unidad3-caso-practico_bookings_vendor",
    "unidad3-caso-practico_payments_vendor"
)

$Stacks = @(
    @{ Project = "01-infra";              File = "01-infra.yml";              Wait = $true  },
    @{ Project = "02-microservices";      File = "02-microservices.yml";      Wait = $true  },
    @{ Project = "03-workers-schedulers"; File = "03-workers-schedulers.yml"; Wait = $false },
    @{ Project = "04-entry-frontend";     File = "04-entry-frontend.yml";     Wait = $true  }
)

function Invoke-Docker {
    param(
        [Parameter(Mandatory = $true)]
        [string[]]$Arguments
    )

    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    try {
        & docker @Arguments
        $exitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousPreference
    }

    if ($exitCode -ne 0) {
        throw "Docker command failed (exit code $exitCode): docker $($Arguments -join ' ')"
    }
}

function Test-DockerResource {
    param(
        [Parameter(Mandatory = $true)]
        [string[]]$Arguments
    )

    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    try {
        & docker @Arguments *> $null
        return ($LASTEXITCODE -eq 0)
    } finally {
        $ErrorActionPreference = $previousPreference
    }
}

function Ensure-ExternalResources {
    Write-Host "Ensuring shared network '$NetworkName' exists..." -ForegroundColor Cyan
    if (-not (Test-DockerResource -Arguments @("network", "inspect", $NetworkName))) {
        Write-Host "Creating network '$NetworkName'..." -ForegroundColor Yellow
        Invoke-Docker -Arguments @("network", "create", "--driver", "bridge", $NetworkName)
    }

    Write-Host "Ensuring required persistent volumes exist..." -ForegroundColor Cyan
    foreach ($vol in $RequiredVolumes) {
        if (-not (Test-DockerResource -Arguments @("volume", "inspect", $vol))) {
            Write-Host "Creating volume '$vol'..." -ForegroundColor Yellow
            Invoke-Docker -Arguments @("volume", "create", $vol)
        }
    }
}

function Invoke-ComposeStack {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Project,
        [Parameter(Mandatory = $true)]
        [string]$FileName,
        [Parameter(Mandatory = $true)]
        [string[]]$ComposeArgs
    )

    $filePath = Join-Path $StacksDir $FileName
    $args = @("compose")

    if (Test-Path $EnvFile) {
        $args += @("--env-file", $EnvFile)
    } else {
        Write-Warning "Environment file not found at '$EnvFile'; using Compose defaults."
    }

    $args += @("-p", $Project, "-f", $filePath)
    $args += $ComposeArgs

    Invoke-Docker -Arguments $args
}

function Start-AllStacks {
    Ensure-ExternalResources

    foreach ($stack in $Stacks) {
        Write-Host "Starting stack '$($stack.Project)'..." -ForegroundColor Green
        $upArgs = @("up", "-d")
        if ($stack.Wait) {
            $upArgs += "--wait"
        }
        Invoke-ComposeStack -Project $stack.Project -FileName $stack.File -ComposeArgs $upArgs
    }

    Write-Host "All stacks are up." -ForegroundColor Green
}

function Stop-AllStacks {
    $reversed = @($Stacks)
    [Array]::Reverse($reversed)

    foreach ($stack in $reversed) {
        Write-Host "Stopping stack '$($stack.Project)'..." -ForegroundColor Yellow
        Invoke-ComposeStack -Project $stack.Project -FileName $stack.File -ComposeArgs @("down")
    }

    Write-Host "All stacks are stopped." -ForegroundColor Yellow
}

function Show-Status {
    Write-Host "=== Docker Compose Projects ===" -ForegroundColor Cyan
    Invoke-Docker -Arguments @("compose", "ls")

    Write-Host ""
    Write-Host "=== Containers on '$NetworkName' ===" -ForegroundColor Cyan
    Invoke-Docker -Arguments @(
        "ps",
        "--filter", "network=$NetworkName",
        "--format", 'table {{.Names}}\t{{.Label \"com.docker.compose.project\"}}\t{{.Status}}'
    )
}

switch ($Action) {
    "up"      { Start-AllStacks }
    "down"    { Stop-AllStacks }
    "restart" { Stop-AllStacks; Start-AllStacks }
    "status"  { Show-Status }
}
