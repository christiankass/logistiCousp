# SIGLS - demarrage / arret sous Windows, sans ligne de commande.
# SIGLS - start / stop on Windows, no command line needed.
#
# Utilise par demarrer-sigls.bat et arreter-sigls.bat (a la racine du depot).
# Usage direct :
#   powershell -ExecutionPolicy Bypass -File scripts\windows\sigls.ps1 start|stop
param(
    [ValidateSet('start', 'stop')]
    [string]$Action = 'start',
    [switch]$NoBrowser
)

# 'Continue' : sous Windows PowerShell 5.1, 'Stop' transforme en erreur tout
# message de docker/git sur stderr. On s'appuie sur $LASTEXITCODE.
$ErrorActionPreference = 'Continue'
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $RepoRoot
# Interface compilee (mode production) : pages rapides des la premiere ouverture.
# Compiled interface (production mode): pages are fast from the first visit.
$Compose = @('-f', 'docker-compose.yml', '-f', 'docker-compose.rapide.yml')

function Say([string]$fr, [string]$en) { Write-Host "  $fr" -ForegroundColor Cyan; Write-Host "  $en" -ForegroundColor DarkGray }
function Ok([string]$fr, [string]$en) { Write-Host "  [OK] $fr / $en" -ForegroundColor Green }
function Warn([string]$fr, [string]$en) { Write-Host "  [!] $fr" -ForegroundColor Yellow; Write-Host "      $en" -ForegroundColor DarkYellow }
function Fail([string]$fr, [string]$en) {
    Write-Host ''
    Write-Host "  [ERREUR] $fr" -ForegroundColor Red
    Write-Host "  [ERROR]  $en" -ForegroundColor Red
    Write-Host ''
    Read-Host '  Appuyez sur Entree pour fermer / Press Enter to close' | Out-Null
    exit 1
}

# --- Fichier .env : ports libres choisis une fois pour toutes -----------------
$PortDefaults = [ordered]@{
    SIGLS_WEB_PORT     = 3000
    SIGLS_API_PORT     = 8000
    SIGLS_PG_PORT      = 5432
    SIGLS_REDIS_PORT   = 6379
    SIGLS_MAIL_UI_PORT = 8025
    SIGLS_SMTP_PORT    = 1025
    SIGLS_S3_PORT      = 8333
}

function Test-PortFree([int]$port) {
    # Occupe si quelque chose repond deja sur localhost:port...
    try {
        $c = New-Object System.Net.Sockets.TcpClient
        $c.Connect('127.0.0.1', $port); $c.Close()
        return $false
    } catch { }
    # ... ou si le port ne peut pas etre reserve.
    try {
        $l = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Any, $port)
        $l.Start(); $l.Stop()
        return $true
    } catch { return $false }
}

function Read-EnvFile {
    $values = @{}
    if (Test-Path '.env') {
        foreach ($line in Get-Content '.env') {
            if ($line -match '^\s*([A-Z0-9_]+)\s*=\s*([^#\s]*)') { $values[$Matches[1]] = $Matches[2] }
        }
    }
    return $values
}

function Initialize-EnvFile {
    if (Test-Path '.env') { return }
    Say 'Premier lancement : recherche de ports libres...' 'First run: looking for free ports...'
    # Des conteneurs SIGLS deja lances occupent leurs ports : on les arrete d'abord.
    docker compose @Compose stop 2>$null | Out-Null
    $used = @{}
    $lines = @('# Ports de SIGLS sur ce PC (cree par demarrer-sigls.bat). / SIGLS ports on this PC.')
    foreach ($name in $PortDefaults.Keys) {
        $p = [int]$PortDefaults[$name]
        while ((-not (Test-PortFree $p)) -or $used.ContainsKey($p)) { $p += 1 }
        $used[$p] = $true
        $lines += "$name=$p"
    }
    # UTF-8 sans BOM, lu par Docker Compose.
    [System.IO.File]::WriteAllLines((Join-Path $RepoRoot '.env'), [string[]]$lines)
    Ok 'Fichier .env cree' '.env file created'
}

# --- Docker Desktop -----------------------------------------------------------
function Test-DockerReady {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    docker info 2>$null | Out-Null
    $ok = ($LASTEXITCODE -eq 0)
    $ErrorActionPreference = $prev
    return $ok
}

function Ensure-Docker {
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
        Fail 'Docker Desktop n''est pas installe. Installez-le depuis https://www.docker.com/products/docker-desktop/ puis relancez.' `
             'Docker Desktop is not installed. Install it from https://www.docker.com/products/docker-desktop/ and try again.'
    }
    if (Test-DockerReady) { Ok 'Docker est pret' 'Docker is ready'; return }
    Say 'Demarrage de Docker Desktop (jusqu''a 3 minutes)...' 'Starting Docker Desktop (up to 3 minutes)...'
    $exe = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
    if (Test-Path $exe) { Start-Process $exe | Out-Null }
    $deadline = (Get-Date).AddMinutes(3)
    while ((Get-Date) -lt $deadline) {
        Start-Sleep -Seconds 5
        Write-Host '.' -NoNewline
        if (Test-DockerReady) { Write-Host ''; Ok 'Docker est pret' 'Docker is ready'; return }
    }
    Write-Host ''
    Fail 'Docker Desktop ne repond pas. Ouvrez-le a la main, attendez qu''il soit vert, puis relancez.' `
         'Docker Desktop is not responding. Open it manually, wait until it is green, then try again.'
}

# --- Mise a jour du code ------------------------------------------------------
function Update-Code {
    if (-not (Get-Command git -ErrorAction SilentlyContinue)) {
        Warn 'Git introuvable : mise a jour ignoree.' 'Git not found: update skipped.'; return
    }
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $before = (git rev-parse HEAD 2>$null)
    $dirty = (git status --porcelain --untracked-files=no 2>$null)
    if ($dirty) {
        Warn 'Des fichiers ont ete modifies a la main : mise a jour ignoree (version actuelle conservee).' `
             'Files were edited locally: update skipped (current version kept).'
        $ErrorActionPreference = $prev; return
    }
    Say 'Recherche de la derniere version...' 'Fetching the latest version...'
    git pull --ff-only 2>&1 | ForEach-Object { Write-Host "    $_" -ForegroundColor DarkGray }
    if ($LASTEXITCODE -ne 0) {
        Warn 'Mise a jour impossible (pas d''Internet ?). La version actuelle est lancee.' `
             'Could not update (no Internet?). Starting the current version.'
        $ErrorActionPreference = $prev; return
    }
    $after = (git rev-parse HEAD 2>$null)
    if ($before -ne $after) {
        Ok 'Nouvelle version recuperee' 'New version downloaded'
        $changed = (git diff --name-only $before $after 2>$null)
        $ErrorActionPreference = $prev
        if ($changed -contains 'backend/composer.lock') {
            Say 'Mise a jour des dependances de l''API...' 'Updating API dependencies...'
            docker compose run --rm --no-deps --entrypoint composer backend install --no-interaction --prefer-dist
        }
    } else {
        Ok 'Deja a jour' 'Already up to date'
    }
    $ErrorActionPreference = $prev
}

# --- Attente de l'application -------------------------------------------------
function Wait-App([int]$webPort) {
    $url = "http://localhost:$webPort/api/health"
    Say 'Demarrage de l''application (1 a 2 minutes, plus long la premiere fois)...' 'Starting the application (1-2 minutes, longer the first time)...'
    $deadline = (Get-Date).AddMinutes(20)
    while ((Get-Date) -lt $deadline) {
        try {
            $r = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 5
            if ($r.StatusCode -eq 200) { Write-Host ''; return $true }
        } catch { }
        Write-Host '.' -NoNewline
        Start-Sleep -Seconds 5
    }
    Write-Host ''
    return $false
}

# --- Actions ------------------------------------------------------------------
Write-Host ''
Write-Host '  ==============================================' -ForegroundColor White
Write-Host '   SIGLS - INSP / COUSP' -ForegroundColor White
Write-Host '  ==============================================' -ForegroundColor White
Write-Host ''

if ($Action -eq 'stop') {
    if (-not (Test-DockerReady)) { Ok 'Docker est deja arrete, SIGLS aussi' 'Docker is not running, nor is SIGLS'; Start-Sleep -Seconds 3; exit 0 }
    Say 'Arret de SIGLS (les donnees sont conservees)...' 'Stopping SIGLS (data is kept)...'
    docker compose @Compose stop
    Ok 'SIGLS est arrete' 'SIGLS is stopped'
    Start-Sleep -Seconds 3
    exit 0
}

Ensure-Docker
Update-Code
Initialize-EnvFile
$envValues = Read-EnvFile
$webPort = 3000; if ($envValues.ContainsKey('SIGLS_WEB_PORT')) { $webPort = [int]$envValues['SIGLS_WEB_PORT'] }

Say 'Lancement des conteneurs Docker (compilation de l''interface si le code a change, quelques minutes)...' 'Starting Docker containers (building the interface if the code changed, a few minutes)...'
$prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
docker compose @Compose up -d --build --remove-orphans
$code = $LASTEXITCODE
$ErrorActionPreference = $prev
if ($code -ne 0) {
    Fail 'Docker Compose a echoue (voir les messages ci-dessus). Un port est peut-etre deja pris : supprimez le fichier .env et relancez.' `
         'Docker Compose failed (see messages above). A port may be taken: delete the .env file and try again.'
}

if (-not (Wait-App $webPort)) {
    Fail 'L''application ne repond pas apres 20 minutes. Lancez "docker compose logs backend" pour voir pourquoi.' `
         'The application did not respond after 20 minutes. Run "docker compose logs backend" to see why.'
}

$login = "http://localhost:$webPort/fr/login"
Write-Host ''
Ok "SIGLS est pret : $login" "SIGLS is ready: http://localhost:$webPort/en/login"
Write-Host ''
Write-Host '  Compte de demonstration / Demo account :' -ForegroundColor White
Write-Host '    e-mail       : admin@sigls.local'
Write-Host '    mot de passe : change-me-dev-only'
Write-Host ''
Write-Host '  Pour arreter : double-cliquez sur arreter-sigls.bat' -ForegroundColor DarkGray
Write-Host '  To stop: double-click arreter-sigls.bat' -ForegroundColor DarkGray
if (-not $NoBrowser) { Start-Process $login }
Write-Host ''
Read-Host '  Appuyez sur Entree pour fermer cette fenetre (SIGLS continue de tourner) / Press Enter to close' | Out-Null
