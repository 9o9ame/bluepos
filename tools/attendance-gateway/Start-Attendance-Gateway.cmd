@echo off
setlocal
rem Choose the private JSON downloaded from the BluePOS Attendance Machine UI.
set "BLUEPOS_GATEWAY_SCRIPT=%~dp0sync.php"
powershell -NoProfile -Command "Add-Type -AssemblyName System.Windows.Forms; $d=New-Object System.Windows.Forms.OpenFileDialog; $d.InitialDirectory=[Environment]::GetFolderPath('UserProfile')+'\Downloads'; $d.Filter='BluePOS gateway config|*.json'; if($d.ShowDialog() -eq 'OK'){ $dir=Join-Path $env:LOCALAPPDATA 'BluePOS\Attendance'; New-Item -ItemType Directory -Path $dir -Force | Out-Null; $target=Join-Path $dir ([IO.Path]::GetFileName($d.FileName)); Copy-Item -LiteralPath $d.FileName -Destination $target -Force; & php $env:BLUEPOS_GATEWAY_SCRIPT $target }"
pause
