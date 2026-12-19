<?php
declare(strict_types=1);

// Front controller for the web UI. Apache rewrites every request that isn't a
// real file under public/ to this script (see deploy/apache/spamdam.conf), and
// App::run() routes it, sends the response and handles errors.

require dirname(__DIR__) . '/vendor/autoload.php';

(new SpamDam\Web\App(SpamDam\Config::load()))->run();
