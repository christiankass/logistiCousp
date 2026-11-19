<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sigls:idempotency-prune')->dailyAt('02:00');
