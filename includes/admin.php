<?php
/**
 * Talent Diggers - Admin Settings
 * WordPress admin pagina voor instellingen, database info, email tester, beveiliging status
 * GEEN productie API koppeling meer - alleen directe database
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', function () {
    add_options_page(
            'Talent Diggers Settings',
            'Talent Diggers',
            'manage_options',
            'talent-diggers-settings',
            'td_dashboard_settings_page'
    );
});

function td_dashboard_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die('Geen toegang.');
    }

    // Handle form submit
    if (isset($_POST['td_save_settings'])) {
        check_admin_referer('td_admin_settings', 'td_admin_nonce');

        update_option('td_plugandpay_api_key', sanitize_text_field($_POST['td_api_key'] ?? ''));
        update_option('td_plugandpay_product_id', sanitize_text_field($_POST['td_product_id'] ?? '360439'));
        update_option('td_api_secret', sanitize_text_field($_POST['td_api_secret'] ?? ''));
        update_option('td_checkout_url', esc_url_raw($_POST['td_checkout_url'] ?? ''));
        update_option('td_huddle_base_url', esc_url_raw($_POST['td_huddle_base_url'] ?? ''));
        update_option('td_huddle_api_key', sanitize_text_field($_POST['td_huddle_api_key'] ?? ''));

        echo '<div class="notice notice-success"><p>Instellingen opgeslagen!</p></div>';
    }

    $apiKey       = get_option('td_plugandpay_api_key', '');
    $productId    = get_option('td_plugandpay_product_id', '360439');


    global $wpdb;
    $survey_tables = $wpdb->get_col("SHOW TABLES LIKE '%modal\_survey%'");
    ?>
    <div class="wrap">
        <h1>Talent Diggers Instellingen <small style="color: #999;">v<?php echo esc_html(TD_VERSION); ?></small></h1>



        <img src="<?php echo plugin_dir_url(__FILE__); ?>'../assets/images/product.png'"
             alt="Plugin Logo"
             style="max-width:1200px;">

        <img src="<?php echo plugin_dir_url(__FILE__); ?>'../assets/images/Api-pp.png'"
             alt="Plugin Logo"
             style="max-width:1200px;">

        <div class="notice notice-info">
            <p>
                <strong>Plug&pay:</strong>
                <code>
                    define('TD_PLUGANDPAY_API_KEY', 'jouw-api-key');
                    define('TD_PLUGANDPAY_PRODUCT_ID', '360439');
                </code>
            </p>
        </div>



        <form method="POST">
            <?php wp_nonce_field('td_admin_settings', 'td_admin_nonce'); ?>

            <!-- Plug&Pay -->
            <h2>Plug&Pay</h2>
            <table class="form-table">
                <tr>
                    <th>Plug&Pay API Key</th>
                    <td>
                        <input type="password" name="td_api_key" value="<?php echo esc_attr($apiKey); ?>" class="regular-text" placeholder="Voer je Plug&Pay API key in" autocomplete="off">
                    </td>
                </tr>
                <tr>
                    <th>Plug&Pay Product ID</th>
                    <td>
                        <input type="text" name="td_product_id" value="<?php echo esc_attr($productId); ?>" class="regular-text" placeholder="360439">
                    </td>
                </tr>
            </table>


            <input type="hidden" name="td_save_settings" value="1">
            <?php submit_button('Opslaan'); ?>
        </form>

        <!-- Database Info -->



        <hr>
        <h3>Test Email Opzoeken</h3>

        <?php if (isset($_POST['td_test_email'])):
            check_admin_referer('td_admin_settings', 'td_admin_nonce');

            $testEmail = sanitize_email($_POST['td_test_email']);

            try {
                $testResult = td_dashboard_get_user_talents($testEmail);

                // Convert result to JSON (pretty)
                $json = wp_json_encode($testResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                // Fallback if encoding fails
                if ($json === false) {
                    $json = wp_json_encode([
                            'error' => 'JSON encode failed',
                            'json_last_error' => json_last_error(),
                            'json_last_error_msg' => function_exists('json_last_error_msg') ? json_last_error_msg() : '',
                            'raw' => $testResult,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                ?>
                <div style="background:#000000;padding:16px;border-radius:4px;margin-bottom:16px; color:#12B300;">
                    <strong>Resultaat voor: <?php echo esc_html($testEmail); ?></strong>
                    <pre style="white-space:pre;word-break:break-word;max-height:500px;overflow:auto;font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New', monospace;">
<?php echo esc_html($json); ?>
            </pre>
                </div>
            <?php } catch (TD_Exception $e) { ?>
                <div class="notice notice-error">
                    <p>Fout (HTTP <?php echo intval($e->getHttpCode()); ?>): <?php echo esc_html($e->getMessage()); ?></p>
                </div>
            <?php } ?>
        <?php endif; ?>

        <form method="POST">
            <?php wp_nonce_field('td_admin_settings', 'td_admin_nonce'); ?>
            <input type="email" name="td_test_email" placeholder="jan@voorbeeld.nl" class="regular-text" required>
            <?php submit_button('Email testen', 'secondary'); ?>
        </form>




        <!-- Live Error Log -->
        <hr>
        <h3>Live Error Log <small style="color: #999;">(tail -f)</small></h3>
        <?php
        $logStats = td_log_stats();
        $liveNonce = wp_create_nonce('td_live_log_nonce');
        ?>
        <div id="td-log-controls" style="margin-bottom: 12px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
            <label>
                Regels:
                <select id="td-log-lines">
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100" selected>100</option>
                    <option value="250">250</option>
                    <option value="500">500</option>
                </select>
            </label>
            <label>
                Filter:
                <select id="td-log-filter">
                    <option value="">Alles</option>
                    <option value="CRITICAL">CRITICAL</option>
                    <option value="ERROR">ERROR</option>
                    <option value="WARNING">WARNING</option>
                    <option value="INFO">INFO</option>
                    <option value="DEBUG">DEBUG</option>
                </select>
            </label>
            <label>
                <input type="text" id="td-log-search" placeholder="Zoek in log..." style="width: 200px;" class="regular-text">
            </label>
            <label>
                <input type="checkbox" id="td-log-auto" checked> Auto-refresh (3s)
            </label>
            <button type="button" class="button" id="td-log-refresh">Vernieuwen</button>
            <button type="button" class="button" id="td-log-clear" style="color: red;">Wis Log</button>
        </div>
        <div id="td-log-status" style="margin-bottom: 8px; font-size: 12px; color: #666;">
            <?php if ($logStats['exists']): ?>
                Bestand: <?php echo esc_html(basename(TD_LOG_FILE)); ?> |
                Grootte: <?php echo esc_html(size_format($logStats['size'])); ?> |
                Regels: <?php echo intval($logStats['lines']); ?> |
                Laatst gewijzigd: <?php echo esc_html($logStats['modified']); ?>
            <?php else: ?>
                Nog geen logbestand aangemaakt.
            <?php endif; ?>
        </div>
        <div id="td-log-container" style="
            background: #1e1e1e;
            color: #d4d4d4;
            font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
            font-size: 12px;
            line-height: 1.5;
            padding: 16px;
            border-radius: 6px;
            max-height: 600px;
            min-height: 200px;
            overflow-y: auto;
            white-space: pre-wrap;
            word-break: break-all;
            border: 1px solid #333;
        ">Laden...</div>

        <script>
            (function() {
                const container = document.getElementById('td-log-container');
                const statusEl  = document.getElementById('td-log-status');
                const autoCheck = document.getElementById('td-log-auto');
                const linesEl   = document.getElementById('td-log-lines');
                const filterEl  = document.getElementById('td-log-filter');
                const searchEl  = document.getElementById('td-log-search');
                let timer = null;
                let isScrolledToBottom = true;

                // Kleur mapping voor log niveaus
                const colors = {
                    'CRITICAL': '#ff4444',
                    'ERROR':    '#f44336',
                    'WARNING':  '#ff9800',
                    'INFO':     '#4fc3f7',
                    'DEBUG':    '#888888',
                };

                function colorize(line) {
                    let color = '#d4d4d4';
                    for (const [level, c] of Object.entries(colors)) {
                        if (line.includes('[' + level + ']')) {
                            color = c;
                            break;
                        }
                    }
                    // Highlight timestamps
                    line = line.replace(/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/g,
                        '<span style="color:#888">[$1]</span>');
                    // Highlight level tags
                    for (const [level, c] of Object.entries(colors)) {
                        line = line.replace('[' + level + ']',
                            '<span style="color:' + c + ';font-weight:bold">[' + level + ']</span>');
                    }
                    // Highlight JSON context
                    line = line.replace(/\| (\{.*\})$/,
                        '| <span style="color:#888;font-style:italic">$1</span>');

                    return '<div style="color:' + color + ';padding:1px 0;border-bottom:1px solid #2a2a2a">' + line + '</div>';
                }

                function fetchLog() {
                    // Check scroll positie voor auto-scroll
                    isScrolledToBottom = container.scrollHeight - container.clientHeight <= container.scrollTop + 50;

                    const filter = filterEl.value || searchEl.value || '';

                    const formData = new FormData();
                    formData.append('action', 'td_live_log');
                    formData.append('nonce', '<?php echo esc_js($liveNonce); ?>');
                    formData.append('log_action', 'tail');
                    formData.append('lines', linesEl.value);
                    formData.append('filter', filter);

                    fetch(ajaxurl, { method: 'POST', body: formData })
                        .then(r => r.json())
                        .then(res => {
                            if (res.success && res.data) {
                                const lines = res.data.lines || [];
                                const stats = res.data.stats || {};

                                if (lines.length === 0) {
                                    container.innerHTML = '<div style="color:#666;text-align:center;padding:40px 0;">Geen log berichten' + (filter ? ' voor filter "' + filter + '"' : '') + '</div>';
                                } else {
                                    container.innerHTML = lines.map(l => colorize(escapeHtml(l))).join('');
                                }

                                // Update status balk
                                statusEl.innerHTML =
                                    'Bestand: error.log | ' +
                                    'Grootte: ' + formatSize(stats.size || 0) + ' | ' +
                                    'Regels: ' + (stats.lines || 0) + ' | ' +
                                    'Laatst gewijzigd: ' + (stats.modified || '-') + ' | ' +
                                    '<span style="color:green">Vernieuwd: ' + (res.data.ts || '') + '</span>';

                                // Auto-scroll naar beneden
                                if (isScrolledToBottom) {
                                    container.scrollTop = container.scrollHeight;
                                }
                            }
                        })
                        .catch(err => {
                            container.innerHTML = '<div style="color:red">Fout bij ophalen log: ' + err.message + '</div>';
                        });
                }

                function clearLog() {
                    if (!confirm('Weet je zeker dat je het logbestand wilt wissen?')) return;

                    const formData = new FormData();
                    formData.append('action', 'td_live_log');
                    formData.append('nonce', '<?php echo esc_js($liveNonce); ?>');
                    formData.append('log_action', 'clear');

                    fetch(ajaxurl, { method: 'POST', body: formData })
                        .then(r => r.json())
                        .then(() => fetchLog());
                }

                function startAutoRefresh() {
                    stopAutoRefresh();
                    if (autoCheck.checked) {
                        timer = setInterval(fetchLog, 3000);
                    }
                }

                function stopAutoRefresh() {
                    if (timer) {
                        clearInterval(timer);
                        timer = null;
                    }
                }

                function escapeHtml(str) {
                    const div = document.createElement('div');
                    div.textContent = str;
                    return div.innerHTML;
                }

                function formatSize(bytes) {
                    if (bytes === 0) return '0 B';
                    const k = 1024;
                    const sizes = ['B', 'KB', 'MB'];
                    const i = Math.floor(Math.log(bytes) / Math.log(k));
                    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
                }

                // Event listeners
                document.getElementById('td-log-refresh').addEventListener('click', fetchLog);
                document.getElementById('td-log-clear').addEventListener('click', clearLog);
                autoCheck.addEventListener('change', startAutoRefresh);
                linesEl.addEventListener('change', fetchLog);
                filterEl.addEventListener('change', fetchLog);

                let searchTimeout;
                searchEl.addEventListener('input', function() {
                    clearTimeout(searchTimeout);
                    searchTimeout = setTimeout(fetchLog, 500);
                });

                // Start
                fetchLog();
                startAutoRefresh();
            })();
        </script>

        <!-- wp-config.php voorbeeld -->
        <hr>

    </div>
    <?php
}
