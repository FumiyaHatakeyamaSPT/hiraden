<?php

declare(strict_types=1);
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));
$applicationRoot = dirname(__DIR__).'/inspection-app';
if (file_exists($maintenance = $applicationRoot.'/storage/framework/maintenance.php')) {
    require $maintenance;
}
require $applicationRoot.'/vendor/autoload.php';
(require $applicationRoot.'/bootstrap/app.php')->handleRequest(Request::capture());
