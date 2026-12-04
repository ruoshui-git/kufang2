<?php

use Illuminate\Http\Request;

if (PHP_SAPI === 'cli-server') {
    // PHP's dev server can report the existing asset as SCRIPT_NAME.
    // Symfony should always derive routing from this front controller.
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = __FILE__;
}

require __DIR__.'/../vendor/autoload.php';

(require __DIR__.'/../bootstrap/app.php')->handleRequest(Request::capture());
