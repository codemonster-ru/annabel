<?php

use Codemonster\Cms\Modules\AdminPages\Controllers\PageManagementController;
use Codemonster\Scheduler\Schedule;

/** @var Schedule $schedule */
$schedule->call(static function (): void {
    app(PageManagementController::class)->publishDue();
}, 'Publish due Page drafts')->everyMinute()->withoutOverlapping(expiresAfterMinutes: 5);
