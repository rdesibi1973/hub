@echo off
rem Uploads the Jambo PDFs and the Tanzania map to the website (www.savannahexplorers.com/pdf/), backing up the old ones on the server.
rem Source: C:\Dropbox\SALES TEAM - info for customers\Jambo PDF - all languages
rem One SSH connection for everything, tried up to 6 times: BlueHost often refuses a connection (22 Dec 2026).
setlocal
set "KEY=%USERPROFILE%\.ssh\bluehost_hub"
set "H=savannp5@box2233.bluehost.com"
set "SRC=C:\Dropbox\SALES TEAM - info for customers\Jambo PDF - all languages"
set "TOOLS=%~dp0"
set "TAR=%SystemRoot%\System32\tar.exe"
set "REMOTE=mkdir -p jambo_upload && tar -xf - -C jambo_upload && sed -i 's/\r$//' jambo_upload/upload_jambo_install.sh && bash jambo_upload/upload_jambo_install.sh"
set N=0
:try
set /a N+=1
echo Uploading and installing the PDFs, attempt %N% of 6...
"%TAR%" -cf - -C "%SRC%" "Jambo da Savannah Explorers IT.pdf" "Jambo from Savannah Explorers.pdf" "Jambo da Savannah Explorers FR.pdf" "Jambo da Savannah Explorers SPA.pdf" "Jambo da Savannah Explorers KENYA IT.pdf" "Jambo from Savannah Explorers KENYA.pdf" "TanzaniaMap-compressed.pdf" -C "%TOOLS%." "upload_jambo_install.sh" | ssh -i "%KEY%" -p 2222 -o BatchMode=yes -o ConnectTimeout=30 %H% "%REMOTE%"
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
:err
echo.
echo ERROR: upload not completed after 6 attempts. Read the messages above; if BlueHost refuses the connection, run it again later.
pause
exit /b 1
