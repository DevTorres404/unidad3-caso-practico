<?php

use Illuminate\Support\Facades\Schedule;

// REQ-COM-05: Retain processed_messages >= 7 days with scheduled purge.
// REQ-AVL-04: availability-service MUST NOT run a seat expiration timer.
Schedule::command('availability:purge-processed-messages')->daily()->withoutOverlapping();
