<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Globally disable or enable all affiliate links
    |--------------------------------------------------------------------------
    */
    'enabled' => env('AFFILIATE_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Sites configuration.
    |--------------------------------------------------------------------------
    */
    'sites' => [
        'amazon_pl' => [
            'query_params' => ['tag' => env('AFFILIATE_CODE_AMAZON_PL')],
            'domains' => ['amazon.pl'],
        ],
        'amazon' => [
            'query_params' => [
                'tag' => env('AFFILIATE_CODE_AMAZON_US'),
            ],
            'domains' => [
                'amazon.com',
                'amazon.co.uk',
                'amazon.ca',
                'amazon.de',
                'amazon.fr',
                'amazon.it',
                'amazon.es',
                'amazon.com.br',
                'amazon.cn',
                'amazon.in',
                'amazon.co.jp',
                'amazon.com.mx',
                'amazon.nl',
                'amazon.sg',
                'amazon.se',
                'amazon.ae',
                'amazon.sa',
                'amazon.com.tr',
            ],
        ],

        'amazon_au' => [
            'query_params' => [
                'tag' => env('AFFILIATE_CODE_AMAZON_AU'),
            ],
            'domains' => [
                'amazon.com.au',
            ],
        ],

        'ebay' => [
            'query_params' => [
                'mkrid' => env('AFFILIATE_CODE_EBAY_MKRID'),
                'mkcid' => env('AFFILIATE_CODE_EBAY_MKCID'),
                'campid' => env('AFFILIATE_CODE_EBAY_CAMPID'),
                'siteid' => env('AFFILIATE_CODE_EBAY_SITEID'),
                'toolid' => env('AFFILIATE_CODE_EBAY_TOOLID'),
                'mkevt' => env('AFFILIATE_CODE_EBAY_MKEVT'),
            ],
            'domains' => [
                'ebay.com',
                'ebay.co.uk',
                'ebay.com.au',
                'ebay.at',
                'ebay.be',
                'ebay.ca',
                'ebay.fr',
                'ebay.de',
                'ebay.ie',
                'ebay.it',
                'ebay.nl',
                'ebay.es',
                'ebay.ch',
                'ebay.com.hk',
                'ebay.in',
                'ebay.com.my',
                'ebay.ph',
                'ebay.pl',
                'ebay.com.sg',
                'ebay.se',
                'ebay.com.tw',
                'ebay.vn',
            ],
        ],
    ],
];
