[CmdletBinding()]
param([Parameter(Mandatory)][ValidateSet('Preflight','Install','Verify')][string]$Phase)
$ErrorActionPreference='Stop'
$target=Join-Path $env:LOCALAPPDATA 'Omnigo\PanelRenewal'
$runner=(Get-Process -Id $PID).Path
if($PSVersionTable.PSVersion -lt [version]'7.3' -or !(Test-Path "$HOME/.ssh/omnigo-worker01/setup.ps1")){throw 'Missing local prerequisites'}
$entries=@{}
foreach($store in 'fiesta','terzioglu','vizyona'){
 foreach($provider in 'ptt','idefix','cicek'){
  if($provider -eq 'cicek' -and $store -ne 'fiesta'){continue}
  $key="HKCU:\Software\Classes\omnigo-$store-$provider"
  # Never interpolate a URL or any website input in a command.
  $entries[$key]='"'+$runner+'" -NoLogo -NoProfile -WindowStyle Hidden -File "'+$target+'\renew-panel.ps1" -Store '+$store+' -Provider '+$provider
  if($Phase -ne 'Verify' -and (Test-Path -LiteralPath $key)){throw 'Protocol already registered'}
  if($Phase -eq 'Preflight'){
   $ready=& "$PSScriptRoot/renew-panel.ps1" -Store $store -Provider $provider -Check
   if($ready -ne $true){throw 'Account unavailable'}
  }
 }
}
if($Phase -ne 'Verify' -and (Test-Path -LiteralPath $target)){throw 'Installation already present'}
if($Phase -eq 'Preflight'){return $true}
if($Phase -eq 'Install'){
 New-Item -Path $target -ItemType Directory -ErrorAction Stop | Out-Null
 foreach($name in 'renew-panel.ps1','renew-panel.sh'){
  Copy-Item -LiteralPath "$PSScriptRoot/$name" -Destination $target -ErrorAction Stop
 }
 foreach($key in $entries.Keys){
  New-Item -Path $key -Value 'URL:Omnigo Panel' | Out-Null
  New-ItemProperty -Path $key -Name 'URL Protocol' -Value '' -PropertyType String | Out-Null
  New-Item -Path "$key\shell\open\command" -Force -Value $entries[$key] | Out-Null
 }
}
foreach($name in 'renew-panel.ps1','renew-panel.sh'){
 if((Get-FileHash "$target/$name").Hash -ne (Get-FileHash "$PSScriptRoot/$name").Hash){throw 'Helper mismatch'}
}
foreach($key in $entries.Keys){
 if((Get-Item "$key\shell\open\command").GetValue('') -cne $entries[$key] -or
    (Get-Item $key).GetValue('URL Protocol') -ne ''){throw 'Protocol mismatch'}
}
return $true
