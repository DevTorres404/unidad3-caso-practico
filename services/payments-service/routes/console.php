<?php
use Illuminate\Support\Facades\Schedule;
Schedule::command('payments:dispatch-outbox')->everyFiveSeconds()->withoutOverlapping();
