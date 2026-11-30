<?php

use Codemonster\Cms\Modules\Setup\Controllers\SetupController;

router()->get('/setup', [SetupController::class, 'index']);
router()->post('/setup/authorize', [SetupController::class, 'authorize']);
router()->get('/setup/status', [SetupController::class, 'status']);
router()->get('/setup/requirements', [SetupController::class, 'requirements']);
router()->post('/setup/database', [SetupController::class, 'database']);
router()->post('/setup', [SetupController::class, 'install']);
router()->post('/setup/continue', [SetupController::class, 'advance']);
