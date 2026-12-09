param([Parameter(Mandatory)][string]$NodePath)
$ErrorActionPreference='Stop'
$project=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$configFile=Join-Path $project 'data/deployment-access/external-archive.json'
$log=Join-Path $project 'data/recovery/external-archive-task.log'
try {
    $config=Get-Content -Raw -LiteralPath $configFile | ConvertFrom-Json
    if (!$config.volumeId) { exit 0 }
    $vol=@(Get-Volume | Where-Object { $_.UniqueId -eq $config.volumeId -and $_.DriveLetter })
    if ($vol.Count -eq 0) { exit 0 }
    if ($vol.Count -ne 1) { throw 'Ambiguous destination' }
    $drive=$vol[0].DriveLetter
    $disk=Get-Partition -DriveLetter $drive | Get-Disk
    if ($disk.IsBoot -or $disk.IsSystem) { throw 'Invalid destination' }
    $ErrorActionPreference='Continue'
    & $NodePath (Join-Path $PSScriptRoot 'external-archive.mjs') ("${drive}:\") *> $log
    exit $LASTEXITCODE
} catch {
    $_.Exception.Message | Set-Content -LiteralPath $log
    exit 1
}
