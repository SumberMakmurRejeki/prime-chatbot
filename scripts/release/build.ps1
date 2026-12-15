<#
.SYNOPSIS
    Membangun arsip rilis dari snapshot commit Git yang sudah ter-commit.

.DESCRIPTION
    Skrip ini hanya membaca tree yang ter-commit lewat `git archive`, lalu
    membangun aset frontend dan vendor produksi di direktori staging
    sementara di LUAR repo, dan menulis arsip ZIP + manifest di luar repo.
    Skrip tidak pernah menyalin .env atau data runtime dari working tree dan
    tidak pernah menjalankan migrate/seed/queue/scheduler.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$Commit,

    [string]$OutputDir,

    [string]$NodeExe = 'C:\Users\USER\AppData\Roaming\Flock\node\26.15.0\node.exe',

    # Default mengikuti PHP yang benar-benar melayani situs ini di lingkungan
    # Flock (shim Flock/bin memuat php.ini PHP 8.5.13). Lockfile baseline
    # mengunci paket Symfony 8.x yang mensyaratkan PHP >= 8.4.1, jadi PHP 8.3
    # tidak dapat menginstal lockfile ini apa adanya.
    [string]$PhpExe = 'C:\Users\USER\AppData\Roaming\Flock\bin\php.exe',
    # Composer dijalankan sebagai phar lewat php.exe di atas, agar versi PHP
    # dan Composer selalu berpasangan.

    [string]$ComposerPhar = 'C:\laragon\bin\composer\composer.phar'
)

$ErrorActionPreference = 'Stop'

# --- Repo root adalah folder dua tingkat di atas skrip ini (scripts/release/build.ps1).
$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$ReleaseDir = Split-Path -Parent $ScriptDir
$RepoRoot = Split-Path -Parent $ReleaseDir
if (-not (Test-Path -LiteralPath $RepoRoot)) {
    throw "Folder repo tidak ditemukan: $RepoRoot"
}

# --- Validasi commit: harus resolve ke satu commit object.
$CommitOid = (& git -C $RepoRoot rev-parse --verify "$Commit^{commit}" 2>$null)
if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($CommitOid)) {
    throw "Commit tidak valid atau tidak ditemukan: $Commit"
}
$CommitOid = $CommitOid.Trim()
Write-Verbose "Commit terverifikasi: $CommitOid"

# --- Validasi executable toolchain.
foreach ($ToolPath in @($NodeExe, $PhpExe, $ComposerPhar)) {
    if (-not (Test-Path -LiteralPath $ToolPath)) {
        throw "Executable tidak ditemukan: $ToolPath"
    }
}

# --- Resolve npm: npm.cmd yang bersebelahan dengan node.exe adalah pilihan mutlak.
# Alasan: node.exe versi Flock membawa npm sendiri di folder yang sama, sehingga
# versi node dan npm selalu berpasangan. Fallback ke PATH sengaja tidak ada:
# npm dari PATH bisa berarti runtime Node yang berbeda dari -NodeExe.
$NodeDir = Split-Path -Parent $NodeExe
$NpmCmd = Join-Path $NodeDir 'npm.cmd'
if (-not (Test-Path -LiteralPath $NpmCmd)) {
    throw "npm.cmd tidak ditemukan di samping node.exe: $NpmCmd"
}
Write-Verbose "npm dari samping node.exe: $NpmCmd"

# --- Isolasi environment proses build dari konfigurasi development.
# Alasan: proses build tidak boleh membaca .env, koneksi database, atau
# kredensial dari environment shell pemanggil mana pun.
$SensitiveEnvNames = @(Get-ChildItem Env: | Where-Object {
        $_.Name -match '^(DB_|DATABASE_|REDIS_|CACHE_|SESSION_|QUEUE_|MAIL_|AWS_|GEMINI_|OPENAI_|ANTHROPIC_|LARAVEL_)'
    } | ForEach-Object { $_.Name })
foreach ($EnvName in $SensitiveEnvNames) {
    Remove-Item -LiteralPath "Env:$EnvName" -ErrorAction SilentlyContinue
}
Remove-Item -LiteralPath 'Env:APP_ENV' -ErrorAction SilentlyContinue
Remove-Item -LiteralPath 'Env:APP_KEY' -ErrorAction SilentlyContinue
Remove-Item -LiteralPath 'Env:APP_DEBUG' -ErrorAction SilentlyContinue
Remove-Item -LiteralPath 'Env:APP_URL' -ErrorAction SilentlyContinue
$env:APP_ENV = 'production'
$env:APP_DEBUG = 'false'

# --- Pastikan output dan staging benar-benar di luar repo, termasuk resolusi
# junction/symlink. [IO.Path]::GetFullPath tidak mengikuti junction, jadi
# setiap segmen path diperiksa satu per satu.
$RepoFullPath = [IO.Path]::GetFullPath($RepoRoot)
function Test-IsOutsideRepo {
    param([string]$CandidatePath)
    $CandidateFull = [IO.Path]::GetFullPath($CandidatePath)
    $Current = $CandidateFull.Substring(0, 2) + '\'
    $RestParts = $CandidateFull.Substring(2).Trim('\') -split '[\\/]+' | Where-Object { $_ -ne '' }
    foreach ($Part in $RestParts) {
        $Current = Join-Path $Current $Part
        $Item = Get-Item -LiteralPath $Current -Force -ErrorAction SilentlyContinue
        if ($null -ne $Item -and $Item.LinkType) {
            $Targets = @($Item.Target)
            foreach ($TargetPath in $Targets) {
                $ResolvedTarget = $TargetPath
                if (-not [IO.Path]::IsPathRooted($ResolvedTarget)) {
                    $ResolvedTarget = Join-Path (Split-Path -Parent $Current) $ResolvedTarget
                }
                $ResolvedTarget = [IO.Path]::GetFullPath($ResolvedTarget)
                if ($ResolvedTarget.StartsWith($RepoFullPath, [StringComparison]::OrdinalIgnoreCase)) {
                    return $false
                }
            }
        }
    }
    return -not $CandidateFull.StartsWith($RepoFullPath, [StringComparison]::OrdinalIgnoreCase)
}

if ([string]::IsNullOrWhiteSpace($OutputDir)) {
    $OutputDir = Join-Path ([IO.Path]::GetTempPath()) 'prime-release'
}
# Output tidak boleh berada di dalam repo agar working tree tetap bersih.
if (-not (Test-IsOutsideRepo -CandidatePath $OutputDir)) {
    throw "OutputDir tidak boleh berada di dalam repo: $OutputDir"
}

# --- Staging sementara di luar repo; nama acak agar run tidak saling menimpa.
$StagingRoot = Join-Path ([IO.Path]::GetTempPath()) ("prime-release-staging-" + [Guid]::NewGuid().ToString('N'))
$StagingDir = Join-Path $StagingRoot 'app'
New-Item -ItemType Directory -Path $StagingDir -Force | Out-Null
Write-Verbose "Staging: $StagingDir"

try {
    # --- Ekspor snapshot commit. git archive menghormati export-ignore di
    # .gitattributes pada commit tersebut, jadi file dev/test tidak ikut.
    $ArchiveStream = Join-Path $StagingRoot 'snapshot.tar'
    & git -C $RepoRoot archive --format=tar --output=$ArchiveStream $CommitOid
    if ($LASTEXITCODE -ne 0) {
        throw "git archive gagal untuk commit $CommitOid"
    }
    & tar -xf $ArchiveStream -C $StagingDir
    if ($LASTEXITCODE -ne 0) {
        throw 'Ekstraksi snapshot gagal.'
    }
    Remove-Item -LiteralPath $ArchiveStream -Force

    # --- Pengaman: staging tidak boleh berisi .env dalam bentuk apa pun.
    # Alasan: .env tidak pernah ter-commit dan tidak boleh bocor ke rilis.
    $EnvLeak = Get-ChildItem -LiteralPath $StagingDir -Recurse -Force -File -Filter '.env*' |
        Where-Object { $_.Name -ne '.env.example' }
    if ($EnvLeak) {
        throw "Staging berisi file env terlarang: $($EnvLeak.FullName -join ', ')"
    }

    # --- Struktur Laravel yang harus bisa ditulis saat runtime.
    # git archive tidak dapat membawa folder kosong dan folder cache hasil
    # build lokal, jadi folder ini dibuat eksplisit di staging.
    $WritableDirs = @(
        'storage/framework/cache',
        'storage/framework/cache/data',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/logs',
        'storage/app/private',
        'storage/app/public',
        'bootstrap/cache'
    )
    foreach ($RelativeDir in $WritableDirs) {
        New-Item -ItemType Directory -Path (Join-Path $StagingDir $RelativeDir) -Force | Out-Null
    }

    # --- Build frontend dari lockfile persis (npm ci), lalu vite build.
    # package.json tidak punya field engines, jadi versi Node dikunci oleh
    # .nvmrc yang dibaca dari snapshot staging. Versi yang benar-benar jalan
    # dibandingkan dengan .nvmrc; ketidakcocokan menghentikan build agar
    # arsip tidak pernah dibangun dengan runtime yang berbeda diam-diam.
    $NvmrcPath = Join-Path $StagingDir '.nvmrc'
    if (Test-Path -LiteralPath $NvmrcPath) {
        $RequiredNodeVersion = (Get-Content -LiteralPath $NvmrcPath -Raw).Trim().TrimStart('v')
        $ActualNodeVersion = ((& $NodeExe -v) -join '').Trim().TrimStart('v')
        if ($ActualNodeVersion -ne $RequiredNodeVersion) {
            throw "Versi Node tidak cocok dengan .nvmrc: butuh $RequiredNodeVersion, aktual $ActualNodeVersion ($NodeExe)."
        }
        Write-Verbose "Node cocok dengan .nvmrc: $ActualNodeVersion"
    }
    Push-Location -LiteralPath $StagingDir
    try {
        & $NpmCmd ci
        if ($LASTEXITCODE -ne 0) {
            throw 'npm ci gagal.'
        }
        & $NpmCmd run build
        if ($LASTEXITCODE -ne 0) {
            throw 'npm run build gagal.'
        }
    }
    finally {
        Pop-Location
    }

    # --- Vendor produksi persis dengan perintah yang disetujui. Perhatian:
    # post-autoload-dump di composer.json menjalankan
    # `artisan package:discover`, yang aman karena artisan hanya membaca
    # daftar paket dan menulis bootstrap/cache/packages.php di staging.
    # Hook yang TIDAK dijalankan: post-update-cmd, post-root-package-install,
    # post-create-project-cmd, dan script dev (semuanya hanya relevan saat
    # membuat/update proyek, bukan saat install produksi).
    & $PhpExe $ComposerPhar --working-dir=$StagingDir install --no-dev --prefer-dist --optimize-autoloader --no-interaction
    if ($LASTEXITCODE -ne 0) {
        throw 'composer install produksi gagal.'
    }

    # --- Pemeriksaan platform requirement sebelum arsip diterima.
    # Alasan: lockfile baseline mengunci paket Symfony yang mensyaratkan
    # PHP >= 8.4.1 meskipun composer.json masih mendeklarasikan ^8.3;
    # mismatch itu dicatat untuk M11 dan tidak diperbaiki di sini.
    & $PhpExe $ComposerPhar --working-dir=$StagingDir check-platform-reqs --no-interaction
    if ($LASTEXITCODE -ne 0) {
        throw 'Pemeriksaan platform requirement Composer gagal.'
    }

    # --- node_modules hanya alat build; jangan ikut ke arsip rilis.
    $StagingNodeModules = Join-Path $StagingDir 'node_modules'
    if (Test-Path -LiteralPath $StagingNodeModules) {
        Remove-Item -LiteralPath $StagingNodeModules -Recurse -Force
    }

    # --- Verifikasi isi staging sebelum diarsipkan.
    $RequiredPaths = @(
        'app', 'bootstrap', 'config', 'database', 'public', 'routes',
        'artisan', 'composer.json', 'composer.lock', 'vendor/autoload.php',
        'public/build/manifest.json'
    )
    foreach ($RelativePath in $RequiredPaths) {
        if (-not (Test-Path -LiteralPath (Join-Path $StagingDir $RelativePath))) {
            throw "Path wajib tidak ada di staging: $RelativePath"
        }
    }
    $RequiredPrefixes = @('app/', 'config/', 'routes/', 'database/')
    $ForbiddenDirs = @('.git', 'node_modules', 'tests')
    foreach ($ForbiddenDir in $ForbiddenDirs) {
        if (Test-Path -LiteralPath (Join-Path $StagingDir $ForbiddenDir)) {
            throw "Path terlarang ada di staging: $ForbiddenDir"
        }
    }
    $StagingEnvCheck = Get-ChildItem -LiteralPath $StagingDir -Recurse -Force -File -Filter '.env*' |
        Where-Object { $_.Name -ne '.env.example' }
    if ($StagingEnvCheck) {
        throw "Staging masih berisi file env terlarang: $($StagingEnvCheck.FullName -join ', ')"
    }
    Write-Verbose 'Verifikasi staging lulus.'

    # --- Tulis ZIP rilis dan hitung SHA256 arsip.
    # Compress-Archive TIDAK dipakai: wildcard staging\* menghilangkan
    # folder kosong (cache/sessions/views/logs/package cache) dari arsip.
    # ZIP ditulis per-berkas dari daftar staging agar semua berkas dan
    # folder writable ikut persis, sama dengan manifest sesudahnya.
    New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null
    $ShortSha = $CommitOid.Substring(0, 8)
    $Timestamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $ArchiveName = "prime-google-$ShortSha-$Timestamp.zip"
    $ArchivePath = Join-Path $OutputDir $ArchiveName
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $ZipArchive = [IO.Compression.ZipFile]::Open($ArchivePath, [IO.Compression.ZipArchiveMode]::Create)
    try {
        $StagingFiles = Get-ChildItem -LiteralPath $StagingDir -Recurse -Force -File | Sort-Object FullName
        foreach ($StagingFile in $StagingFiles) {
            $EntryName = $StagingFile.FullName.Substring($StagingDir.Length + 1) -replace '\\', '/'
            [IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $ZipArchive, $StagingFile.FullName, $EntryName,
                [IO.Compression.CompressionLevel]::Optimal) | Out-Null
        }
        foreach ($RelativeDir in $WritableDirs) {
            $EntryName = ($RelativeDir -replace '\\', '/') + '/'
            $ZipArchive.CreateEntry($EntryName) | Out-Null
        }
    }
    finally {
        $ZipArchive.Dispose()
    }
    if (-not (Test-Path -LiteralPath $ArchivePath)) {
        throw "Arsip rilis tidak terbentuk: $ArchivePath"
    }
    $ArchiveHash = (Get-FileHash -LiteralPath $ArchivePath -Algorithm SHA256).Hash
    $ArchiveSize = (Get-Item -LiteralPath $ArchivePath).Length

    # --- Verifikasi arsip ZIP itu sendiri (bukan hanya staging).
    # Alasan: yang diterima reviewer adalah ZIP, jadi isinya dibaca ulang
    # dan dibandingkan dengan daftar berkas staging.
    $ZipReadBack = [IO.Compression.ZipFile]::OpenRead($ArchivePath)
    try {
        $ZipEntryNames = @($ZipReadBack.Entries | ForEach-Object { $_.FullName })
    }
    finally {
        $ZipReadBack.Dispose()
    }
    foreach ($RelativePath in $RequiredPaths) {
        if (($ZipEntryNames -notcontains $RelativePath) -and
            -not ($ZipEntryNames | Where-Object { $_.StartsWith("$RelativePath/") })) {
            throw "Path wajib tidak ada di arsip ZIP: $RelativePath"
        }
    }
    $ZipFileEntryCount = @($ZipEntryNames | Where-Object { -not $_.EndsWith('/') }).Count
    if ($ZipFileEntryCount -ne @($StagingFiles).Count) {
        throw "Jumlah berkas ZIP ($ZipFileEntryCount) tidak sama dengan staging ($($StagingFiles.Count))."
    }
    $ZipForbiddenHits = @($ZipEntryNames | Where-Object {
            $_ -match '^\.git/' -or $_ -match '^node_modules/' -or $_ -match '^tests/' -or
            $_ -eq '.env' -or ($_ -like '.env.*' -and $_ -ne '.env.example')
        })
    if ($ZipForbiddenHits.Count -gt 0) {
        throw "Arsip ZIP berisi path terlarang: $($ZipForbiddenHits -join ', ')"
    }
    foreach ($RelativeDir in $WritableDirs) {
        $EntryName = ($RelativeDir -replace '\\', '/') + '/'
        if ($ZipEntryNames -notcontains $EntryName) {
            throw "Folder writable tidak ada di arsip ZIP: $EntryName"
        }
    }
    Write-Verbose 'Verifikasi arsip ZIP lulus.'

    # --- Manifest: SHA sumber, hash arsip, dan daftar semua berkas + ukuran.
    # Ukuran manifest adalah ukuran berkas di staging sebelum kompresi, agar
    # reviewer dapat membandingkan isi arsip dengan manifest.
    $ManifestFiles = Get-ChildItem -LiteralPath $StagingDir -Recurse -Force -File |
        Sort-Object FullName |
        ForEach-Object {
            [PSCustomObject]@{
                path = $_.FullName.Substring($StagingDir.Length + 1) -replace '\\', '/'
                size = $_.Length
            }
        }
    $Manifest = [PSCustomObject]@{
        source_sha    = $CommitOid
        archive_name  = $ArchiveName
        archive_sha256 = $ArchiveHash
        archive_size  = $ArchiveSize
        file_count    = @($ManifestFiles).Count
        files         = @($ManifestFiles)
    }
    $ManifestPath = Join-Path $OutputDir "prime-google-$ShortSha-$Timestamp.manifest.json"
    $Manifest | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $ManifestPath -Encoding UTF8

    Write-Output "ARSIP: $ArchivePath"
    Write-Output "UKURAN: $ArchiveSize"
    Write-Output "SHA256: $ArchiveHash"
    Write-Output "MANIFEST: $ManifestPath"
    Write-Output "JUMLAH_BERKAS: $($Manifest.file_count)"
    Write-Output "STAGING: $StagingDir"
}
finally {
    # --- Staging selalu dibersihkan, juga saat build gagal di tengah jalan.
    if (Test-Path -LiteralPath $StagingRoot) {
        Remove-Item -LiteralPath $StagingRoot -Recurse -Force -ErrorAction SilentlyContinue
    }
}
