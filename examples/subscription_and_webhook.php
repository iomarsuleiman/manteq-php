<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Manteq\Client;
use Manteq\Webhook;

$client = new Client((string) getenv('MANTEQ_API_KEY'));
$checkout = $client->postCheckouts([
    'mode' => 'subscription',
    'amount' => 19900,
    'currency' => 'EGP',
    'description' => 'Pro monthly plan',
    'recurring' => ['interval' => 'month', 'interval_count' => 1],
]);
echo 'Checkout URL: ' . ($checkout['url'] ?? '') . PHP_EOL;
$valid = Webhook::verify('{"type":"subscription.activated"}', 'msg_1', (string) time(), 'v1,sig', (string) getenv('MANTEQ_WEBHOOK_SECRET'));
echo 'Webhook valid: ' . ($valid ? 'true' : 'false') . PHP_EOL;
