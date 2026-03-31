<?php
/**
 * Talent Diggers - Configuratie
 * Constanten en plugin-brede instellingen
 */

if (!defined('ABSPATH')) {
    exit;
}

// Plugin versie
define('TD_VERSION', '4.2');

// Modal Survey Data Source
// false = directe database query (AANBEVOLEN - geen OAuth nodig)
// true = via Modal Survey REST API (vereist OAuth 2.0 authenticatie)
define('TD_USE_MODAL_SURVEY_API', false);  // false = database, true = API

// Modal Survey API settings (alleen nodig als TD_USE_MODAL_SURVEY_API = true)
define('TD_MODAL_SURVEY_API_BASE', '/wp-json/modalsurvey/v1');
define('TD_OAUTH_CLIENT_ID', '');
define('TD_OAUTH_CLIENT_SECRET', '');
define('TD_OAUTH_TOKEN_URL', '/oauth/token');

// Beveiliging
define('TD_NONCE_ACTION', 'td_dashboard_action');
define('TD_NONCE_FIELD', 'td_security_nonce');
define('TD_COOKIE_NAME', 'td_user_data');
define('TD_COOKIE_EXPIRY', 30 * 24 * 60 * 60); // 30 dagen

// API Key voor externe website authenticatie
// Genereer een veilige key met: bin2hex(random_bytes(32))
// Vul dezelfde key in bij de externe website config.php

define ('WORDPRESS_API_KEY' , 'td_0FQcZcT25eNxBJzO6myswmqlkjXmYJye');
define('TD_API_KEY', 'td_0FQcZcT25eNxBJzO6myswmqlkjXmYJye');
// Rate limiting (REST API) - NU ACTIEF
define('TD_RATE_LIMIT_WINDOW', 60);  // seconden
define('TD_RATE_LIMIT_MAX', 20);     // max requests per window

// Checkout token expiry (voor one-time URLs)
define('TD_CHECKOUT_TOKEN_EXPIRY', 120); // 2 minuten

// Plugin paden
define('TD_PLUGIN_DIR', plugin_dir_path(dirname(__FILE__)));
define('TD_PLUGIN_URL', plugin_dir_url(dirname(__FILE__)));

// Logging
define('TD_LOG_DIR', TD_PLUGIN_DIR . 'logs');
define('TD_LOG_FILE', TD_LOG_DIR . '/error.log');
define('TD_LOG_MAX_SIZE', 2 * 1024 * 1024); // 2MB max, daarna roteren
define('TD_LOG_TAIL_LINES', 100); // standaard aantal regels voor live log

define('TD_PLUGANDPAY_PRODUCT_BASIS', '360439');
define('TD_PLUGANDPAY_PRODUCT_LUXE', '364812');
define('TD_PLUGANDPAY_PRODUCT_UPGRADE', '364813');










