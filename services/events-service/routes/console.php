<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('events:dispatch-outbox')->everyFiveSeconds()->withoutOverlapping();
Schedule::command('events:complete-past')->everyMinute()->withoutOverlapping();
