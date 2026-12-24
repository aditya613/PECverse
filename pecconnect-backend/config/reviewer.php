<?php

return [

    /*
    |--------------------------------------------------------------------------
    | App Store / Play Store reviewer login
    |--------------------------------------------------------------------------
    |
    | Store reviewers have no @pec.edu.in account, so they sign in with a code
    | that is shared in the store's private review notes. The login is off unless
    | it is enabled AND a code is set. Turn it on for a review, then off again:
    | switching it off also ends every open reviewer session.
    |
    */

    'enabled' => (bool) env('REVIEWER_LOGIN_ENABLED', false),

    'code' => (string) env('REVIEWER_LOGIN_CODE', ''),

    'token_days' => 7,

];
