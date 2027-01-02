<?php

use Tamedevelopers\Support\WebScraper;

require_once __DIR__ . '/../vendor/autoload.php';

// put your 10 URLs here
$urls = [
    'aliexpress' => 'https://www.aliexpress.com/item/1005008737860974.html',
    'jumia'      => 'https://www.jumia.com.ng/20000-mah-utra-slim-portable-power-bank-ace-elec-mpg11495891.html',
    'ebay'       => 'https://www.ebay.com/itm/365749807558',
];

set_time_limit(0);

// no setEngine('dom'), so Chrome is used when the direct request is not enough
$results = WebScraper::many($urls, fn($s) => $s->saveHtml(__DIR__ . '/scrape-html'));

header('Content-Type: text/plain; charset=utf-8');

foreach ($results as $key => $scraper) {
    echo "=== {$key} ===\n";
    print_r($scraper->getData()->toArray());
}