@echo off
rem Uploads the client guide "Guida al Safari ed al Trekking in Tanzania" (PC + smartphone PDF) to www.savannahexplorers.com/pdf/,
rem backing up the old files on the server. Source: C:\Dropbox\Exchange\Savannah-Hub\ManualeGuidaSafari
rem The names must not change: the travel info mail links them (modules/iti/includes/client_docs.php).
rem One SSH connection, tried up to 6 times: BlueHost often refuses a connection (see upload_jambo.bat).
setlocal
set "KEY=%USERPROFILE%\.ssh\bluehost_hub"
set "H=savannp5@box2233.bluehost.com"
set "SRC=C:\Dropbox\Exchange\Savannah-Hub\ManualeGuidaSafari"
set "TAR=%SystemRoot%\System32\tar.exe"
set "F1=Guida al Safari ed al Trekking in Tanzania.pdf"
set "F2=Guida al Safari ed al Trekking in Tanzania - SMARTPHONE.pdf"
if not exist "%SRC%\%F1%" goto missing
if not exist "%SRC%\%F2%" goto missing
set "REMOTE=set -e; rm -rf guida_upload; mkdir guida_upload; tar -xf - -C guida_upload; B=public_html/pdf/_old_guida_$(date +%%Y%%m%%d); mkdir -p $B; cp -pn public_html/pdf/Guida\ al\ Safari*.pdf $B/ 2>/dev/null || true; chmod 644 guida_upload/*.pdf; mv -f guida_upload/*.pdf public_html/pdf/; rmdir guida_upload; ls -la public_html/pdf | grep 'Guida al'"
set N=0
:try
set /a N+=1
echo Uploading the guide (about 30 MB), attempt %N% of 6...
"%TAR%" -cf - -C "%SRC%" "%F1%" "%F2%" | ssh -i "%KEY%" -p 2222 -o BatchMode=yes -o ConnectTimeout=30 %H% "%REMOTE%"
if not errorlevel 1 goto ok
if %N% geq 6 goto err
echo Not completed: new attempt in 20 seconds...
ping -n 21 127.0.0.1 >nul
goto try
:ok
echo.
echo Done.
pause
exit /b 0
:missing
echo ERROR: guide PDF not found in %SRC%
pause
exit /b 1
:err
echo.
echo ERROR: upload not completed after 6 attempts. If BlueHost refuses the connection, run it again later.
pause
exit /b 1
