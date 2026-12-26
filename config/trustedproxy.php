<?php

return [

    /*
    | Proxies whose X-Forwarded-For/-Proto headers are believed: a comma-separated
    | list of IPs/CIDRs, or "*" for whichever address connects to nginx. Use "*"
    | only where the container cannot be reached directly (for example on Koyeb).
    | Otherwise clients could fake their IP address and avoid the rate limits.
    |
    | With "*", the client IP is the last X-Forwarded-For entry, which is the only
    | one Koyeb certifies: https://www.koyeb.com/docs/reference/edge-network
    |
    | The default is an empty list rather than null, because null makes Laravel
    | trust any request that claims a Laravel Cloud, Forge or Vapor host name.
    */
    'proxies' => env('TRUSTED_PROXIES') ?: [],

];
