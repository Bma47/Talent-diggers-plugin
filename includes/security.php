<?php
/**
 * Talent Diggers - Beveiliging
 * HTTPS, headers, cookies (HMAC-signed), nonces, rate limiting, input validatie
 */

if (!defined('ABSPATH')) {
    exit;
}

// ============================================================
// HTTPS ENFORCEMENT
// ============================================================
add_action('template_redirect', function () {
    if (!is_ssl() && !td_is_localhost()) {
        $redirect = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        td_log('HTTPS redirect: ' . $_SERVER['REQUEST_URI'], 'WARNING', ['to' => $redirect]);
        wp_redirect($redirect, 301);
        exit;
    }
});

function td_is_localhost(): bool {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $addr = $_SERVER['SERVER_ADDR'] ?? '';
    return (
        strpos($host, 'localhost') !== false ||
        strpos($host, '127.0.0.1') !== false ||
        $addr === '127.0.0.1' ||
        $addr === '::1'
    );
}

// ============================================================
// SECURITY HEADERS
// ============================================================
add_action('send_headers', function () {
    if (!is_admin()) {
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('X-XSS-Protection: 1; mode=block');
        header('Referrer-Policy: strict-origin-when-cross-origin');

        if (!td_is_localhost()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
});

// ============================================================
// COOKIE BEVEILIGING - HMAC-signed cookies
// ============================================================

/**
 * Genereer HMAC signature voor cookie data
 */
function td_cookie_sign(string $data): string {
    $secret = defined('AUTH_SALT') ? AUTH_SALT : wp_salt('auth');
    return hash_hmac('sha256', $data, $secret);
}

/**
 * Set beveiligde cookie met HMAC signature
 * FIX: Nu met correcte veldnamen (top5, risico, laag) i.p.v. top5Talents
 */
function td_set_user_cookie(array $user_data): void {
    $clean_data = [
        'found'         => (bool)($user_data['found'] ?? false),
        'email'         => sanitize_email($user_data['email'] ?? ''),
        'name'          => sanitize_text_field($user_data['name'] ?? ''),
        'autoid'        => intval($user_data['autoid'] ?? 0),
        'testCompleted' => (bool)($user_data['testCompleted'] ?? false),
        // FIX: Correcte veldnamen voor dashboard compatibiliteit
        'top5'          => $user_data['top5'] ?? [],
        'risico'        => $user_data['risico'] ?? [],
        'laag'          => $user_data['laag'] ?? [],
        'pdfUrl'        => esc_url_raw($user_data['pdfUrl'] ?? ''),
        'ts'            => time(),
    ];

    $json = json_encode($clean_data, JSON_UNESCAPED_UNICODE);
    $signature = td_cookie_sign($json);
    $cookie_value = base64_encode($json) . '.' . $signature;

    $secure = is_ssl();
    $options = [
        'expires'  => time() + TD_COOKIE_EXPIRY,
        'path'     => COOKIEPATH ?: '/',
        'domain'   => COOKIE_DOMAIN ?: '',
        'secure'   => $secure,
        'httponly'  => true,
        'samesite' => 'Lax',
    ];

    if (PHP_VERSION_ID >= 70300) {
        setcookie(TD_COOKIE_NAME, $cookie_value, $options);
    } else {
        setcookie(TD_COOKIE_NAME, $cookie_value, $options['expires'], $options['path'] . '; SameSite=Lax', $options['domain'], $options['secure'], $options['httponly']);
    }

    td_log('Cookie gezet', 'DEBUG', ['email' => $user_data['email'] ?? '?', 'secure' => $secure]);
}

/**
 * Lees en verifieer beveiligde cookie
 */
function td_get_user_from_cookie(): ?array {
    if (empty($_COOKIE[TD_COOKIE_NAME])) {
        return null;
    }

    $cookie = $_COOKIE[TD_COOKIE_NAME];
    $parts = explode('.', $cookie, 2);
    if (count($parts) !== 2) {
        td_clear_user_cookie();
        return null;
    }

    [$encoded_data, $signature] = $parts;

    $json = base64_decode($encoded_data, true);
    if ($json === false) {
        td_clear_user_cookie();
        return null;
    }

    // Verifieer HMAC signature
    $expected_signature = td_cookie_sign($json);
    if (!hash_equals($expected_signature, $signature)) {
        td_log('Cookie HMAC verificatie mislukt - mogelijk tampered cookie', 'WARNING');
        td_clear_user_cookie();
        return null;
    }

    $data = json_decode($json, true);
    if (!is_array($data) || empty($data['email'])) {
        td_clear_user_cookie();
        return null;
    }

    // Check expiratie
    if (isset($data['ts']) && (time() - $data['ts']) > TD_COOKIE_EXPIRY) {
        td_log('Cookie verlopen', 'INFO', ['email' => $data['email'] ?? '?', 'leeftijd_sec' => time() - $data['ts']]);
        td_clear_user_cookie();
        return null;
    }

    return $data;
}

/**
 * Verwijder de user cookie
 */
function td_clear_user_cookie(): void {
    $secure = is_ssl();
    if (PHP_VERSION_ID >= 70300) {
        setcookie(TD_COOKIE_NAME, '', [
            'expires'  => time() - 3600,
            'path'     => COOKIEPATH ?: '/',
            'domain'   => COOKIE_DOMAIN ?: '',
            'secure'   => $secure,
            'httponly'  => true,
            'samesite' => 'Lax',
        ]);
    } else {
        setcookie(TD_COOKIE_NAME, '', time() - 3600, (COOKIEPATH ?: '/') . '; SameSite=Lax', COOKIE_DOMAIN ?: '', $secure, true);
    }
}

// ============================================================
// NONCE (CSRF) HELPERS
// ============================================================

function td_nonce_field(): string {
    return wp_nonce_field(TD_NONCE_ACTION, TD_NONCE_FIELD, true, false);
}

/**
 * @throws TD_ForbiddenException
 */
function td_verify_nonce(): void {
    if (!isset($_POST[TD_NONCE_FIELD]) || !wp_verify_nonce($_POST[TD_NONCE_FIELD], TD_NONCE_ACTION)) {
        td_log('CSRF nonce verificatie mislukt', 'WARNING', ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        throw new TD_ForbiddenException('Beveiligingstoken verlopen. Vernieuw de pagina en probeer opnieuw.');
    }
}

// ============================================================
// INPUT VALIDATIE
// ============================================================

/**
 * @throws TD_ValidationException
 */
function td_validate_email(string $email): string {
    $email = sanitize_email(trim($email));
    if (empty($email) || !is_email($email)) {
        throw new TD_ValidationException('Ongeldig emailadres.');
    }
    if (preg_match('/[\'";\\\\]/', $email)) {
        throw new TD_ValidationException('Ongeldig emailadres.');
    }
    return $email;
}

/**
 * @throws TD_ValidationException
 */
function td_validate_text(string $value, string $fieldName, int $maxLength = 100): string {
    $value = sanitize_text_field(trim($value));
    if (empty($value)) {
        throw new TD_ValidationException("{$fieldName} is verplicht.");
    }
    if (mb_strlen($value) > $maxLength) {
        throw new TD_ValidationException("{$fieldName} mag maximaal {$maxLength} tekens zijn.");
    }
    $value = wp_kses($value, []);
    return $value;
}

// ============================================================
// RATE LIMITING (REST API)
// ============================================================

/**
 * @throws TD_RateLimitException
 */
function td_check_rate_limit(): void {
    // Check of rate limiting constanten gedefinieerd zijn
    if (!defined('TD_RATE_LIMIT_WINDOW') || !defined('TD_RATE_LIMIT_MAX')) {
        return; // Skip rate limiting als niet geconfigureerd
    }

    $ip = td_get_client_ip();
    $transient_key = 'td_rate_' . md5($ip);

    $data = get_transient($transient_key);

    if ($data === false) {
        set_transient($transient_key, ['count' => 1, 'start' => time()], TD_RATE_LIMIT_WINDOW);
        return;
    }

    if ($data['count'] >= TD_RATE_LIMIT_MAX) {
        td_log('Rate limit bereikt', 'WARNING', ['ip' => $ip, 'count' => $data['count']]);
        throw new TD_RateLimitException();
    }

    $data['count']++;
    set_transient($transient_key, $data, TD_RATE_LIMIT_WINDOW);
}

function td_get_client_ip(): string {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        $ip = $ips[0];
    } else {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ?: '0.0.0.0';
}

// ============================================================
// ONE-TIME CHECKOUT URL (JWT-style HMAC + UUID)
// ============================================================

/**
 * Genereer een UUID v4
 */
function td_uuid_v4(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // version 4
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // variant
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * Genereer een one-time checkout URL met JWT-style token
 * Token bevat: UUID (jti), uitgiftetime (iat), verloooptijd (exp), IP hash
 * Gesigned met HMAC-SHA256
 */
function td_generate_checkout_token(): string {
    $secret = defined('AUTH_SALT') ? AUTH_SALT : wp_salt('auth');

    $header = base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));

    $expiry = defined('TD_CHECKOUT_TOKEN_EXPIRY') ? TD_CHECKOUT_TOKEN_EXPIRY : 120;

    $payload = [
        'jti' => td_uuid_v4(),                // unieke token ID
        'iat' => time(),                       // issued at
        'exp' => time() + $expiry,             // expiry (default 2 min)
        'iph' => md5(td_get_client_ip()),      // IP hash (anti-share)
    ];
    $payload_encoded = base64_encode(json_encode($payload));

    $signature = hash_hmac('sha256', $header . '.' . $payload_encoded, $secret);

    return $header . '.' . $payload_encoded . '.' . $signature;
}

/**
 * Verifieer een checkout token
 * Returns: ['valid' => bool, 'error' => string|null, 'payload' => array|null]
 */
function td_verify_checkout_token(string $token): array {
    $secret = defined('AUTH_SALT') ? AUTH_SALT : wp_salt('auth');

    $parts = explode('.', $token, 3);
    if (count($parts) !== 3) {
        return ['valid' => false, 'error' => 'Ongeldig token formaat', 'payload' => null];
    }

    [$header, $payload_encoded, $signature] = $parts;

    // Verifieer signature
    $expected = hash_hmac('sha256', $header . '.' . $payload_encoded, $secret);
    if (!hash_equals($expected, $signature)) {
        td_log('Checkout token signature mismatch', 'WARNING');
        return ['valid' => false, 'error' => 'Token is ongeldig', 'payload' => null];
    }

    // Decode payload
    $payload = json_decode(base64_decode($payload_encoded, true), true);
    if (!is_array($payload) || empty($payload['jti']) || empty($payload['exp'])) {
        return ['valid' => false, 'error' => 'Token data ongeldig', 'payload' => null];
    }

    // Check expiry
    if (time() > $payload['exp']) {
        td_log('Checkout token verlopen', 'INFO', ['jti' => $payload['jti'], 'exp' => $payload['exp']]);
        return ['valid' => false, 'error' => 'Token is verlopen (sessie was 2 minuten geldig)', 'payload' => $payload];
    }

    // Check one-time use via transient
    $used_key = 'td_token_' . md5($payload['jti']);
    if (get_transient($used_key) !== false) {
        td_log('Checkout token al gebruikt', 'WARNING', ['jti' => $payload['jti']]);
        return ['valid' => false, 'error' => 'Token is al gebruikt', 'payload' => $payload];
    }

    $expiry = defined('TD_CHECKOUT_TOKEN_EXPIRY') ? TD_CHECKOUT_TOKEN_EXPIRY : 120;
    // Markeer als gebruikt (bewaar tot na expiry + marge)
    set_transient($used_key, true, $expiry + 60);

    td_log('Checkout token gevalideerd', 'INFO', ['jti' => $payload['jti']]);
    return ['valid' => true, 'error' => null, 'payload' => $payload];
}

/**
 * Bouw de one-time checkout URL (via WordPress redirect endpoint)
 * De echte checkout URL wordt NOOIT aan de gebruiker getoond.
 * Flow: gebruiker klikt -> jouwsite.nl/?td_checkout=TOKEN -> WordPress valideert -> redirect naar checkout
 */
function td_build_checkout_url(): string {
    $baseUrl = get_option('td_checkout_url', '');
    if (empty($baseUrl)) {
        return '';
    }

    $token = td_generate_checkout_token();
    return site_url('/?td_checkout=' . urlencode($token));
}

// ============================================================
// SQL INJECTION - Tabel/kolom naam whitelist
// ============================================================

/**
 * @throws TD_DatabaseException
 */
function td_validate_table_name(string $table): string {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        throw new TD_DatabaseException('Ongeldige tabel naam gedetecteerd.');
    }
    return $table;
}

/**
 * @throws TD_DatabaseException
 */
function td_validate_column_name(string $column): string {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
        throw new TD_DatabaseException('Ongeldige kolom naam gedetecteerd.');
    }
    return $column;
}
