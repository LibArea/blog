<?php

declare(strict_types=1);

return [
    'payment.order_title' => 'Order #{id}',
    'payment.status_paid' => 'Payment received, access is open.',
    'payment.status_pending' => 'Waiting for payment confirmation.',
    'payment.pending_hint' => 'If you have already paid, refresh this page in a few seconds.',
    'payment.refresh' => 'Check payment',
    'payment.open_post' => 'Open the post',
    'payment.back_to_post' => 'Back to the post',
    'payment.status_refunded' => 'The payment has been refunded.',
    'payment.status_cancelled' => 'The order has been cancelled.',
    'payment.error_auth_required' => 'Sign in to get access.',
    'payment.error_post_not_found' => 'The post was not found or is not available for purchase.',
    'payment.error_not_paid' => 'This post is not for sale.',
    'payment.error_amount_invalid' => 'Invalid payment amount.',
    'payment.error_already_available' => 'You already have access to this post.',
    'payment.error_already_purchased' => 'You have already purchased this post.',
    'payment.error_gateway_unavailable' => 'Online payments are temporarily unavailable.',
    'payment.error_gateway_failed' => 'Could not create a payment. Please try again later.',
    'payment.error_rate_limited' => 'Too many attempts. Please try again later.',
    'payment.error_csrf' => 'The session has expired. Refresh the page and try again.',
    'payment.error_invalid_provider' => 'The payment gateway is configured incorrectly.',
    'payment.error_invalid_payment_id' => 'The gateway returned an invalid payment ID.',
    'payment.error_order_not_found' => 'The order was not found.',
    'payment.error_order_not_pending' => 'The order is no longer awaiting payment.',
    'payment.error_duplicate_payment' => 'This payment is already registered.',
    'payment.error_generic' => 'Could not start the payment. Please try again later.',
];
