<?php

return [

    /*
    | Minutes an unpaid eSewa/Khalti order may hold stock before
    | "orders:release-unpaid" cancels it and returns the items to stock.
    */
    'unpaid_order_timeout' => (int) env('UNPAID_ORDER_TIMEOUT_MINUTES', 30),

];
