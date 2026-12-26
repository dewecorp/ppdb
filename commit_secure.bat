@echo off
setlocal EnableExtensions DisableDelayedExpansion
cd /d "%~dp0"
set "ROOT=%CD%"
set "GIT=git -c "safe.directory=*""
set "DEFAULT_REMOTE=https://github.com/dewecorp/ppdb.git"

where git >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Git tidak ditemukan di PATH.
    goto :fail
)

%GIT% rev-parse --is-inside-work-tree >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Folder ini bukan repository Git.
    goto :fail
)

rem --- Pesan commit ---
set "MSG="
:collect_args
if "%~1"=="" goto :args_collected
if defined MSG goto :append_arg
set "MSG=%~1"
shift
goto :collect_args
:append_arg
set "MSG=%MSG% %~1"
shift
goto :collect_args
:args_collected
if not defined MSG set /p "MSG=Pesan commit: "
if not defined MSG (
    echo [ERROR] Pesan commit wajib diisi.
    goto :fail
)
set "MSG=%MSG:"=%"
if not defined MSG (
    echo [ERROR] Pesan commit wajib diisi.
    goto :fail
)

rem --- Identitas Git lokal ---
set "UNAME="
for /f "delims=" %%A in ('%GIT% config --get user.name 2^>nul') do set "UNAME=%%A"
if defined UNAME goto :have_uname
set "UNAME=dewecorp"
set "INPUT="
set /p "INPUT=Nama Git [dewecorp]: "
if defined INPUT set "UNAME=%INPUT%"
%GIT% config user.name "%UNAME%"
:have_uname

set "UEMAIL="
for /f "delims=" %%A in ('%GIT% config --get user.email 2^>nul') do set "UEMAIL=%%A"
if defined UEMAIL goto :have_uemail
set "UEMAIL=dewecorp@gmail.com"
set "INPUT="
set /p "INPUT=Email Git [dewecorp@gmail.com]: "
if defined INPUT set "UEMAIL=%INPUT%"
%GIT% config user.email "%UEMAIL%"
:have_uemail

rem --- Remote origin ---
%GIT% remote get-url origin >nul 2>&1
if errorlevel 1 (
    echo Remote origin belum ada. Menambahkan origin: %DEFAULT_REMOTE%
    %GIT% remote add origin "%DEFAULT_REMOTE%"
    if errorlevel 1 (
        echo [ERROR] Gagal menambahkan remote origin.
        goto :fail
    )
)

rem --- Branch aktif ---
set "BRANCH="
for /f "delims=" %%B in ('%GIT% symbolic-ref --short HEAD 2^>nul') do set "BRANCH=%%B"
if not defined BRANCH (
    for /f "delims=" %%B in ('%GIT% rev-parse --abbrev-ref HEAD 2^>nul') do set "BRANCH=%%B"
)
if not defined BRANCH (
    echo [ERROR] Tidak dapat membaca branch aktif.
    goto :fail
)
if /i "%BRANCH%"=="HEAD" (
    echo [ERROR] HEAD dalam kondisi detached. Pindah ke branch terlebih dahulu.
    goto :fail
)
echo Branch aktif: %BRANCH%

echo.
echo Sinkronisasi informasi remote...
%GIT% fetch --all --prune
if errorlevel 1 (
    echo [PERINGATAN] Gagal fetch remote. Proses tetap dilanjutkan.
)

rem --- Commit perubahan lokal ---
set "HAS_CHANGES=0"
for /f "delims=" %%S in ('%GIT% status --porcelain 2^>nul') do set "HAS_CHANGES=1"
if "%HAS_CHANGES%"=="1" (
    echo.
    echo Menambahkan dan commit perubahan...
    %GIT% add -A
    if errorlevel 1 (
        echo [ERROR] Gagal menambahkan perubahan ke staging.
        goto :fail
    )
    %GIT% commit -m "%MSG%"
    if errorlevel 1 (
        echo [ERROR] Commit gagal. Periksa pesan atau status Git.
        goto :fail
    )
) else (
    echo.
    echo Tidak ada perubahan lokal untuk di-commit.
)

rem --- Pull rebase dan push ---
set "PUSH_OK=1"
set "UPSTREAM="
for /f "delims=" %%U in ('%GIT% rev-parse --abbrev-ref --symbolic-full-name "@{u}" 2^>nul') do set "UPSTREAM=%%U"

echo.
if defined UPSTREAM (
    echo Menarik perubahan remote dengan git pull --rebase...
    %GIT% pull --rebase
    if errorlevel 1 (
        set "PUSH_OK=0"
        echo [PERINGATAN] git pull --rebase gagal. Selesaikan konflik lalu jalankan ulang script.
    )
)

if "%PUSH_OK%"=="1" (
    echo Mendorong perubahan ke remote...
    if defined UPSTREAM (
        %GIT% push
    ) else (
        %GIT% push -u origin "%BRANCH%"
    )
    if errorlevel 1 (
        set "PUSH_OK=0"
        echo [PERINGATAN] Push gagal. Periksa koneksi, kredensial, atau hak akses remote.
    )
)

rem --- Backup ZIP lokal dan paket hosting ---
call :make_backups
if errorlevel 1 goto :fail

echo.
if not "%PUSH_OK%"=="1" (
    echo [SELESAI SEBAGIAN] Commit lokal dan backup ZIP sudah dibuat, tetapi push belum berhasil.
    pause
    exit /b 1
)

echo [SELESAI] Commit, push, dan backup ZIP berhasil.
echo Backup proyek : backups\project-backup.zip
echo Paket hosting : _release\ppdb_hosting_latest.zip
pause
exit /b 0

:make_backups
echo.
echo Membuat backup ZIP...
where tar.exe >nul 2>&1
if errorlevel 1 (
    echo [ERROR] tar.exe tidak ditemukan. Backup ZIP tidak dapat dibuat.
    exit /b 1
)

if not exist "backups" mkdir "backups"
del /f /q "%ROOT%\backups\project-backup.zip" >nul 2>&1
tar.exe -a -c -f "%ROOT%\backups\project-backup.zip" --exclude=.git --exclude=backups --exclude=_release --exclude=.agents --exclude=.qoder --exclude=.codex --exclude=wp-admin --exclude=wp-content --exclude=wp-includes --exclude=*.zip --exclude=*.sql --exclude=*.log --exclude=*.bak --exclude=*.old -C "%ROOT%" *
if errorlevel 1 (
    echo [ERROR] Gagal membuat backups\project-backup.zip
    exit /b 1
)

if not exist "_release" mkdir "_release"
del /f /q "%ROOT%\_release\ppdb_hosting_*.zip" >nul 2>&1
tar.exe -a -c -f "%ROOT%\_release\ppdb_hosting_latest.zip" --exclude=.git --exclude=.qoder --exclude=.agents --exclude=.codex --exclude=wp-admin --exclude=wp-content --exclude=wp-includes --exclude=*.zip --exclude=*.sql --exclude=*.log --exclude=*.bak --exclude=*.old -C "%ROOT%" ".htaccess" "admin" "assets" "uploads" "backups" "cetak_kartu.php" "config.php" "data_pendaftar.php" "edit_pendaftar.php" "index.php" "simpan_pendaftaran.php"
if errorlevel 1 (
    echo [ERROR] Gagal membuat _release\ppdb_hosting_latest.zip
    exit /b 1
)

echo Backup proyek : backups\project-backup.zip
echo Paket hosting : _release\ppdb_hosting_latest.zip
exit /b 0

:fail
echo.
echo [GAGAL] Proses dibatalkan.
pause
exit /b 1
