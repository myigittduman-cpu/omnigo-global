[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateSet('Stage','Publish','Verify')][string]$Mode,
    [string]$Runtime = (Split-Path (Split-Path (Get-Command node.exe).Source))
)
$ErrorActionPreference='Stop'
. "$PSScriptRoot/../windows/new-hidden-task-action.ps1"
$root=Join-Path $env:LOCALAPPDATA 'Omnigo\FiestaPtt'
$stage=Join-Path $root 'stage'
$app=Join-Path $root 'app'
$name='Omnigo Fiesta PTT Payouts'
$files=@('fiesta-ptt.mjs','browser/panel-format.js','browser/panel-reader.js')
function Assert-ReaderFiles([string]$dir) {
    foreach($file in $files) {
        if ((Get-FileHash "$dir/$file").Hash -ne (Get-FileHash "$PSScriptRoot/$file").Hash) {throw "Mismatch $file"}
    }
    foreach($file in 'bin/node.exe','node_modules/playwright-core/package.json') {
        if ((Get-FileHash "$dir/$file").Hash -ne (Get-FileHash "$Runtime/$file").Hash) {throw "Mismatch $file"}
    }
    Push-Location $dir
    try {
        & "$dir/bin/node.exe" -e "require('playwright-core').chromium.name()"
        if ($LASTEXITCODE) {throw 'Runtime check failed'}
    } finally {Pop-Location}
}
if ($Mode -ne 'Verify') {
    if ((Test-Path $app) -or (Get-ScheduledTask | Where-Object TaskName -eq $name)) {throw 'Existing installation'}
    if (!(Test-Path "$root/profile/Default")) {throw 'Missing Edge profile'}
    if ($Mode -eq 'Stage') {
        New-Item -ItemType Directory -Path "$stage/browser","$stage/node_modules" -Force | Out-Null
        if (!(Test-Path "$stage/bin")) {Copy-Item -LiteralPath "$Runtime/bin" -Destination "$stage/bin" -Recurse}
        if (!(Test-Path "$stage/node_modules/playwright-core")) {
            Copy-Item -LiteralPath "$Runtime/node_modules/playwright-core" -Destination "$stage/node_modules/playwright-core" -Recurse
        }
        foreach ($file in $files) { Copy-Item -LiteralPath "$PSScriptRoot/$file" -Destination "$stage/$file" }
        Assert-ReaderFiles $stage
        return
    }
    Assert-ReaderFiles $stage
    Rename-Item -LiteralPath $stage -NewName 'app'
    try {
        $action=New-OmnigoHiddenTaskAction -Executable "$app\bin\node.exe" -Arguments 'fiesta-ptt.mjs' -WorkingDirectory $app -LauncherPath "$app\run.vbs"
        $trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(5) -RepetitionInterval (New-TimeSpan -Minutes 15)
        $settings=New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 4) -MultipleInstances IgnoreNew
        $principal=New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
        Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal | Out-Null
    } catch {
        Rename-Item -LiteralPath $app -NewName 'stage'
        throw
    }
}
Assert-ReaderFiles $app
$task=Get-ScheduledTask -TaskName $name
if ($task.Actions.Execute -ne "$env:WINDIR\System32\wscript.exe" -or
    $task.Actions.Arguments -ne ('//B //NoLogo "'+$app+'\run.vbs"') -or
    $task.Triggers.Repetition.Interval -ne 'PT15M' -or !$task.Settings.Enabled -or
    !(Test-Path "$app/run.vbs")) {throw 'Invalid task configuration'}
