<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sigls:idempotency-prune')->dailyAt('02:00');
Schedule::command('sigls:reservations-expire')->hourly();
Schedule::command('sigls:maintenance-due')->dailyAt('05:30');
Schedule::command('sigls:accounts-suspend-inactive')->dailyAt('01:30');
Schedule::command('sigls:it-expiry-alerts')->dailyAt('06:00');
