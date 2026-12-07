<?php

return [

    /*
    | Addresses of TLS-terminating proxies, comma-separated, or "*".
    | Read on each request by Illuminate\Http\Middleware\TrustProxies.
    | Do not read TRUSTED_PROXIES from bootstrap/app.php: env() there runs
    | before the environment file is loaded.
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
