<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('campaigns:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('templates:refresh --pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('templates:refresh')->hourlyAt(17)->withoutOverlapping();
Schedule::command('whatsapp:refresh-numbers')->hourlyAt(37)->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('automations:run')->everyMinute()->withoutOverlapping();
Schedule::command('subscriptions:sync --waiting')->everyMinute()->withoutOverlapping();
Schedule::command('subscriptions:sync')->hourly()->withoutOverlapping();
Schedule::command('resellers:renew')->hourly()->withoutOverlapping();
