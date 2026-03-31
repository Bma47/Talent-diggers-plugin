<?php
/**
 * Talent Diggers - Logging Systeem
 * Eigen error log met niveaus, rotatie, en live tail via AJAX
 *
 * Gebruik:
 *   td_log('Dit is een info bericht');
 *   td_log('Iets ging fout', 'ERROR', ['email' => 'test@test.nl', 'code' => 500]);
 *   td_log('SQL query', 'DEBUG', ['query' => $sql]);
 *
 * Log niveaus: DEBUG, INFO, WARNING, ERROR, CRITICAL
 */

if (!defined('ABSPATH')) {
    exit;
}
date_default_timezone_set('Europe/Amsterdam');

// ============================================================
// LOG SCHRIJVEN
// ============================================================

/**
 * Schrijf een bericht naar het plugin logbestand
 *
 * @param string $message  Het logbericht
 * @param string $level    Log niveau: DEBUG|INFO|WARNING|ERROR|CRITICAL
 * @param array  $context  Extra context data (wordt als JSON toegevoegd)
 */
function td_log(string $message, string $level = 'INFO', array $context = []): void {
    // Zorg dat de log directory bestaat
    if (!file_exists(TD_LOG_DIR)) {
        wp_mkdir_p(TD_LOG_DIR);
        // Beveilig de logs map
        file_put_contents(TD_LOG_DIR . '/.htaccess', "Order deny,allow\nDeny from all\n");
        file_put_contents(TD_LOG_DIR . '/index.php', '<?php // Silence is golden.');
    }

    // Roteer als bestand te groot is
    if (file_exists(TD_LOG_FILE) && filesize(TD_LOG_FILE) > TD_LOG_MAX_SIZE) {
        $backup = TD_LOG_DIR . '/error-' . date('Y-m-d-His') . '.log';
        rename(TD_LOG_FILE, $backup);

        // Verwijder oude backups (bewaar max 5)
        $backups = glob(TD_LOG_DIR . '/error-*.log');
        if ($backups && count($backups) > 5) {
            usort($backups, function ($a, $b) { return filemtime($a) - filemtime($b); });
            $to_delete = array_slice($backups, 0, count($backups) - 5);
            foreach ($to_delete as $old) {
                @unlink($old);
            }
        }
    }

    // Formatteer logbericht
    $timestamp = current_time('Y-m-d H:i:s');
    $level = strtoupper($level);
    $ip = td_get_log_ip();
    $user = wp_get_current_user();
    $user_info = $user->ID ? $user->user_login . '(#' . $user->ID . ')' : 'anonymous';

    $line = "[{$timestamp}] [{$level}] [{$ip}] [{$user_info}] {$message}";

    if (!empty($context)) {
        $line .= ' | ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    $line .= PHP_EOL;

    // Schrijf naar bestand (thread-safe met lock)
    file_put_contents(TD_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Log een exception met alle details
 */
function td_log_exception(Throwable $e, array $extra_context = []): void {
    $context = array_merge([
        'exception' => get_class($e),
        'file'      => $e->getFile() . ':' . $e->getLine(),
        'trace'     => array_slice(explode("\n", $e->getTraceAsString()), 0, 5),
    ], $extra_context);

    if ($e instanceof TD_Exception) {
        $context['http_code'] = $e->getHttpCode();
        $context['error_type'] = $e->getErrorType();
    }

    $level = 'ERROR';
    if ($e instanceof TD_RateLimitException) $level = 'WARNING';
    if ($e instanceof TD_ValidationException) $level = 'WARNING';

    td_log($e->getMessage(), $level, $context);
}

/**
 * Log een database query (alleen bij DEBUG modus)
 */
function td_log_query(string $description, string $query, $result = null): void {
    if (!defined('WP_DEBUG') || !WP_DEBUG) {
        return;
    }
    td_log($description, 'DEBUG', [
        'query'  => substr($query, 0, 500),
        'result' => is_array($result) ? count($result) . ' rows' : ($result !== null ? 'ok' : 'null'),
    ]);
}

/**
 * IP ophalen voor logging (geanonimiseerd)
 */
function td_get_log_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // Anonimiseer het laatste octet voor privacy
    $parts = explode('.', $ip);
    if (count($parts) === 4) {
        $parts[3] = 'xxx';
        return implode('.', $parts);
    }
    return $ip;
}

// ============================================================
// LOG LEZEN (voor admin)
// ============================================================

/**
 * Lees de laatste N regels van het logbestand (tail)
 */
function td_log_tail(int $lines = 0): array {
    if ($lines <= 0) {
        $lines = TD_LOG_TAIL_LINES;
    }

    if (!file_exists(TD_LOG_FILE)) {
        return [];
    }

    $file = new SplFileObject(TD_LOG_FILE, 'r');
    $file->seek(PHP_INT_MAX);
    $total_lines = $file->key();

    if ($total_lines === 0) {
        return [];
    }

    $start = max(0, $total_lines - $lines);
    $result = [];

    $file->seek($start);
    while (!$file->eof()) {
        $line = $file->current();
        if (trim($line) !== '') {
            $result[] = $line;
        }
        $file->next();
    }

    return $result;
}

/**
 * Haal logbestand grootte en aantal regels op
 */
function td_log_stats(): array {
    if (!file_exists(TD_LOG_FILE)) {
        return ['exists' => false, 'size' => 0, 'lines' => 0, 'modified' => null];
    }

    $file = new SplFileObject(TD_LOG_FILE, 'r');
    $file->seek(PHP_INT_MAX);
    $total_lines = $file->key();

    return [
        'exists'   => true,
        'size'     => filesize(TD_LOG_FILE),
        'lines'    => $total_lines,
        'modified' => date('Y-m-d H:i:s', filemtime(TD_LOG_FILE)),
        'path'     => TD_LOG_FILE,
    ];
}

/**
 * Wis het logbestand
 */
function td_log_clear(): bool {
    if (file_exists(TD_LOG_FILE)) {
        return file_put_contents(TD_LOG_FILE, '') !== false;
    }
    return true;
}

// ============================================================
// AJAX ENDPOINT voor live tail (polling)
// ============================================================

add_action('wp_ajax_td_live_log', function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Geen toegang', 403);
    }

    check_ajax_referer('td_live_log_nonce', 'nonce');

    $action = sanitize_key($_POST['log_action'] ?? 'tail');
    $lines  = intval($_POST['lines'] ?? TD_LOG_TAIL_LINES);
    $filter = sanitize_text_field($_POST['filter'] ?? '');

    switch ($action) {
        case 'tail':
            $log_lines = td_log_tail($lines);

            // Filter op niveau of zoekwoord
            if (!empty($filter)) {
                $filter_upper = strtoupper($filter);
                $log_lines = array_values(array_filter($log_lines, function ($line) use ($filter_upper) {
                    return stripos($line, $filter_upper) !== false;
                }));
            }

            wp_send_json_success([
                'lines' => $log_lines,
                'stats' => td_log_stats(),
                'ts'    => current_time('Y-m-d H:i:s'),
            ]);
            break;

        case 'clear':
            td_log_clear();
            td_log('Logbestand gewist door admin', 'INFO');
            wp_send_json_success(['message' => 'Log gewist']);
            break;

        case 'stats':
            wp_send_json_success(td_log_stats());
            break;

        default:
            wp_send_json_error('Onbekende actie', 400);
    }
});

// ============================================================
// AUTO-LOGGING hooks
// Alle plugin acties worden automatisch gelogd
// ============================================================

// Log bij plugin activatie
register_activation_hook(dirname(__DIR__) . '/talent-diggers-dashboard.php', function () {
    td_log('Plugin geactiveerd', 'INFO', ['version' => TD_VERSION]);
});

// Log bij plugin deactivatie
register_deactivation_hook(dirname(__DIR__) . '/talent-diggers-dashboard.php', function () {
    td_log('Plugin gedeactiveerd', 'WARNING');
});

function td_log_tail_from_offset(int $offset = 0, int $max_bytes = 200000): array {
    if (!file_exists(TD_LOG_FILE)) {
        return ['offset' => 0, 'chunk' => ''];
    }

    clearstatcache(true, TD_LOG_FILE);
    $size = filesize(TD_LOG_FILE);

    // If file rotated/truncated, reset offset
    if ($offset > $size) {
        $offset = 0;
    }

    $fp = fopen(TD_LOG_FILE, 'rb');
    if (!$fp) {
        return ['offset' => $offset, 'chunk' => ''];
    }

    fseek($fp, $offset);

    // Read only newly appended content (cap bytes to protect server)
    $chunk = '';
    while (!feof($fp) && strlen($chunk) < $max_bytes) {
        $chunk .= fread($fp, 8192);
    }

    $new_offset = ftell($fp);
    fclose($fp);

    return ['offset' => $new_offset, 'chunk' => $chunk];
}


