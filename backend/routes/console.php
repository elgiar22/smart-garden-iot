<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('garden:check-offline')->everyMinute();
