<?php

use Tamedevelopers\Support\GeoIP;

require __DIR__ . '/../vendor/autoload.php';



dd(
    GeoIP::getIPData('105.127.15.233'),
    'sss'
);