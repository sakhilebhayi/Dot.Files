<?php

/*
 * Dot Connect on Dot.Files (R-81). The package (packages/dot-connect) carries every default; this file only names
 * this platform and reuses the secret Dot.Files already shares with InfoDot, so switching Connect on needs one
 * setting on the host: DOTCONNECT_ENABLED=true. With it false (the default) nothing here does anything.
 */

return [

    'platform' => env('DOTCONNECT_PLATFORM', 'files'),

    'secret' => env('DOTCONNECT_SECRET', env('INFODOT_SERVICE_SECRET')),

];
