param([string]$NodePath, [switch]$ApplyRetention, [string]$BackupRoot)
$ErrorActionPreference='Stop'
$projectPath=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
if ($BackupRoot) { $projectPath=(Resolve-Path -LiteralPath $BackupRoot -ErrorAction Stop).ProviderPath }
$env:OMNIGO_BACKUP_DATA_ROOT=$projectPath
Set-Location -LiteralPath $projectPath
$logPath=Join-Path $projectPath 'data/recovery/scheduled.log'
try {
    . (Join-Path $PSScriptRoot 'backup-runtime.ps1')
    if ($ApplyRetention) {
        exit (Invoke-OmnigoBackupNode -NodePath $NodePath -ScriptPath (Join-Path $PSScriptRoot 'retention.mjs') -Argument '--apply' -LogPath $logPath)
    }
    # Preserve the copy-only behavior of previously installed launchers.
    exit (Invoke-OmnigoBackupNode -NodePath $NodePath -ScriptPath (Join-Path $PSScriptRoot 'pull.mjs') -LogPath $logPath)
} catch {
    'Yedek kopyalama başlatılamadı. Çalıştırma dosyasını ve görev ayarlarını kontrol edin.' | Set-Content -LiteralPath $logPath -Encoding UTF8
    exit 1
}
