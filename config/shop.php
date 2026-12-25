<?php

return [

    /*
    | Shipping, in rupees. Orders whose subtotal reaches the threshold ship free.
    */
    'shipping_fee' => 150,
    'free_shipping_threshold' => 2000,

    /*
    | Minutes an unpaid eSewa/Khalti order may hold stock before
    | "orders:release-unpaid" cancels it and returns the items to stock.
    */
    'unpaid_order_timeout' => (int) env('UNPAID_ORDER_TIMEOUT_MINUTES', 30),

];
