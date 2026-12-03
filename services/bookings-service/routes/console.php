<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('bookings:expire')->everyThirtySeconds()->withoutOverlapping();
Schedule::command('bookings:dispatch-outbox')->everyFiveSeconds()->withoutOverlapping();
Schedule::command('bookings:purge-processed-messages')->daily()->withoutOverlapping();
