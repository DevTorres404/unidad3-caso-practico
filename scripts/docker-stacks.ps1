<#
.SYNOPSIS
    Manages the visual-grouping Docker Compose stacks for the ticketing platform.
.DESCRIPTION
    Starts, stops, restarts, or inspects the 4 grouped Compose projects
    (01-infra, 02-microservices, 03-workers-schedulers, 04-entry-frontend)
    while preserving segmented network connectivity and persistent named volumes.
.PARAMETER Action
    The lifecycle action to perform: up (default), down, restart, or status.
#>

[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [ValidateSet("up", "down", "restart", "status")]
    [string]$Action = "up",
    [switch]$Build
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$StacksDir = Join-Path $RepoRoot "docker\stacks"
$EnvFile = Join-Path $RepoRoot ".env"

$RequiredNetworks = @(
    @{ Name = "edge-net";    Internal = $false },
    @{ Name = "backend-net"; Internal = $true  },
    @{ Name = "data-net";    Internal = $true  }
)

$VolumePrefix = if ($env:VOLUME_PREFIX) { $env:VOLUME_PREFIX } else { "unidad3-caso-practico" }
$env:VOLUME_PREFIX = $VolumePrefix

$RequiredVolumes = @(
    "${VolumePrefix}_events_db_data",
    "${VolumePrefix}_availability_db_data",
    "${VolumePrefix}_bookings_db_data",
    "${VolumePrefix}_payments_db_data",
    "${VolumePrefix}_redis_data",
    "${VolumePrefix}_rabbitmq_data"
)

$Stacks = @(
    @{ Project = "01-infra";              File = "01-infra.yml";              Wait = $true },
    @{ Project = "02-microservices";      File = "02-microservices.yml";      Wait = $true },
    @{ Project = "03-workers-schedulers"; File = "03-workers-schedulers.yml"; Wait = $true },
    @{ Project = "04-entry-frontend";     File = "04-entry-frontend.yml";     Wait = $true }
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
    Write-Host "Ensuring segmented networks exist..." -ForegroundColor Cyan
    foreach ($net in $RequiredNetworks) {
        if (-not (Test-DockerResource -Arguments @("network", "inspect", $net.Name))) {
            Write-Host "Creating network '$($net.Name)'..." -ForegroundColor Yellow
            $createArgs = @("network", "create", "--driver", "bridge")
            if ($net.Internal) {
                $createArgs += "--internal"
            }
            $createArgs += $net.Name
            Invoke-Docker -Arguments $createArgs
        }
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

function Ensure-NoRootComposeConflict {
    $rootProject = (Split-Path $RepoRoot -Leaf).ToLowerInvariant()
    $existing = @(& docker ps -a --filter "label=com.docker.compose.project=$rootProject" --format "{{.Names}}" 2>$null)
    if ($existing.Count -gt 0 -and $existing[0] -ne "") {
        Write-Host "Stopping root Compose containers ('$rootProject') to avoid container_name conflicts..." -ForegroundColor Yellow
        $rootComposeFile = Join-Path $RepoRoot "compose.yaml"
        if (-not (Test-Path $rootComposeFile)) {
            $rootComposeFile = Join-Path $RepoRoot "docker-compose.yml"
        }
        $downArgs = @("compose")
        if (Test-Path $EnvFile) { $downArgs += @("--env-file", $EnvFile) }
        $downArgs += @("-f", $rootComposeFile, "down")
        Invoke-Docker -Arguments $downArgs
    }
}

function Assert-EnvFile {
    if (-not (Test-Path $EnvFile)) {
        throw "Required environment file not found at '$EnvFile'. Copy '.env.example' to '.env' first (e.g. Copy-Item .env.example .env)."
    }
}

function Start-AllStacks {
    Assert-EnvFile
    Ensure-NoRootComposeConflict
    Ensure-ExternalResources

    foreach ($stack in $Stacks) {
        Write-Host "Starting stack '$($stack.Project)'..." -ForegroundColor Green
        $upArgs = @("up", "-d")
        if ($Build -and ($stack.Project -in @("02-microservices", "04-entry-frontend"))) {
            $upArgs += "--build"
        }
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
    Write-Host "=== Ticketing Platform Containers ===" -ForegroundColor Cyan
    Invoke-Docker -Arguments @(
        "ps",
        "--filter", "name=^ticketing-",
        "--format", 'table {{.Names}}\t{{.Label \"com.docker.compose.project\"}}\t{{.Status}}'
    )
}

switch ($Action) {
    "up"      { Start-AllStacks }
    "down"    { Stop-AllStacks }
    "restart" { Stop-AllStacks; Start-AllStacks }
    "status"  { Show-Status }
}
