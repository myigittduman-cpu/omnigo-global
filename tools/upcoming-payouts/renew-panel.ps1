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
if(!$Check){
 Add-Type -AssemblyName System.Windows.Forms
 $answer=[Windows.Forms.MessageBox]::Show("Bu mağazanın özel Chrome profilini açmak istiyor musunuz? İlk girişte Chrome sorarsa Kaydet düğmesine basın. Sonraki girişte kayıtlı hesabınızı seçerek parolayı doldurabilirsiniz. Yalnızca kendiniz başlattıysanız onaylayın. Giriş için en fazla 10 dakikanız var. İşlem bitince yalnızca özel Edge penceresini kapatın.",$title,'YesNo','Question','Button2')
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
 Start-Process $edge.FullName -ArgumentList '--inprivate','--new-window',"""$endpoint#autoconnect=1&resize=scale"""
 [void][Windows.Forms.MessageBox]::Show("Özel pencerenin ilk bağlantı kodu: $pin`n`nBu tek kullanımlık bağlantı kodunu yalnızca 127.0.0.1 adresindeki noVNC penceresinde kullanın. Sonra mağazayı ve pazaryerinin adresini kontrol edin. Şifre ve SMS kodunu yalnızca pazaryerine girin. Chrome parola kaydı önerirse Kaydet düğmesine basın. İşlem bittiğinde Edge penceresini kapatın.",$title)
} catch {
 if($Check){throw 'Panel check failed'}
 [void][Windows.Forms.MessageBox]::Show('Bağlantı açılamadı. Aktarım veya başka bir giriş işlemi sürüyor olabilir. Birkaç dakika sonra tekrar deneyin.',$title)
} finally {$pin=$null}
