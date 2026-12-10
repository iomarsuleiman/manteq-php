<?php

// Runs the billing contract against a Manteq sandbox. Usage: php tests/billing_contract.php <base-url>

declare(strict_types=1);

foreach (['ApiException', 'Client', 'Billing'] as $class) {
    require __DIR__ . "/../src/{$class}.php";
}

use Manteq\Billing;
use Manteq\Client;

$m = new Client('mq_test_php', $argv[1], maxRetries: 0);
$billing = new Billing($m);
$pay = ['customer_name' => 'Mona', 'buyer_terms_accepted' => true, 'card_number' => '4242424242424242'];
$mona = ['kind' => 'user', 'id' => 'php_user_1', 'email' => 'mona@example.com', 'name' => 'Mona'];
$out = ['before' => $billing->can($mona, 'exports')];
$checkout = $billing->checkout($mona, ['price_id' => 'price_pro']);
$out['paid'] = $m->postCheckoutsByIdPay($checkout['id'], [...$pay, 'customer_email' => 'mona@example.com'])['status'];
$out['after'] = $billing->can($mona, 'exports');
$out['customer'] = $billing->ensureCustomer($mona);
$billing->recordUsage($mona, 'api_calls', 2, 'req_1');
$billing->recordUsage($mona, 'api_calls', 2, 'req_1');
$out['portal'] = $billing->portal($mona)['url'];
$out['renamed'] = $billing->syncProfile([...$mona, 'name' => 'Mona Adel'])['name'];
$out['unknown_org_seat'] = $billing->syncSeat(['kind' => 'organization', 'id' => 'org_none', 'email' => 'o@example.com'], 'php_user_2', 'add');

$acme = ['kind' => 'organization', 'id' => 'php_org_1', 'email' => 'billing@acme.example', 'name' => 'Acme'];
$team = $billing->checkout($acme, ['price_id' => 'price_team', 'quantity' => 1]);
$m->postCheckoutsByIdPay($team['id'], [...$pay, 'customer_email' => $acme['email']]);
$out['team_subscriptions'] = array_map(static fn (array $s) => $s['status'], $billing->subscriptions($acme)['data']);
$out['seat_add'] = $billing->syncSeat($acme, 'Php_User_2', 'add');
$out['seat_repeat'] = $billing->syncSeat($acme, 'php_user_2', 'add');
$out['seat_remove'] = $billing->syncSeat($acme, 'php_user_2', 'remove');
echo json_encode($out, JSON_THROW_ON_ERROR), "\n";
