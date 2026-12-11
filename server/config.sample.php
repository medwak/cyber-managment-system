<?php
// Copy to config.php and fill in. Keep config.php out of git.
return [
    'db' => ['dsn' => 'pgsql:host=127.0.0.1;dbname=cybercafe', 'user' => 'cybercafe', 'password' => 'CHANGE_ME'],
    'shop_name' => 'My Cyber Cafe',
    'mikrotik' => [
        'enabled'  => false,                       // turn on after running router/setup.rsc
        'url'      => 'https://10.0.10.1/rest',
        'user'     => 'cyberapi',
        'password' => 'CHANGE_ME',
        'ca_file'  => '/etc/cybercafe/router.crt', // the router's exported certificate
        'wol_interface' => 'ether3',               // router port facing the client PCs
    ],
    'mpesa' => [
        'enabled'   => false,
        'base_url'  => 'https://sandbox.safaricom.co.ke', // live: https://api.safaricom.co.ke
        'key'       => '',
        'secret'    => '',
        'shortcode' => '174379',                   // paybill, or the store number for a till
        'passkey'   => '',
        'type'      => 'CustomerPayBillOnline',    // till: CustomerBuyGoodsOnline
        'party_b'   => '174379',                   // paybill number, or the till number
        'callback_url' => 'https://your-public-host/api/mpesa/callback/LONG_RANDOM_SECRET',
        'callback_secret' => 'LONG_RANDOM_SECRET',
    ],
];
