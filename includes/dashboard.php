<?php
/**
 * Talent Diggers - Dashboard Shortcode
 * Frontend: login, registratie, interactief talenten overzicht
 */

if (!defined('ABSPATH')) {
    exit;
}

// Shortcode: [talent_dashboard]
add_shortcode('talent_dashboard', 'td_render_dashboard');

function td_render_dashboard(): string
{
    ob_start();

    // 1. LOGOUT HANDLING
    if (isset($_GET['td_logout'])) {
        $nonce = $_GET['_wpnonce'] ?? '';
        if (wp_verify_nonce($nonce, 'td_logout_action')) {
            td_log('Gebruiker uitgelogd', 'INFO');
            td_clear_user_cookie();
            $redirect_url = remove_query_arg(['td_logout', '_wpnonce']);
            if (!headers_sent()) {
                wp_redirect($redirect_url);
                exit;
            } else {
                echo '<script>window.location.href = "' . esc_js($redirect_url) . '";</script>';
                return ob_get_clean();
            }
        }
    }

    // 2. INITIALISEER VARIABELEN
    $loginError     = null;
    $registerResult = null;
    $successMessage = null;
    $errorCode      = null;

    // 3. FORM HANDLING (POST)
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            td_verify_nonce();

            // Registratie verwerken
            if (isset($_POST['td_register_submit'])) {
                $firstName = td_validate_text($_POST['td_register_first'] ?? '', 'Voornaam', 50);
                $lastName  = td_validate_text($_POST['td_register_last'] ?? '', 'Achternaam', 50);
                $regEmail  = td_validate_email($_POST['td_register_email'] ?? '');
                $productId = sanitize_text_field($_POST['td_product_choice'] ?? '360439');

                // CHECK: Account al bestaat in database?
                $existingUser = td_dashboard_get_user_talents($regEmail);
                if ($existingUser['found']) {
                    throw new TD_ValidationException('Dit emailadres is al geregistreerd. Gebruik de login functie.');
                }

                // CHECK: Account al bestaat in Plug&Pay?
                $ppCheck = td_dashboard_check_plugandpay_email($regEmail);
                if ($ppCheck['exists']) {
                    throw new TD_ValidationException('Dit emailadres is al geregistreerd bij Plug&Pay. Gebruik de login functie.');
                }

                $registerResult = td_dashboard_create_plugandpay_account($firstName, $lastName, $regEmail, $productId);

                if ($registerResult['success']) {
                    td_log('Nieuw account via Plug&Pay', 'INFO', ['email' => $regEmail, 'product' => $productId]);

                    // Maak user data aan (test nog niet gedaan)
                    $user_data = [
                            'found' => true,
                            'email' => $regEmail,
                            'name'  => $firstName . ' ' . $lastName,
                            'testCompleted' => false,
                            'top5'   => [],
                            'risico' => [],
                            'laag'   => [],
                            'pdfUrl' => '',
                            'lastCheck' => time(),
                    ];
                    td_set_user_cookie($user_data);
                    $successMessage = 'Account succesvol aangemaakt! Je kunt nu de talententest maken.';
                }
            }

            // Login verwerken
            if (isset($_POST['td_login_submit']) && isset($_POST['td_login_email'])) {
                $email  = td_validate_email($_POST['td_login_email'] ?? '');
                $result = td_dashboard_get_user_talents($email);

                if ($result['found']) {
                    // Voeg lastCheck timestamp toe
                    $result['lastCheck'] = time();
                    td_set_user_cookie($result);
                } else {
                    // Check Plug&Pay als backup
                    $ppResult = td_dashboard_check_plugandpay_email($email);
                    if ($ppResult['exists']) {
                        $user_data = [
                                'found' => true,
                                'email' => $email,
                                'name'  => trim(($ppResult['firstName'] ?? '') . ' ' . ($ppResult['lastName'] ?? '')),
                                'testCompleted' => false,
                                'top5'   => [],
                                'risico' => [],
                                'laag'   => [],
                                'pdfUrl' => '',
                                'lastCheck' => time(),
                        ];
                        td_set_user_cookie($user_data);
                    } else {
                        throw new TD_NotFoundException('Geen account gevonden voor dit emailadres.');
                    }
                }
            }

            // Refresh data verwerken
            if (isset($_POST['td_refresh'])) {
                $currentUser = td_get_user_from_cookie();
                if ($currentUser && !empty($currentUser['email'])) {
                    $result = td_dashboard_get_user_talents($currentUser['email']);
                    if ($result['found']) {
                        $result['lastCheck'] = time();
                        td_set_user_cookie($result);
                        if ($result['testCompleted']) {
                            $successMessage = 'Resultaten zijn bijgewerkt!';
                        }
                    }
                }
            }

        } catch (TD_Exception $e) {
            $loginError = $e->getMessage();
            $registerResult = ['success' => false, 'error' => $e->getMessage()];
            $errorCode = $e->getHttpCode();
            td_log('TD_Exception: ' . $e->getMessage(), 'ERROR', ['code' => $errorCode]);
        } catch (Exception $e) {
            $loginError = 'Er is een onverwachte fout opgetreden. Probeer het later opnieuw.';
            td_log('General Exception: ' . $e->getMessage(), 'ERROR', ['trace' => $e->getTraceAsString()]);
        }
    }

    // 4. HAAL HUIDIGE GEBRUIKER OP (NA POST HANDLING)
    $user = td_get_user_from_cookie();

    // 5. AUTO-REFRESH: Check elke 8 uur als test niet gedaan is
    $autoRefreshInterval = 8 * 60 * 60; // 8 uur in seconden
    if ($user && empty($user['testCompleted']) && !empty($user['email'])) {
        $lastCheck = $user['lastCheck'] ?? 0;
        if ((time() - $lastCheck) > $autoRefreshInterval) {
            $result = td_dashboard_get_user_talents($user['email']);
            if ($result['found']) {
                $result['lastCheck'] = time();
                td_set_user_cookie($result);
                $user = $result; // Update lokale variabele
            }
        }
    }

    // 6. Check of test echt is gedaan (heeft top5 data?)
    $testCompleted = !empty($user['top5']) && is_array($user['top5']) && count($user['top5']) > 0;

    // 7. FRONTEND RENDERING
    ?>
    <style>
        /* Reset en basis */
        .td-dashboard * { box-sizing: border-box; margin: 0; padding: 0; }
        .td-dashboard {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            max-width: 960px;
            margin: 0 auto;
            padding: 20px;
            color: #1a1a2e;
        }

        /* Glassmorphism card basis */
        .td-glass {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            border: 1px solid rgba(255, 255, 255, 0.3);
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.08);
        }

        /* Login/Register Card */
        .td-auth-card {
            max-width: 420px;
            margin: 40px auto;
            padding: 40px;
            text-align: center;
        }
        .td-auth-logo {
            width: 80px;
            height: 80px;
            margin: 0 auto 24px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 36px;
            color: white;
            font-weight: 700;
        }
        .td-auth-title {
            font-size: 28px;
            font-weight: 700;
            color: #1a1a2e;
            margin-bottom: 8px;
        }
        .td-auth-subtitle {
            font-size: 15px;
            color: #64748b;
            margin-bottom: 32px;
        }

        /* Tabs */
        .td-tabs {
            display: flex;
            background: #f1f5f9;
            border-radius: 12px;
            padding: 4px;
            margin-bottom: 24px;
        }
        .td-tab {
            flex: 1;
            padding: 12px 16px;
            border: none;
            background: transparent;
            font-size: 14px;
            font-weight: 600;
            color: #64748b;
            cursor: pointer;
            border-radius: 8px;
            transition: all 0.2s;
        }
        .td-tab-active {
            background: white;
            color: #667eea;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        /* Form styling */
        .td-form-group { margin-bottom: 20px; text-align: left; }
        .td-label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #374151;
            margin-bottom: 8px;
        }
        .td-input {
            width: 100%;
            padding: 14px 16px;
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            font-size: 15px;
            transition: all 0.2s;
            background: #f8fafc;
        }
        .td-input:focus {
            outline: none;
            border-color: #667eea;
            background: white;
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
        }
        .td-btn {
            width: 100%;
            padding: 14px 24px;
            border: none;
            border-radius: 12px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
        }
        .td-btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        .td-btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(102, 126, 234, 0.4);
        }
        .td-btn-secondary {
            background: #1a1a2e;
            color: white;
        }

        /* Messages */
        .td-error {
            background: linear-gradient(135deg, #fee2e2 0%, #fecaca 100%);
            border: 1px solid #fca5a5;
            color: #dc2626;
            padding: 14px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            font-size: 14px;
            text-align: left;
        }
        .td-success {
            background: linear-gradient(135deg, #dcfce7 0%, #bbf7d0 100%);
            border: 1px solid #86efac;
            color: #16a34a;
            padding: 14px 18px;
            border-radius: 12px;
            margin-bottom: 20px;
            font-size: 14px;
            text-align: left;
        }

        /* Dashboard Header */
        .td-header {
            background: linear-gradient(135deg, #1a1a2e 0%, #2d2d44 100%);
            border-radius: 24px;
            padding: 32px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }
        .td-user-info {
            display: flex;
            align-items: center;
            gap: 16px;
        }
        .td-avatar {
            width: 64px;
            height: 64px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border-radius: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 26px;
            font-weight: 700;
            color: white;
        }
        .td-user-name {
            font-size: 22px;
            font-weight: 700;
            color: white;
            margin-bottom: 4px;
        }
        .td-user-email {
            font-size: 14px;
            color: #a0aec0;
        }
        .td-status-box {
            background: rgba(255,255,255,0.1);
            border-radius: 16px;
            padding: 20px 28px;
            text-align: center;
        }
        .td-status-label {
            font-size: 12px;
            color: #a0aec0;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 8px;
        }
        .td-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
        }
        .td-status-complete {
            background: rgba(34, 197, 94, 0.2);
            color: #4ade80;
        }
        .td-status-pending {
            background: rgba(251, 146, 60, 0.2);
            color: #fb923c;
        }

        /* Waiting state (test niet gedaan) */
        .td-waiting-card {
            text-align: center;
            padding: 60px 40px;
        }
        .td-waiting-icon {
            width: 100px;
            height: 100px;
            margin: 0 auto 24px;
            background: linear-gradient(135deg, #fef3c7 0%, #fde68a 100%);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 48px;
        }
        .td-waiting-title {
            font-size: 24px;
            font-weight: 700;
            color: #1a1a2e;
            margin-bottom: 12px;
        }
        .td-waiting-text {
            font-size: 16px;
            color: #64748b;
            max-width: 400px;
            margin: 0 auto 32px;
            line-height: 1.6;
        }
        .td-refresh-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 14px 32px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
        }
        .td-refresh-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(102, 126, 234, 0.4);
        }
        .td-last-check {
            margin-top: 16px;
            font-size: 13px;
            color: #94a3b8;
        }

        /* Selector */
        .td-selector {
            padding: 24px;
            margin-bottom: 24px;
        }
        .td-selector-title {
            font-size: 18px;
            font-weight: 700;
            color: #1a1a2e;
            margin-bottom: 16px;
        }
        .td-selector-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
        }
        @media (max-width: 640px) {
            .td-selector-grid { grid-template-columns: 1fr; }
        }
        .td-selector-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 16px 20px;
            border-radius: 14px;
            cursor: pointer;
            transition: all 0.2s;
            border: 2px solid transparent;
        }
        .td-selector-item:hover { background: #f8fafc; }
        .td-selector-item.active { border-color: currentColor; background: rgba(102, 126, 234, 0.05); }
        .td-selector-item input { display: none; }
        .td-selector-radio {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            border: 2px solid #cbd5e1;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .td-selector-item.active .td-selector-radio {
            border-color: currentColor;
        }
        .td-selector-item.active .td-selector-radio::after {
            content: '';
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: currentColor;
        }
        .td-selector-text { font-weight: 600; font-size: 15px; }
        .td-opt-top5 { color: #22c55e; }
        .td-opt-risico { color: #f97316; }
        .td-opt-laag { color: #ef4444; }

        /* Results Grid */
        .td-results-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
            margin-bottom: 24px;
        }
        @media (max-width: 768px) {
            .td-results-grid { grid-template-columns: 1fr; }
        }
        .td-results-card {
            padding: 28px;
        }
        .td-card-title {
            font-size: 18px;
            font-weight: 700;
            color: #1a1a2e;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .td-card-icon {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
        }

        /* Bar Chart */
        .td-bar-list { display: flex; flex-direction: column; gap: 18px; }
        .td-bar-item { display: flex; align-items: center; gap: 14px; }
        .td-bar-rank {
            width: 32px;
            height: 32px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 700;
            color: white;
            flex-shrink: 0;
        }
        .td-rank-top5 { background: linear-gradient(135deg, #22c55e, #16a34a); }
        .td-rank-risico { background: linear-gradient(135deg, #f97316, #ea580c); }
        .td-rank-laag { background: linear-gradient(135deg, #ef4444, #dc2626); }
        .td-bar-content { flex: 1; }
        .td-bar-label {
            font-size: 14px;
            font-weight: 600;
            color: #334155;
            margin-bottom: 8px;
        }
        .td-bar-track {
            height: 10px;
            background: #e2e8f0;
            border-radius: 5px;
            overflow: hidden;
        }
        .td-bar-fill {
            height: 100%;
            border-radius: 5px;
            transition: width 0.8s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .td-fill-top5 { background: linear-gradient(90deg, #22c55e, #4ade80); }
        .td-fill-risico { background: linear-gradient(90deg, #f97316, #fb923c); }
        .td-fill-laag { background: linear-gradient(90deg, #ef4444, #f87171); }
        .td-bar-score {
            font-size: 16px;
            font-weight: 700;
            color: #1a1a2e;
            min-width: 44px;
            text-align: right;
        }

        /* Actions */
        .td-actions {
            display: flex;
            justify-content: center;
            gap: 16px;
            flex-wrap: wrap;
        }
        .td-action-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 14px 28px;
            border-radius: 12px;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
        }
        .td-action-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        .td-action-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(102, 126, 234, 0.4);
        }
        .td-action-outline {
            background: white;
            color: #667eea;
            border: 2px solid #667eea;
        }
        .td-action-outline:hover { background: #f0f4ff; }

        .td-logout {
            display: block;
            text-align: center;
            margin-top: 24px;
            color: #94a3b8;
            font-size: 14px;
            text-decoration: none;
        }
        .td-logout:hover { color: #ef4444; }
    </style>

    <div class="td-dashboard">
        <?php if (!$user): ?>
            <!-- LOGIN / REGISTER -->
            <div class="td-glass td-auth-card">
                <div class="td-auth-logo">TD</div>
                <h1 class="td-auth-title">Talent Diggers</h1>
                <p class="td-auth-subtitle">Ontdek je talenten en bouw aan je toekomst</p>

                <div class="td-tabs">
                    <button type="button" class="td-tab td-tab-active" onclick="tdShowTab('login')">Inloggen</button>
                    <button type="button" class="td-tab" onclick="tdShowTab('register')">Registreren</button>
                </div>

                <?php if ($loginError): ?>
                    <div class="td-error"><?php echo esc_html($loginError); ?></div>
                <?php endif; ?>

                <?php if ($successMessage): ?>
                    <div class="td-success"><?php echo esc_html($successMessage); ?></div>
                <?php endif; ?>

                <!-- Login Form -->
                <div id="td-tab-login" class="td-tab-content">
                    <form method="POST" action="">
                        <?php echo td_nonce_field(); ?>
                        <input type="hidden" name="td_login_submit" value="1">
                        <div class="td-form-group">
                            <label class="td-label">Emailadres</label>
                            <input type="email" name="td_login_email" class="td-input" required placeholder="jouw@email.nl">
                        </div>
                        <button type="submit" class="td-btn td-btn-primary">Inloggen</button>
                    </form>
                </div>

                <!-- Register Form -->
                <div id="td-tab-register" class="td-tab-content" style="display:none;">
                    <form method="POST">
                        <?php echo td_nonce_field(); ?>
                        <div class="td-form-group">
                            <label class="td-label">Pakket kiezen</label>
                            <select name="td_product_choice" class="td-input">
                                <option value="360439">BASIS - Talententest</option>
                                <option value="364812">LUXE - Inclusief rapport</option>
                                <option value="364813">UPGRADE - Complete analyse</option>
                            </select>
                        </div>
                        <div class="td-form-group">
                            <label class="td-label">Voornaam</label>
                            <input type="text" name="td_register_first" class="td-input" required placeholder="Jan">
                        </div>
                        <div class="td-form-group">
                            <label class="td-label">Achternaam</label>
                            <input type="text" name="td_register_last" class="td-input" required placeholder="Jansen">
                        </div>
                        <div class="td-form-group">
                            <label class="td-label">Emailadres</label>
                            <input type="email" name="td_register_email" class="td-input" required placeholder="jouw@email.nl">
                        </div>
                        <input type="hidden" name="td_register_submit" value="1">
                        <button type="submit" class="td-btn td-btn-secondary">Account aanmaken</button>
                    </form>
                </div>
            </div>

        <?php else: ?>
            <!-- DASHBOARD -->

            <!-- Header -->
            <div class="td-header">
                <div class="td-user-info">
                    <div class="td-avatar"><?php echo esc_html(strtoupper(mb_substr($user['name'] ?? '?', 0, 1))); ?></div>
                    <div>
                        <div class="td-user-name">Welkom, <?php echo esc_html($user['name'] ?: 'Gebruiker'); ?>!</div>
                        <div class="td-user-email"><?php echo esc_html($user['email']); ?></div>
                    </div>
                </div>
                <div class="td-status-box">
                    <div class="td-status-label">Test Status</div>
                    <?php if ($testCompleted): ?>
                        <div class="td-status-badge td-status-complete">
                            <span>&#10003;</span> Test voltooid
                        </div>
                    <?php else: ?>
                        <div class="td-status-badge td-status-pending">
                            <span>&#9679;</span> Test nog niet gedaan
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        <?php if ($successMessage): ?>
            <div class="td-success" style="margin-bottom: 24px;"><?php echo esc_html($successMessage); ?></div>
        <?php endif; ?>

        <?php if (!$testCompleted): ?>
            <!-- WAITING STATE: Test niet gedaan -->
            <div class="td-glass td-waiting-card">
                <div class="td-waiting-icon">&#9203;</div>
                <h2 class="td-waiting-title">Je test is nog niet gedaan</h2>
                <p class="td-waiting-text">
                    Zodra je de talententest hebt afgerond, verschijnen je resultaten hier automatisch.
                    Klik op de knop hieronder om te controleren of je resultaten beschikbaar zijn.
                </p>
                <form method="POST" style="display: inline;">
                    <?php echo td_nonce_field(); ?>
                    <input type="hidden" name="td_refresh" value="1">
                    <button type="submit" class="td-refresh-btn">
                        <span>&#8635;</span> Controleer resultaten
                    </button>
                </form>
                <?php if (!empty($user['lastCheck'])): ?>
                    <div class="td-last-check">
                        Laatst gecontroleerd: <?php echo esc_html(date('d-m-Y H:i', $user['lastCheck'])); ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- RESULTS: Test gedaan -->

            <!-- Selector -->
            <div class="td-glass td-selector">
                <div class="td-selector-title">Bekijk je resultaten</div>
                <div class="td-selector-grid">
                    <label class="td-selector-item td-opt-top5 active" data-view="top5">
                        <input type="radio" name="td_view" value="top5" checked>
                        <div class="td-selector-radio"></div>
                        <span class="td-selector-text">Top 5 Talenten</span>
                    </label>
                    <label class="td-selector-item td-opt-risico" data-view="risico">
                        <input type="radio" name="td_view" value="risico">
                        <div class="td-selector-radio"></div>
                        <span class="td-selector-text">5 Risico</span>
                    </label>
                    <label class="td-selector-item td-opt-laag" data-view="laag">
                        <input type="radio" name="td_view" value="laag">
                        <div class="td-selector-radio"></div>
                        <span class="td-selector-text">5 Laag Energie</span>
                    </label>
                </div>
            </div>

            <!-- Results Grid -->
            <div class="td-results-grid">
                <div class="td-glass td-results-card">
                    <div class="td-card-title">
                        <div class="td-card-icon" id="td-bar-icon" style="background: linear-gradient(135deg, #dcfce7, #bbf7d0); color: #22c55e;">&#9733;</div>
                        <span id="td-bar-title">Top 5 Talenten</span>
                    </div>
                    <div class="td-bar-list" id="td-bar-container"></div>
                </div>

                <div class="td-glass td-results-card">
                    <div class="td-card-title">
                        <div class="td-card-icon" style="background: linear-gradient(135deg, #e0e7ff, #c7d2fe); color: #667eea;">&#9670;</div>
                        <span>Spider Diagram</span>
                    </div>
                    <canvas id="talentRadarChart" width="280" height="280"></canvas>
                </div>
            </div>

            <!-- Actions -->
            <div class="td-actions">
                <form method="POST" style="display: inline;">
                    <?php echo td_nonce_field(); ?>
                    <input type="hidden" name="td_refresh" value="1">
                    <button type="submit" class="td-action-btn td-action-outline">
                        <span>&#8635;</span> Vernieuwen
                    </button>
                </form>
                <?php if (!empty($user['pdfUrl'])): ?>
                    <a href="<?php echo esc_url($user['pdfUrl']); ?>" target="_blank" class="td-action-btn td-action-primary">
                        <span>&#128196;</span> Download PDF Rapport
                    </a>
                <?php endif; ?>
            </div>

            <script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
            <script>
                const tdData = {
                    top5: {
                        title: 'Top 5 Talenten',
                        icon: '&#9733;',
                        iconBg: 'linear-gradient(135deg, #dcfce7, #bbf7d0)',
                        iconColor: '#22c55e',
                        labels: <?php echo json_encode(array_column($user['top5'] ?? [], 'name')); ?>,
                        scores: <?php echo json_encode(array_column($user['top5'] ?? [], 'score')); ?>,
                        color: 'rgba(34, 197, 94, 1)',
                        bgColor: 'rgba(34, 197, 94, 0.12)',
                        fillClass: 'td-fill-top5',
                        rankClass: 'td-rank-top5'
                    },
                    risico: {
                        title: '5 Risico Talenten',
                        icon: '&#9888;',
                        iconBg: 'linear-gradient(135deg, #ffedd5, #fed7aa)',
                        iconColor: '#f97316',
                        labels: <?php echo json_encode(array_column($user['risico'] ?? [], 'name')); ?>,
                        scores: <?php echo json_encode(array_column($user['risico'] ?? [], 'score')); ?>,
                        color: 'rgba(249, 115, 22, 1)',
                        bgColor: 'rgba(249, 115, 22, 0.12)',
                        fillClass: 'td-fill-risico',
                        rankClass: 'td-rank-risico'
                    },
                    laag: {
                        title: '5 Laag Energie',
                        icon: '&#9660;',
                        iconBg: 'linear-gradient(135deg, #fee2e2, #fecaca)',
                        iconColor: '#ef4444',
                        labels: <?php echo json_encode(array_column($user['laag'] ?? [], 'name')); ?>,
                        scores: <?php echo json_encode(array_column($user['laag'] ?? [], 'score')); ?>,
                        color: 'rgba(239, 68, 68, 1)',
                        bgColor: 'rgba(239, 68, 68, 0.12)',
                        fillClass: 'td-fill-laag',
                        rankClass: 'td-rank-laag'
                    }
                };

                let tdChart;

                function tdRenderBars(cat) {
                    const d = tdData[cat];
                    const c = document.getElementById('td-bar-container');
                    document.getElementById('td-bar-title').textContent = d.title;
                    document.getElementById('td-bar-icon').innerHTML = d.icon;
                    document.getElementById('td-bar-icon').style.background = d.iconBg;
                    document.getElementById('td-bar-icon').style.color = d.iconColor;

                    let h = '';
                    const maxS = Math.max(...d.scores, 100);
                    for (let i = 0; i < d.labels.length; i++) {
                        const w = (d.scores[i] / maxS) * 100;
                        h += `<div class="td-bar-item">
                                <div class="td-bar-rank ${d.rankClass}">${i + 1}</div>
                                <div class="td-bar-content">
                                    <div class="td-bar-label">${d.labels[i]}</div>
                                    <div class="td-bar-track">
                                        <div class="td-bar-fill ${d.fillClass}" style="width: ${w}%"></div>
                                    </div>
                                </div>
                                <div class="td-bar-score">${d.scores[i]}</div>
                            </div>`;
                    }
                    c.innerHTML = h;
                }

                function tdSwitch(cat) {
                    const d = tdData[cat];
                    tdRenderBars(cat);
                    tdChart.data.labels = d.labels;
                    tdChart.data.datasets[0].data = d.scores;
                    tdChart.data.datasets[0].borderColor = d.color;
                    tdChart.data.datasets[0].backgroundColor = d.bgColor;
                    tdChart.data.datasets[0].pointBackgroundColor = d.color;
                    tdChart.update();

                    document.querySelectorAll('.td-selector-item').forEach(el => el.classList.remove('active'));
                    document.querySelector(`[data-view="${cat}"]`).classList.add('active');
                }

                document.addEventListener('DOMContentLoaded', function() {
                    tdRenderBars('top5');

                    const ctx = document.getElementById('talentRadarChart').getContext('2d');
                    const init = tdData.top5;

                    tdChart = new Chart(ctx, {
                        type: 'radar',
                        data: {
                            labels: init.labels,
                            datasets: [{
                                data: init.scores,
                                borderColor: init.color,
                                backgroundColor: init.bgColor,
                                borderWidth: 2,
                                pointBackgroundColor: init.color,
                                pointBorderColor: '#fff',
                                pointBorderWidth: 2,
                                pointRadius: 6
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: true,
                            scales: {
                                r: {
                                    beginAtZero: true,
                                    max: 100,
                                    ticks: { stepSize: 20, font: { size: 10 }, backdropColor: 'transparent' },
                                    pointLabels: { font: { size: 11, weight: '600' }, color: '#334155' },
                                    grid: { color: 'rgba(0,0,0,0.06)' },
                                    angleLines: { color: 'rgba(0,0,0,0.06)' }
                                }
                            },
                            plugins: { legend: { display: false } }
                        }
                    });

                    document.querySelectorAll('.td-selector-item').forEach(el => {
                        el.addEventListener('click', () => tdSwitch(el.dataset.view));
                    });
                });
            </script>
        <?php endif; ?>

        <?php $logout_url = wp_nonce_url(add_query_arg('td_logout', '1'), 'td_logout_action'); ?>
            <a href="<?php echo esc_url($logout_url); ?>" class="td-logout">Uitloggen</a>
        <?php endif; ?>
    </div>

    <script>
        function tdShowTab(tab) {
            document.getElementById('td-tab-login').style.display = tab === 'login' ? '' : 'none';
            document.getElementById('td-tab-register').style.display = tab === 'register' ? '' : 'none';
            document.querySelectorAll('.td-tab').forEach((el, i) => {
                el.classList.toggle('td-tab-active', (tab === 'login' && i === 0) || (tab === 'register' && i === 1));
            });
        }
    </script>
    <?php
    return ob_get_clean();
}
