@echo off
rem "Create Program with AI" worker: checks the Hub queue, starts Claude Code on one job when there is one.
rem Windows scheduled task every minute, normal priority (5):  tools\ai_program_worker.bat
rem   ai_program_worker.bat --check    only the queue count
rem   ai_program_worker.bat --dry      print the Claude command without running it
rem Options: see tools\ai_program_worker.php
setlocal
set "PHP=C:\Utility\PHP\php.exe"
set "EXT="
for %%e in (curl openssl mbstring) do (
  "%PHP%" -r "exit(extension_loaded('%%e') ? 0 : 1);" 2>nul || call set "EXT=%%EXT%% -d extension=%%e"
)
"%PHP%" -d extension_dir="C:\Utility\PHP\ext" %EXT% "%~dp0ai_program_worker.php" %*
