<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('signage:prune-heartbeats')->daily();
