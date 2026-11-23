@echo off
rem SIGLS : double-cliquez pour arreter l'application (donnees conservees). / Double-click to stop the app (data kept).
title SIGLS - arret / stop
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\windows\sigls.ps1" stop
