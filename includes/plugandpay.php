<?php
/**
 * Talent Diggers - Plug&Pay Integratie
 */

if (!defined('ABSPATH')) {
    exit;
}

function td_map_product_type_to_id(string $productType): int {
    $map = [
        'basis'   => 360439, // basis talent test
        'luxe'    => 364812, // luxe talent test
        'upgrade' => 364813, // TT basis en luxe talent test
    ];

    if (!isset($map[$productType])) {
        throw new Exception('Ongeldig product type: ' . $productType);
    }

    return $map[$productType];
}

function td_dashboard_create_plugandpay_account(string $firstName, string $lastName, string $email, string $productType = 'basis'): array {
    $apiKey = defined('TD_PLUGANDPAY_API_KEY') ? TD_PLUGANDPAY_API_KEY : get_option('td_plugandpay_api_key', '');

    // Map product type naar ID
    $productId = td_map_product_type_to_id($productType);

    if (empty($apiKey)) {
        td_log('Plug&Pay API key ontbreekt', 'ERROR');
        throw new TD_ExternalApiException('Plug&Pay API key is niet geconfigureerd.', 503);
    }

    td_log('Plug&Pay account aanmaken gestart', 'INFO', [
        'email'        => $email,
        'name'         => $firstName . ' ' . $lastName,
        'product_type' => $productType,
        'product_id'   => $productId
    ]);

    $data = [
        'billing' => [
            'contact' => [
                'firstname' => $firstName,
                'lastname'  => $lastName,
                'email'     => $email,
            ],
            'address' => [
                'country' => 'NL',
            ],
        ],
        'items' => [
            [
                'product_id' => $productId,
                'quantity'   => 1,
            ],
        ],
        'payment' => [
            'type'   => 'manual',
            'status' => 'paid',
        ],
        'payment_status' => 'paid',
        'is_paid'        => true,
        'mode'           => 'test',
        'invoice_status' => 'final',
    ];

    $response = wp_remote_post('https://api.plugandpay.nl/v2/orders', [
        'headers' => [
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
            'Accept'        => 'application/json',
        ],
        'body'      => json_encode($data),
        'timeout'   => 30,
        'sslverify' => true,
    ]);

    if (is_wp_error($response)) {
        td_log('Plug&Pay API niet bereikbaar: ' . $response->get_error_message(), 'ERROR', ['email' => $email]);
        throw new TD_ExternalApiException('Kan Plug&Pay niet bereiken: ' . $response->get_error_message(), 502);
    }

    $httpCode = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);

    td_log('Plug&Pay API response', 'DEBUG', ['http_code' => $httpCode, 'email' => $email]);

    if ($httpCode >= 200 && $httpCode < 300) {
        $orderId = $body['data']['id'] ?? $body['id'] ?? 'unknown';
        td_log('Plug&Pay account aangemaakt', 'INFO', ['email' => $email, 'order_id' => $orderId]);
        return [
            'success' => true,
            'message' => 'Account succesvol aangemaakt! Je kunt nu inloggen en de talententest maken.',
            'orderId' => $orderId,
        ];
    }

    $errorMsg = $body['message'] ?? $body['error'] ?? 'Fout bij aanmaken account (HTTP ' . intval($httpCode) . ')';
    td_log('Plug&Pay API fout', 'ERROR', ['http_code' => $httpCode, 'email' => $email, 'error' => $errorMsg]);
    throw new TD_ExternalApiException($errorMsg, intval($httpCode));
}

function td_dashboard_check_plugandpay_email(string $email): array {
    $apiKey = defined('TD_PLUGANDPAY_API_KEY') ? TD_PLUGANDPAY_API_KEY : get_option('td_plugandpay_api_key', '');

    if (empty($apiKey)) {
        td_log('Plug&Pay API key ontbreekt bij check', 'WARNING');
        return ['exists' => false];
    }

    $url = 'https://api.plugandpay.nl/v2/portal/customer/' . urlencode($email);

    try {
        $response = wp_remote_get($url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiKey,
                'Accept'        => 'application/json',
            ],
            'timeout'   => 15,
            'sslverify' => true, // check of ssl
        ]);

        if (is_wp_error($response)) {
            return ['exists' => false];
        }

        $httpCode = wp_remote_retrieve_response_code($response);

        if ($httpCode === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $customer = $body['data'] ?? $body;

            return [
                'exists'    => true,
                'firstName' => sanitize_text_field($customer['firstname'] ?? ''),
                'lastName'  => sanitize_text_field($customer['lastname'] ?? ''),
                'id'        => $customer['id'] ?? null,
            ];
        }

        return ['exists' => false];

    } catch (Exception $e) {
        td_log('Plug&Pay Customer Check Exception: ' . $e->getMessage(), 'ERROR');
        return ['exists' => false];
    }
}