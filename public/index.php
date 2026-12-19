<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new SpamDam\Web\App(SpamDam\Config::load()))->run();
