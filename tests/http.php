<?php

use Tamedevelopers\Support\Exchange;
use Tamedevelopers\Support\GeoLocation;
use Tamedevelopers\Support\Process\Http;

require_once __DIR__ . '/../vendor/autoload.php';


$response = Http::timeout(4)->get('https://maps.googleapis.com/maps/api/geocode/json', [
    'address' => 'asoro benin city',
    'key'     => '',
]);

$geocoder = new GeoLocation();

$geocoder->setCacheTTL(TameTime()->addDays(10)->timestamp);


dd(
    // $response->json(),
    $geocoder->geocode('葵涌六號貨櫃碼頭 Kwai Chung Container Terminal VI'),
);