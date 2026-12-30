<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Autoload.php';

use DriftBottle\Config\Config;
use DriftBottle\Http\App;

$app = new App(Config::fromEnv());
$app->dispatch();
