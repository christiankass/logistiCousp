@echo off
rem SIGLS : double-cliquez pour demarrer l'application. / Double-click to start the app.
title SIGLS - demarrage / start
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\windows\sigls.ps1" start
