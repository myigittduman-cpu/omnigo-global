param([string]$NodePath, [string]$BackupRoot)
$ErrorActionPreference='Stop'
$project=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
if ($BackupRoot) { $project=(Resolve-Path -LiteralPath $BackupRoot -ErrorAction Stop).ProviderPath }
$env:OMNIGO_BACKUP_DATA_ROOT=$project
$configFile=Join-Path $project 'data/deployment-access/external-archive.json'
$log=Join-Path $project 'data/recovery/external-archive-task.log'
try {
    $config=Get-Content -Raw -LiteralPath $configFile -Encoding UTF8 | ConvertFrom-Json
    if (!$config.volumeId) { throw 'Harici disk tanımlanmamış.' }
    $vol=@(Get-Volume | Where-Object { $_.UniqueId -eq $config.volumeId -and $_.DriveLetter })
    if ($vol.Count -eq 0) {
        @{state='waiting_for_disk';checkedAt=[DateTime]::UtcNow.ToString('o');message='Harici disk takılı değil. Disk bağlandığında yeniden denenecek.'} |
            ConvertTo-Json -Compress | Set-Content -LiteralPath $log -Encoding UTF8
        exit 2
    }
    if ($vol.Count -ne 1) { throw 'Harici disk eşleşmesi belirsiz.' }
    $drive=$vol[0].DriveLetter
    $disk=Get-Partition -DriveLetter $drive | Get-Disk
    if (@($disk).Count -ne 1 -or $disk.IsBoot -or $disk.IsSystem -or $disk.IsReadOnly -or $disk.IsOffline) { throw 'Harici disk kullanılamıyor.' }
    . (Join-Path $PSScriptRoot 'backup-runtime.ps1')
    exit (Invoke-OmnigoBackupNode -NodePath $NodePath -ScriptPath (Join-Path $PSScriptRoot 'local-retention.mjs') -Argument ("${drive}:\") -LogPath $log)
} catch {
    'Harici disk arşivi başlatılamadı. Disk ve görev ayarlarını kontrol edin.' | Set-Content -LiteralPath $log -Encoding UTF8
    exit 1
}
