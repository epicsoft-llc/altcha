<?php

declare(strict_types=1);

// Every request to the document root ends up here (see .htaccess): the routes of the service and the widget files.
require dirname(__DIR__) . '/bootstrap.php';

AltchaService\App::run(AltchaService\Config::locate(dirname(__DIR__)));
