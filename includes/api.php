<?php
/**
 * Talent Diggers - REST API
 * Endpoints voor externe website communicatie
 */

if (!defined('ABSPATH')) {
    exit;
}

// ============================================================
// REGISTER REST ROUTES
// ============================================================

add_action('rest_api_init', function () {

    // Test endpoint
    register_rest_route('talent-diggers/v1', '/test', [
        'methods'             => ['GET', 'POST'],
        'callback'            => function() {
            return new WP_REST_Response([
                'success' => true,
                'message' => 'Talent Diggers API werkt!',
                'version' => '4.0',
                'time'    => current_time('mysql'),
            ], 200);
        },
        'permission_callback' => '__return_true',
    ]);

    // Login endpoint
    register_rest_route('talent-diggers/v1', '/login', [
        'methods'             => 'POST',
        'callback'            => 'td_api_login',
        'permission_callback' => 'td_api_public_permission',
        'args' => [
            'email' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_email',
                'validate_callback' => function($value) {
                    return is_email($value);
                }
            ],
        ],
    ]);

    // Register endpoint
    register_rest_route('talent-diggers/v1', '/register', [
        'methods'             => 'POST',
        'callback'            => 'td_api_register',
        'permission_callback' => 'td_api_public_permission',
        'args' => [
            'email' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_email',
                'validate_callback' => function($value) {
                    return is_email($value);
                }
            ],
            'firstName' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'lastName' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'productType' => [
                'required'          => false,
                'type'              => 'string',
                'default'           => 'basis',
                'enum'              => ['basis', 'luxe', 'upgrade'],
            ],
        ],
    ]);

    // Results endpoint
    register_rest_route('talent-diggers/v1', '/results', [
        'methods'             => 'POST',
        'callback'            => 'td_api_get_results',
        'permission_callback' => 'td_api_public_permission',
        'args' => [
            'email' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_email',
                'validate_callback' => function($value) {
                    return is_email($value);
                }
            ],
        ],
    ]);

    // Refresh endpoint
    register_rest_route('talent-diggers/v1', '/refresh', [
        'methods'             => 'POST',
        'callback'            => 'td_api_refresh',
        'permission_callback' => 'td_api_public_permission',
        'args' => [
            'email' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_email',
                'validate_callback' => function($value) {
                    return is_email($value);
                }
            ],
        ],
    ]);

    // Legacy talents endpoint
    register_rest_route('talent-diggers/v1', '/talents', [
        'methods'             => 'POST',
        'callback'            => 'td_api_get_talents',
        'permission_callback' => 'td_api_check_permission',
        'args' => [
            'email' => [
                'required'          => true,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_email',
                'validate_callback' => function($value) {
                    return is_email($value);
                }
            ],
        ],
    ]);
});

// ============================================================
// PERMISSION CALLBACKS
// ============================================================

function td_api_public_permission(WP_REST_Request $request) {
    try {
        if (function_exists('td_check_rate_limit')) {
            td_check_rate_limit();
        }

        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-TD-API-Key, Authorization');

        $api_key = '';
        if (defined('TD_API_KEY') && !empty(TD_API_KEY)) {
            $api_key = TD_API_KEY;
        } elseif (defined('TD_EXTERNAL_API_KEY') && !empty(TD_EXTERNAL_API_KEY)) {
            $api_key = TD_EXTERNAL_API_KEY;
        }

        if (!empty($api_key)) {
            $provided_key = $request->get_header('X-TD-API-Key');

            if (empty($provided_key)) {
                $auth_header = $request->get_header('Authorization');
                if (!empty($auth_header) && strpos($auth_header, 'Bearer ') === 0) {
                    $provided_key = substr($auth_header, 7);
                }
            }

            if (empty($provided_key)) {
                if (function_exists('td_log')) {
                    td_log('API request zonder API key', 'WARNING', ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
                }
                return new WP_Error('missing_api_key', 'API key is verplicht.', ['status' => 401]);
            }

            if (!hash_equals($api_key, $provided_key)) {
                if (function_exists('td_log')) {
                    td_log('API request met ongeldige API key', 'WARNING', ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
                }
                return new WP_Error('invalid_api_key', 'Ongeldige API key.', ['status' => 401]);
            }
        }

        return true;
    } catch (TD_Exception $e) {
        return new WP_Error($e->getErrorType(), $e->getMessage(), ['status' => $e->getHttpCode()]);
    }
}

function td_api_check_permission(WP_REST_Request $request) {
    try {
        if (function_exists('td_check_rate_limit')) {
            td_check_rate_limit();
        }

        $contentType = $request->get_content_type();
        if (!empty($contentType) && isset($contentType['value']) && $contentType['value'] !== 'application/json') {
            throw new TD_ValidationException('Content-Type moet application/json zijn.');
        }

        $api_key = defined('TD_API_SECRET') ? TD_API_SECRET : get_option('td_api_secret', '');
        if (!empty($api_key)) {
            $provided_key = $request->get_header('X-TD-API-Key');
            if (empty($provided_key) || !hash_equals($api_key, $provided_key)) {
                throw new TD_AuthException('Ongeldige API key.');
            }
        }

        return true;
    } catch (TD_Exception $e) {
        return new WP_Error($e->getErrorType(), $e->getMessage(), ['status' => $e->getHttpCode()]);
    }
}

// ============================================================
// API CALLBACKS
// ============================================================

function td_api_login(WP_REST_Request $request) {
    try {
        $email = sanitize_email($request->get_param('email'));

        if (empty($email) || !is_email($email)) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Ongeldig emailadres opgegeven.'
            ], 400);
        }

        td_log('API Login poging', 'INFO', ['email' => $email]);

        $results = td_dashboard_get_user_talents($email);

        if (!$results['found']) {
            if (function_exists('td_dashboard_check_plugandpay_email')) {
                $plugandpay = td_dashboard_check_plugandpay_email($email);
                if ($plugandpay['exists']) {
                    return new WP_REST_Response([
                        'success'       => true,
                        'found'         => true,
                        'email'         => $email,
                        'name'          => trim($plugandpay['firstName'] . ' ' . $plugandpay['lastName']),
                        'testCompleted' => false,
                        'message'       => 'Account gevonden. Je moet eerst de talententest maken.'
                    ], 200);
                }
            }

            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Geen Test gevonden met dit emailadres. Maak eerst een account aan.'
            ], 404);
        }

        td_log('API Login succesvol', 'INFO', ['email' => $email]);

        return new WP_REST_Response([
            'success'       => true,
            'found'         => true,
            'email'         => $results['email'],
            'name'          => $results['name'],
            'testCompleted' => $results['testCompleted'] ?? false,
            'top5'          => $results['top5'] ?? [],
            'risico'        => $results['risico'] ?? [],
            'laag'          => $results['laag'] ?? [],
            'pdfUrl'        => $results['pdfUrl'] ?? '',
        ], 200);

    } catch (Exception $e) {
        td_log('API Login fout: ' . $e->getMessage(), 'ERROR');
        return new WP_REST_Response([
            'success' => false,
            'error'   => 'Er is een fout opgetreden. Probeer het later opnieuw.'
        ], 500);
    }
}

/**
 * Register API - GECORRIGEERD
 * Nu wordt $productType (bijv. 'luxe') doorgegeven in plaats van $productId
 */
function td_api_register(WP_REST_Request $request) {
    try {
        $email       = sanitize_email($request->get_param('email'));
        $firstName   = sanitize_text_field($request->get_param('firstName'));
        $lastName    = sanitize_text_field($request->get_param('lastName'));
        $productType = sanitize_text_field($request->get_param('productType') ?? 'basis');

        // Valideer product type
        $validTypes = ['basis', 'luxe', 'upgrade'];
        if (!in_array($productType, $validTypes)) {
            $productType = 'basis';
        }

        if (empty($email) || !is_email($email)) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Ongeldig emailadres opgegeven.'
            ], 400);
        }

        if (empty($firstName) || empty($lastName)) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Voornaam en achternaam zijn verplicht.'
            ], 400);
        }

        td_log('API Register/Koop poging', 'INFO', [
            'email'       => $email,
            'productType' => $productType
        ]);

        if (!function_exists('td_dashboard_create_plugandpay_account')) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Registratie service niet beschikbaar.'
            ], 503);
        }

        // GECORRIGEERD: Stuur $productType (bijv. 'luxe') in plaats van $productId
        $result = td_dashboard_create_plugandpay_account($firstName, $lastName, $email, $productType);

        td_log('API Register/Koop succesvol', 'INFO', [
            'email'       => $email,
            'productType' => $productType
        ]);

        $productNames = [
            'basis'   => 'Basis',
            'luxe'    => 'Luxe',
            'upgrade' => 'Upgrade',
        ];

        return new WP_REST_Response([
            'success'     => true,
            'message'     => 'Pakket "' . $productNames[$productType] . '" succesvol gekocht! Je ontvangt een email met instructies.',
            'email'       => $email,
            'name'        => trim($firstName . ' ' . $lastName),
            'productType' => $productType,
            'productName' => $productNames[$productType],
        ], 201);

    } catch (TD_Exception $e) {
        td_log('API Register TD fout: ' . $e->getMessage(), 'ERROR');
        return new WP_REST_Response([
            'success' => false,
            'error'   => $e->getMessage()
        ], $e->getHttpCode());
    } catch (Exception $e) {
        td_log('API Register fout: ' . $e->getMessage(), 'ERROR');
        return new WP_REST_Response([
            'success' => false,
            'error'   => 'Er is een fout opgetreden bij het kopen van het pakket.'
        ], 500);
    }
}

function td_api_get_results(WP_REST_Request $request) {
    try {
        $email = sanitize_email($request->get_param('email'));

        if (empty($email) || !is_email($email)) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Ongeldig emailadres opgegeven.'
            ], 400);
        }

        $results = td_dashboard_get_user_talents($email);

        if (!$results['found']) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Geen resultaten gevonden.'
            ], 404);
        }

        return new WP_REST_Response([
            'success'       => true,
            'found'         => true,
            'email'         => $results['email'],
            'name'          => $results['name'],
            'testCompleted' => $results['testCompleted'] ?? false,
            'top5'          => $results['top5'] ?? [],
            'risico'        => $results['risico'] ?? [],
            'laag'          => $results['laag'] ?? [],
            'pdfUrl'        => $results['pdfUrl'] ?? '',
        ], 200);

    } catch (Exception $e) {
        return new WP_REST_Response([
            'success' => false,
            'error'   => 'Er is een fout opgetreden.'
        ], 500);
    }
}

function td_api_refresh(WP_REST_Request $request) {
    try {
        $email = sanitize_email($request->get_param('email'));

        if (empty($email) || !is_email($email)) {
            return new WP_REST_Response([
                'success' => false,
                'error'   => 'Ongeldig emailadres opgegeven.'
            ], 400);
        }

        td_log('API Refresh aangevraagd', 'INFO', ['email' => $email]);

        wp_cache_delete('td_talents_' . md5($email), 'talent_diggers');

        $results = td_dashboard_get_user_talents($email);

        if (!$results['found']) {
            return new WP_REST_Response([
                'success'       => true,
                'found'         => false,
                'testCompleted' => false,
                'message'       => 'Account gevonden maar test nog niet voltooid.'
            ], 200);
        }

        return new WP_REST_Response([
            'success'       => true,
            'found'         => true,
            'email'         => $results['email'],
            'name'          => $results['name'],
            'testCompleted' => $results['testCompleted'] ?? false,
            'top5'          => $results['top5'] ?? [],
            'risico'        => $results['risico'] ?? [],
            'laag'          => $results['laag'] ?? [],
            'pdfUrl'        => $results['pdfUrl'] ?? '',
            'refreshedAt'   => current_time('mysql'),
        ], 200);

    } catch (Exception $e) {
        return new WP_REST_Response([
            'success' => false,
            'error'   => 'Er is een fout opgetreden bij het vernieuwen.'
        ], 500);
    }
}

function td_api_get_talents(WP_REST_Request $request) {
    try {
        $email = td_validate_email($request->get_param('email') ?? '');

        $result = td_dashboard_get_user_talents($email);

        if (!$request->get_header('X-TD-Debug')) {
            unset($result['_debug']);
        }

        if (!$result['found']) {
            return new WP_Error('not_found', $result['message'] ?? 'Geen account gevonden', ['status' => 404]);
        }

        return rest_ensure_response($result);

    } catch (TD_Exception $e) {
        return new WP_Error($e->getErrorType(), $e->getMessage(), ['status' => $e->getHttpCode()]);
    } catch (Exception $e) {
        return new WP_Error('server_error', 'Interne serverfout.', ['status' => 500]);
    }
}

// ============================================================
// CORS SUPPORT
// ============================================================

add_action('rest_api_init', function() {
    remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');
    add_filter('rest_pre_serve_request', function($value) {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-TD-API-Key, Authorization');
        header('Access-Control-Allow-Credentials: true');
        return $value;
    });
}, 15);

add_action('init', function() {
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-TD-API-Key, Authorization');
        header('Access-Control-Max-Age: 86400');
        exit(0);
    }
});