@echo off
chcp 65001 >nul
REM Запуск PostMap на своём компьютере. Нужен XAMPP (PHP + MySQL), MySQL должен быть запущен.
cd /d "%~dp0"
set PHP=php
where php >nul 2>nul || set PHP=C:\xampp\php\php.exe
if not exist "backend\.env" (
  echo Нет файла backend\.env — скопируйте backend\.env.example в backend\.env и заполните.
  pause
  exit /b
)
echo PostMap запущен: откройте в браузере http://localhost:8080
echo Чтобы остановить — закройте это окно.
start "" http://localhost:8080
"%PHP%" -d upload_max_filesize=25M -d post_max_size=110M -d memory_limit=512M -S localhost:8080 dev-server.php
pause
