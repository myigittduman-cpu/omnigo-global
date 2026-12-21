[CmdletBinding(SupportsShouldProcess)]
param()
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../windows/new-hidden-task-action.ps1')
. (Join-Path $PSScriptRoot 'backup-runtime.ps1')
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$windowsScriptHost = Join-Path $env:WINDIR 'System32/wscript.exe'
$shell = Join-Path $env:WINDIR 'System32/WindowsPowerShell/v1.0/powershell.exe'
$plans = @(
    @{
        Name = 'Omnigo Harici Disk Yedek Arsivi'
        Legacy = 'external-archive-local.vbs'
        Launcher = 'data/external-archive.vbs'
        Runner = 'external-archive-task.ps1'
        Module = 'external-archive.mjs'
        Retention = $false
    }
    @{
        Name = 'Omnigo Portal Yedek Kopyasi'
        Legacy = 'run-task-hidden.vbs'
        Launcher = 'data/verified-retention.vbs'
        Runner = 'run-hidden.ps1'
        Module = 'retention.mjs'
        Retention = $true
    }
)

# Validate both jobs before changing either. Do not claim similarly named tasks.
foreach ($plan in $plans) {
    $job = Get-ScheduledTask -TaskPath '\' -TaskName $plan.Name
    $arguments = @($plan.Legacy, $plan.Launcher) | ForEach-Object {
        '//B //NoLogo "' + [IO.Path]::GetFullPath((Join-Path $PSScriptRoot $_)) + '"'
    }
    if (@($job.Actions).Count -ne 1 -or $job.Actions[0].Execute -ne $windowsScriptHost -or
        $job.Actions[0].WorkingDirectory -ne $root -or $job.Actions[0].Arguments -notin $arguments -or
        $job.Principal.UserId -notin @($identity.Name, $identity.User.Value, $env:USERNAME) -or
        $job.Principal.LogonType -ne 'Interactive' -or $job.Principal.RunLevel -ne 'Limited') {
        throw "Görevin kaynağı veya kullanıcı yetkisi doğrulanamadı. $($plan.Name)"
    }
    if ($job.State -eq 'Running') { throw "Çalışan görev tamamlandıktan sonra tekrar deneyin. $($plan.Name)" }
    foreach ($file in @($plan.Module, $plan.Runner)) {
        if (!(Test-Path -LiteralPath (Join-Path $PSScriptRoot $file) -PathType Leaf)) { throw "Eksik dosya $file" }
    }
    $plan.Settings = $job.Settings
}

if (!$PSCmdlet.ShouldProcess('Omnigo', 'İki yedekleme görevinin başlatıcısını onar ve son 7 yedeği saklama kuralını etkinleştir')) { return }
$node = Install-OmnigoBackupNode
foreach ($plan in $plans) {
    $arguments = '-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "' +
        (Join-Path $PSScriptRoot $plan.Runner) + '" -NodePath "' + $node + '"'
    if ($plan.Retention) {
        $arguments += ' -ApplyRetention'
        $limit = [Xml.XmlConvert]::ToTimeSpan($plan.Settings.ExecutionTimeLimit)
        if ($limit.TotalHours -gt 0 -and $limit.TotalHours -lt 12) { $plan.Settings.ExecutionTimeLimit = 'PT12H' }
    }
    $action = New-OmnigoHiddenTaskAction -Executable $shell -Arguments $arguments -WorkingDirectory $root -LauncherPath (Join-Path $PSScriptRoot $plan.Launcher)
    # Omit triggers and principal so the scheduler retains the original values.
    Set-ScheduledTask -TaskPath '\' -TaskName $plan.Name -Action $action -Settings $plan.Settings |
        Select-Object TaskName, State, @{Name='ExecutionTimeLimit'; Expression={$_.Settings.ExecutionTimeLimit}}
}
