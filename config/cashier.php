<?php

/*
|--------------------------------------------------------------------------
| Cashier (Paddle Billing): the currency
|--------------------------------------------------------------------------
|
| Only the currency is set here. Cashier's own configuration file supplies
| every other setting, and Laravel merges it underneath this one.
|
| The currency is the one the platform charges in, and so the one every
| amount on the platform is in: event fees, game prices, membership plans.
| format_currency() and currency_symbol() read it. It is the euro unless the
| environment says otherwise — it is never chosen by a reader's language.
|
| Publishing Cashier's configuration overwrites this file with a copy whose
| default is the dollar; keep this default.
|
*/

return [
    'currency' => env('CASHIER_CURRENCY', 'EUR'),
];
