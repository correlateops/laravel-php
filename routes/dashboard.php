<?php

declare(strict_types=1);

use CorrelateOps\LaravelPhp\Dashboard\DashboardRoutes;

DashboardRoutes::register(app('router'), config('correlateops.dashboard_path'));
