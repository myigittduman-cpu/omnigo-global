function Resolve-OmnigoBackupNode {
    [CmdletBinding()]
    param([string]$NodePath)
    $candidates = @(
        $NodePath
        (Join-Path $PSScriptRoot 'data/runtime/node.exe')
        (Join-Path $env:ProgramFiles 'nodejs/node.exe')
        (Join-Path $env:USERPROFILE '.cache/codex-runtimes/codex-primary-runtime/dependencies/node/bin/node.exe')
        (Get-Command node.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty Source)
    )
    foreach ($candidate in $candidates) {
        if (!$candidate -or !(Test-Path -LiteralPath $candidate -PathType Leaf)) { continue }
        $file = Get-Item -LiteralPath $candidate -ErrorAction Stop
        if ($file.Name -eq 'node.exe' -and $file.VersionInfo.FileMajorPart -ge 24) { return $file.FullName }
    }
    throw 'Node.js 24 veya daha yeni bir sürüm bulunamadı.'
}

function Install-OmnigoBackupNode {
    [CmdletBinding()]
    param()
    # Keep an independent executable when an application package is replaced.
    $source = Resolve-OmnigoBackupNode
    $target = Join-Path $PSScriptRoot 'data/runtime/node.exe'
    if ($source -eq $target) { return $target }
    [void][IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($target))
    $temp = $target + '.' + [guid]::NewGuid() + '.exe'
    try {
        [IO.File]::Copy($source, $temp)
        if ((Get-FileHash -LiteralPath $source).Hash -ne (Get-FileHash -LiteralPath $temp).Hash) {
            throw 'Node.js dosya doğrulaması başarısız.'
        }
        [IO.File]::Move($temp, $target)
    } finally {
        if ([IO.File]::Exists($temp)) { [IO.File]::Delete($temp) }
    }
    return $target
}

function Invoke-OmnigoBackupNode {
    [CmdletBinding()]
    param(
        [string]$NodePath,
        [Parameter(Mandatory)][string]$ScriptPath,
        [string]$Argument = '',
        [Parameter(Mandatory)][string]$LogPath
    )
    if ($Argument -notmatch '^(?:--apply|[A-Za-z]:\\)?$') { throw 'Geçersiz yedekleme parametresi.' }
    $child = [Diagnostics.Process]::new()
    $log = $null
    try {
        $child.StartInfo.FileName = Resolve-OmnigoBackupNode -NodePath $NodePath
        $child.StartInfo.WorkingDirectory = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
        $child.StartInfo.Arguments = ('"' + $ScriptPath + '" ' + $Argument)
        $child.StartInfo.UseShellExecute = $false
        $child.StartInfo.CreateNoWindow = $true
        $child.StartInfo.RedirectStandardOutput = $true
        $child.StartInfo.RedirectStandardError = $true
        $log = [IO.File]::Open($LogPath, 'Create', 'Write', 'Read')
        if (!$child.Start()) { throw 'Yedekleme başlatılamadı.' }
        $output = $child.StandardOutput.BaseStream.CopyToAsync($log)
        # Never log unsanitized process errors that may contain credentials.
        $errors = $child.StandardError.BaseStream.CopyToAsync([IO.Stream]::Null)
        $child.WaitForExit()
        $output.GetAwaiter().GetResult() | Out-Null
        $errors.GetAwaiter().GetResult() | Out-Null
        if ($child.ExitCode -ne 0) {
            $record = [Text.Encoding]::UTF8.GetBytes((@{state='failed'; exitCode=$child.ExitCode; checkedAt=[DateTime]::UtcNow.ToString('o')} | ConvertTo-Json -Compress) + [Environment]::NewLine)
            $log.Write($record, 0, $record.Length)
        }
        return $child.ExitCode
    } finally {
        if ($log) { $log.Dispose() }
        $child.Dispose()
    }
}
