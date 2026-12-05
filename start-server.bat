@echo off
title Movie Ticket Booking - Local Mobile Server
echo ========================================================
echo Starting Cinema Booking Server for Mobile / Local Access
echo ========================================================
echo Local PC URL:    http://localhost:8000
echo Mobile WiFi URL: http://192.168.31.184:8000
echo.
echo Make sure your phone is connected to the SAME Wi-Fi network!
echo Press Ctrl+C anytime to stop the server.
echo ========================================================
echo.

where php >nul 2>nul
if %ERRORLEVEL% equ 0 (
    php -S 0.0.0.0:8000 router.php
) else (
    echo [INFO] Using XAMPP PHP...
    "C:\xampp\php\php.exe" -S 0.0.0.0:8000 router.php
)

pause

