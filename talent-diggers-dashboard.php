<?php
/**
 * Plugin Name: Talent Diggers
 * Description: Dashboard voor gebruikers om hun top 5, risico talenten en PDF te bekijken
 * Version: 4.0
 * Author: Bashir Malla Ali

 */

if (!defined('ABSPATH')) {
    exit;
}


require_once __DIR__ . '/includes/config.php';

require_once __DIR__ . '/includes/exceptions.php';

require_once __DIR__ . '/includes/logging.php';

require_once __DIR__ . '/includes/security.php';

require_once __DIR__ . '/includes/database.php';

// Plug&Pay API integratie
require_once __DIR__ . '/includes/plugandpay.php';

// REST API endpoint
require_once __DIR__ . '/includes/api.php';

require_once __DIR__ . '/includes/dashboard.php';



// Admin settings pagina
if (is_admin()) {
    require_once __DIR__ . '/includes/admin.php';
}

