[CmdletBinding()]
param(
 [Parameter(Mandatory)][ValidateSet('fiesta','terzioglu','vizyona')][string]$Store,
 [Parameter(Mandatory)][ValidateSet('ptt','idefix','cicek')][string]$Provider,
 [switch]$Check
)
$ErrorActionPreference='Stop'
if($Provider -eq 'cicek' -and $Store -ne 'fiesta'){throw 'Unsupported account'}
$names=@{fiesta='Fiesta Ankastre';terzioglu='Terzioğlu Shop';vizyona='Vizyona';ptt='PTT AVM';idefix='İdefix';cicek='Çiçeksepeti'}
$title="Omnigo · $($names[$Store]) · $($names[$Provider])"
function Open-PanelViewer([string]$Browser,[int]$Port,[string]$AccessCode){
 if($Port -lt 31000 -or $Port -ge 46000 -or $AccessCode -cnotmatch '^[A-Za-z0-9+/]{8}$'){throw 'Invalid viewer'}
 # A one-use loopback redirect keeps the disposable viewer code out of command lines.
 $ticket=[Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
 $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
 $listener.ExclusiveAddressUse=$true
 try{
  $listener.Start(2)
  $localPort=$listener.LocalEndpoint.Port
  Start-Process $Browser -ArgumentList '--inprivate','--new-window',"http://127.0.0.1:$localPort/$ticket"
  $deadline=[Diagnostics.Stopwatch]::StartNew()
  while($deadline.Elapsed.TotalSeconds -lt 25){
   if(!$listener.Pending()){Start-Sleep -Milliseconds 50;continue}
   $connection=$listener.AcceptTcpClient()
   try{
    $stream=$connection.GetStream()
    $stream.ReadTimeout=1500
    $stream.WriteTimeout=1500
    $buffer=[byte[]]::new(8192)
    $offset=0
    do{
     $n=$stream.Read($buffer,$offset,$buffer.Length-$offset)
     $offset+=$n
     $request=[Text.Encoding]::ASCII.GetString($buffer,0,$offset)
    }while($n -gt 0 -and $offset -lt $buffer.Length -and !$request.Contains("`r`n`r`n"))
    if(!$request.StartsWith("GET /$ticket HTTP/1.1`r`n") -or !$request.Contains("`r`nHost: 127.0.0.1:$localPort`r`n")){continue}
    $url="http://127.0.0.1:$Port/vnc.html#autoconnect=1&resize=scale&password="+[uri]::EscapeDataString($AccessCode)
    $response=[Text.Encoding]::ASCII.GetBytes("HTTP/1.1 303 See Other`r`nLocation: $url`r`nCache-Control: no-store`r`nReferrer-Policy: no-referrer`r`nContent-Length: 0`r`nConnection: close`r`n`r`n")
    $stream.Write($response,0,$response.Length)
    return
   }catch [IO.IOException]{continue}finally{$connection.Dispose()}
  }
  throw 'Viewer timeout'
 }finally{$listener.Stop()}
}
if(!$Check){
 Add-Type -AssemblyName System.Windows.Forms
 $answer=[Windows.Forms.MessageBox]::Show("Bu mağazanın özel Chrome profilini açmak istiyor musunuz? Bağlantı kodu otomatik girilir. Parolanızı ve SMS kodunu yalnızca resmi satıcı sayfasında kullanın. İlk girişte Chrome sorarsa Kaydet düğmesine basın. Sonraki girişte kayıtlı hesabınızı seçerek parolayı doldurabilirsiniz. Yalnızca kendiniz başlattıysanız onaylayın. Giriş için en fazla 10 dakikanız var. İşlem bitince yalnızca özel Edge penceresini kapatın.",$title,'YesNo','Question','Button2')
 if($answer -ne 'Yes'){return}
}
try{
 $remote=(Get-Content -LiteralPath "$PSScriptRoot/renew-panel.sh" -Raw -Encoding utf8).Replace([string][char]13,'')
 . "$HOME/.ssh/omnigo-worker01/setup.ps1"
 $mode=if($Check){'check'}else{'renew'}
 $pin=$remote | & "$sshbin/ssh.exe" @opts "tr -d '\r' | bash -se -- $Store $Provider $mode"
 if($LASTEXITCODE -ne 0){throw 'Unavailable'}
 if($Check){if($pin -cne 'OK'){throw 'Unexpected reply'};return $true}
 if($pin -isnot [string] -or $pin -cnotmatch '^[a-zA-Z0-9+/]{8}$'){throw 'Unexpected reply'}
 $port=Get-Random -Minimum 31000 -Maximum 46000
 $arguments=@('-o','ExitOnForwardFailure=yes','-L',"127.0.0.1:$($port):127.0.0.1:16080")+$opts+@('while systemctl is-active --quiet omnigo-panel-renew; do sleep 2; done')
 $tunnel=Start-Process "$sshbin/ssh.exe" -ArgumentList ($arguments | ForEach-Object {'"'+$_+'"'}) -WindowStyle Hidden -PassThru
 $endpoint="http://127.0.0.1:$port/vnc.html"
 for($i=0;$i -lt 20;$i++){
  Start-Sleep -Milliseconds 500
  if($tunnel.HasExited){throw 'Tunnel unavailable'}
  try{if((Invoke-WebRequest $endpoint -TimeoutSec 2 -MaximumRedirection 0 -NoProxy).StatusCode -eq 200){break}}catch{}
 }
 if($i -eq 20){throw 'Viewer unavailable'}
 $edge=Get-ChildItem 'C:/Program Files*/Microsoft/Edge/Application/msedge.exe' | Select-Object -First 1
 Open-PanelViewer -Browser $edge.FullName -Port $port -AccessCode $pin
} catch {
 if($Check){throw 'Panel check failed'}
 [void][Windows.Forms.MessageBox]::Show('Bağlantı açılamadı. Aktarım veya başka bir giriş işlemi sürüyor olabilir. Birkaç dakika sonra tekrar deneyin.',$title)
} finally {$pin=$null}
