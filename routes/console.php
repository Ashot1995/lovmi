<?php

use Illuminate\Support\Facades\Schedule;

// The daily like limit does not depend on any of these: it is computed from the clock at request time.
Schedule::command('lovmi:maintain suspensions')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('lovmi:maintain notifications')->everyTenMinutes()->withoutOverlapping();
Schedule::command('lovmi:maintain payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('lovmi:maintain reconcile')->dailyAt('04:10')->withoutOverlapping();
Schedule::command('lovmi:maintain prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('lovmi:maintain reminders')->dailyAt('15:00')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->daily();
