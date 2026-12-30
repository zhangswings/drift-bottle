<?php

$srcDir = dirname(dirname(__FILE__)) . '/src';
require_once $srcDir . '/Config.php';
require_once $srcDir . '/Database.php';
require_once $srcDir . '/BinStore.php';
require_once $srcDir . '/DedupWindow.php';
require_once $srcDir . '/DedupStore.php';
require_once $srcDir . '/Sampler.php';
require_once $srcDir . '/App.php';

$config = Config::fromEnv();
$app = new App($config);
$app->dispatch();
