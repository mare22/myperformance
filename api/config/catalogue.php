<?php

/*
| The shared food catalogue: foods with user_id null, imported from open datasets by
| mp:catalogue-usda and mp:catalogue-off. Nothing
| here is personal; the downloaded files live in `path` (gitignored) and are never committed.
*/

return [

    // Where downloads and the filtered Open Food Facts extract are kept (gitignored).
    'path' => env('MP_CATALOGUE_PATH', storage_path('app/catalogue')),

    // Sent with every download (a generic client name; no contact details).
    'user_agent' => 'MyPerformance-catalogue/1.0 (self-hosted food catalogue import)',

    'usda' => [
        // USDA FoodData Central, public domain (CC0 1.0). Pinned releases: a new release is a
        // deliberate change here (https://fdc.nal.usda.gov/download-datasets). The Foundation Foods
        // CSV of 2026-10-29 shipped without food.csv, so that release is read from its JSON.
        'datasets' => [
            'foundation' => [
                'label' => 'Foundation Foods',
                'version' => '2026-10-29',
                'format' => 'json',
                'url' => 'https://fdc.nal.usda.gov/fdc-datasets/FoodData_Central_foundation_food_json_2026-10-29.zip',
            ],
            'sr_legacy' => [
                'label' => 'SR Legacy',
                'version' => '2018-04',
                'format' => 'csv',
                'url' => 'https://fdc.nal.usda.gov/fdc-datasets/FoodData_Central_sr_legacy_food_csv_2018-04.zip',
            ],
        ],
        // Serbian (and short English) names keyed by FDC id, written for this app; committed.
        'mapping' => database_path('catalogue/usda-sr.json'),
        'licence' => 'CC0-1.0',
        'attribution' => 'USDA FoodData Central',
    ],

    'off' => [
        // Open Food Facts, Open Database License 1.0 (attribution; share-alike on the database).
        // The whole-world CSV export (tab-separated, gzip, ~1.5 GB): streamed and filtered on the
        // fly, never kept; only the filtered rows are written to `path`/off/.
        'url' => 'https://static.openfoodfacts.org/data/en.openfoodfacts.org.products.csv.gz',
        // Products sold in Serbia and the neighbouring markets (countries_tags).
        'countries' => [
            'en:serbia',
            'en:montenegro',
            'en:bosnia-and-herzegovina',
            'en:croatia',
            'en:north-macedonia',
            'en:slovenia',
        ],
        'licence' => 'ODbL-1.0',
        'attribution' => 'Open Food Facts',
    ],

];
