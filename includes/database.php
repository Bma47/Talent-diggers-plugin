<?php
/**
 * Talent Diggers - Database Queries
 * Talent lookup, score berekening, Modal Survey integratie
 * Alle queries via wpdb::prepare() voor SQL injection bescherming
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Haal gebruiker talenten op via de Modal Survey API
 * Dit haalt data op van: /wp-json/modalsurvey/v1/
 *
 * Configuratie via config.php:
 * - TD_USE_MODAL_SURVEY_API: true = gebruik API, false = gebruik database
 * - TD_MODAL_SURVEY_API_BASE: het relatieve pad naar de Modal Survey API
 */
function td_dashboard_get_user_talents(string $email): array {
    // Check of we de API moeten gebruiken
    $use_api = defined('TD_USE_MODAL_SURVEY_API') ? TD_USE_MODAL_SURVEY_API : true;

    if ($use_api) {
        // Modal Survey API URL
        $api_path = defined('TD_MODAL_SURVEY_API_BASE') ? TD_MODAL_SURVEY_API_BASE : '/wp-json/modalsurvey/v1';
        $api_base = site_url($api_path);

        // Probeer via de Modal Survey API
        $result = td_fetch_from_modal_survey_api($api_base, $email);

        if ($result !== null) {
            return $result;
        }

        td_log('Modal Survey API niet beschikbaar, fallback naar database', 'WARNING');
    }

    // Fallback naar directe database query
    global $wpdb;
    return td_dashboard_query_talents_from_db($wpdb, $email);
}

/**
 * Haal resultaten op via de Modal Survey REST API
 *
 * Modal Survey API Endpoints (volgens documentatie):
 * - /wp-json/modalsurvey/v1/user/{userid} - Details van een participant (inclusief antwoorden)
 * - /wp-json/modalsurvey/v1/allusers/{limit} - Lijst van participants
 *
 * GEEN survey ID nodig - we gebruiken /user/{userid} om alle gegevens op te halen
 *
 * @param string $api_base De basis URL van de Modal Survey API
 * @param string $email Het email adres om op te zoeken
 * @return array|null De resultaten of null als API niet beschikbaar
 */
function td_fetch_from_modal_survey_api(string $api_base, string $email): ?array {

    // OAuth 2.0 Client Credentials
    $client_id = defined('TD_OAUTH_CLIENT_ID') ? TD_OAUTH_CLIENT_ID : '';
    $client_secret = defined('TD_OAUTH_CLIENT_SECRET') ? TD_OAUTH_CLIENT_SECRET : '';

    if (empty($client_id) || empty($client_secret)) {
        td_log('OAuth Client ID of Secret niet geconfigureerd in config.php', 'ERROR');
        return null;
    }

    // Haal OAuth access token op
    $access_token = td_get_oauth_access_token($client_id, $client_secret);

    if (empty($access_token)) {
        td_log('Kon geen OAuth access token verkrijgen', 'ERROR');
        return null;
    }

    // Headers voor authenticatie met OAuth Bearer token
    $headers = [
        'Accept'        => 'application/json',
        'Authorization' => 'Bearer ' . $access_token,
    ];

    td_log('Modal Survey API - Using OAuth Bearer token', 'DEBUG');

    // Stap 1: Haal alle users op en zoek naar email
    // Endpoint: /wp-json/modalsurvey/v1/allusers/{limit}
    $users_url = $api_base . '/allusers/1000';

    td_log('Modal Survey API - Fetching users from: ' . $users_url, 'DEBUG');

    $response = wp_remote_get($users_url, [
        'timeout'   => 30,
        'sslverify' => false,
        'headers'   => $headers,
    ]);

    if (is_wp_error($response)) {
        td_log('Modal Survey API error: ' . $response->get_error_message(), 'ERROR');
        return null;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);

    td_log('Modal Survey API - Status: ' . $status_code, 'DEBUG');

    if ($status_code !== 200) {
        td_log('Modal Survey API returned status ' . $status_code . ': ' . $body, 'WARNING');
        return null;
    }

    $users = json_decode($body, true);

    if (empty($users) || !is_array($users)) {
        return ['found' => false, 'message' => 'Geen gebruikers gevonden in Modal Survey.'];
    }

    // Zoek de user met het opgegeven email adres
    $participant = null;
    $participant_id = null;

    foreach ($users as $user) {
        $user_email = $user['email'] ?? '';
        if (strtolower(trim($user_email)) === strtolower(trim($email))) {
            $participant = $user;
            $participant_id = $user['id'] ?? $user['autoid'] ?? $user['ID'] ?? null;
            break;
        }
    }

    if (!$participant || !$participant_id) {
        return ['found' => false, 'message' => 'Geen account gevonden met dit emailadres.'];
    }

    $participant_name = $participant['name'] ?? $participant['username'] ?? '';
    $participant_email = $participant['email'] ?? $email;

    td_log('Modal Survey API - Found participant: ' . $participant_id . ' (' . $participant_name . ')', 'DEBUG');

    // Stap 2: Haal volledige user details op (inclusief antwoorden)
    // Endpoint: /wp-json/modalsurvey/v1/user/{userid}
    $user_url = $api_base . '/user/' . $participant_id;

    td_log('Modal Survey API - Fetching user details from: ' . $user_url, 'DEBUG');

    $user_response = wp_remote_get($user_url, [
        'timeout'   => 30,
        'sslverify' => false,
        'headers'   => $headers,
    ]);

    if (is_wp_error($user_response)) {
        td_log('Modal Survey API user error: ' . $user_response->get_error_message(), 'ERROR');
        return [
            'found'         => true,
            'testCompleted' => false,
            'email'         => $participant_email,
            'name'          => $participant_name,
            'message'       => 'Kon gebruikersgegevens niet ophalen.'
        ];
    }

    $user_status = wp_remote_retrieve_response_code($user_response);
    $user_body = wp_remote_retrieve_body($user_response);

    td_log('Modal Survey API - User details status: ' . $user_status, 'DEBUG');
    td_log('Modal Survey API - User response: ' . substr($user_body, 0, 1000), 'DEBUG');

    if ($user_status !== 200) {
        return [
            'found'         => true,
            'testCompleted' => false,
            'email'         => $participant_email,
            'name'          => $participant_name,
            'message'       => 'Gebruikersgegevens niet beschikbaar.'
        ];
    }

    $user_data = json_decode($user_body, true);

    if (empty($user_data)) {
        return [
            'found'         => true,
            'testCompleted' => false,
            'email'         => $participant_email,
            'name'          => $participant_name,
            'message'       => 'Geen gegevens gevonden.'
        ];
    }

    // Verwerk de user data - de antwoorden kunnen in verschillende velden zitten
    $answers = $user_data['answers'] ?? $user_data['results'] ?? $user_data['votes'] ?? $user_data['data'] ?? [];

    // Als answers leeg is, probeer de hele user_data te gebruiken
    if (empty($answers) && is_array($user_data)) {
        $answers = $user_data;
    }

    td_log('Modal Survey API - Found ' . count($answers) . ' answers/items', 'DEBUG');

    // Verwerk de resultaten naar talenten scores
    $scores = td_process_api_results_to_scores($answers);

    if (empty($scores)) {
        return [
            'found'         => true,
            'testCompleted' => false,
            'email'         => $participant_email,
            'name'          => $participant_name,
            'message'       => 'Test nog niet afgerond of geen scores gevonden.',
            '_debug'        => [
                'user_data_keys' => array_keys($user_data),
                'answers_count'  => count($answers),
            ]
        ];
    }

    // Slicing conform PDF logica (30 talenten totaal)
    $keys = array_keys($scores);
    $total_talents = count($keys);

    $top5_keys   = array_slice($keys, 0, 5);                              // Positie 1-5 (Top talenten)
    $risico_keys = array_slice($keys, 5, 5);                              // Positie 6-10 (Risico)
    $laag_keys   = array_slice($keys, max(0, $total_talents - 5), 5);     // Laatste 5 (Laag energie)

    td_log('Modal Survey API - Processed ' . count($scores) . ' talent scores', 'DEBUG');

    return [
        'found'         => true,
        'email'         => sanitize_email($email),
        'name'          => sanitize_text_field($participant->name),
        'testCompleted' => true,
        'top5'          => td_format_for_js($top5_keys, $scores),
        'risico'        => td_format_for_js($risico_keys, $scores),
        'laag'          => td_format_for_js($laag_keys, $scores),
        'pdfUrl'        => site_url('/wp-content/plugins/talentmodel/pdf-talentoverzicht.php?userid=' . intval($participant->autoid)),
    ];
}

/**
 * Haal OAuth 2.0 access token op via Client Credentials grant
 * Token wordt gecached in transient voor 1 uur
 */
function td_get_oauth_access_token(string $client_id, string $client_secret): ?string {
    // Check cached token
    $cached_token = get_transient('td_oauth_access_token');
    if ($cached_token) {
        return $cached_token;
    }

    // OAuth token endpoint
    $token_url = site_url(defined('TD_OAUTH_TOKEN_URL') ? TD_OAUTH_TOKEN_URL : '/oauth/token');

    td_log('OAuth - Requesting token from: ' . $token_url, 'DEBUG');

    // Client Credentials grant request
    $response = wp_remote_post($token_url, [
        'timeout'   => 30,
        'sslverify' => false,
        'headers'   => [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ],
        'body'      => [
            'grant_type'    => 'client_credentials',
            'client_id'     => $client_id,
            'client_secret' => $client_secret,
        ],
    ]);

    if (is_wp_error($response)) {
        td_log('OAuth token error: ' . $response->get_error_message(), 'ERROR');
        return null;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);

    td_log('OAuth - Token response status: ' . $status_code, 'DEBUG');

    if ($status_code !== 200) {
        td_log('OAuth token failed: ' . $body, 'ERROR');
        return null;
    }

    $data = json_decode($body, true);

    if (empty($data['access_token'])) {
        td_log('OAuth response missing access_token: ' . $body, 'ERROR');
        return null;
    }

    $access_token = $data['access_token'];
    $expires_in = intval($data['expires_in'] ?? 3600);

    // Cache token (minus 60 seconden voor safety margin)
    set_transient('td_oauth_access_token', $access_token, max(60, $expires_in - 60));

    td_log('OAuth - Token obtained successfully, expires in ' . $expires_in . ' seconds', 'DEBUG');

    return $access_token;
}

/**
 * Verwerk API resultaten naar talent scores
 */
function td_process_api_results_to_scores(array $results): array {
    $talenten = [];

    foreach ($results as $result) {
        // Probeer talent naam en score te extraheren
        $answer = $result['answer'] ?? $result['value'] ?? '';
        $options = $result['options'] ?? $result['aoptions'] ?? '';

        // Extract talent name (tekst tussen [ en ])
        $talent = td_get_string_between($answer, '[', ']');
        if (empty($talent) && !empty($answer) && !is_numeric($answer)) {
            $talent = trim($answer);
        }

        // Extract score
        $score = 0;
        if (!empty($options)) {
            if (is_string($options)) {
                $decoded = @unserialize($options);
                if (!$decoded) {
                    $decoded = json_decode($options, true);
                }
                if (is_array($decoded)) {
                    $score = intval($decoded[4] ?? $decoded['score'] ?? $decoded[3] ?? 0);
                }
            } elseif (is_array($options)) {
                $score = intval($options[4] ?? $options['score'] ?? $options[3] ?? 0);
            }
        }

        // Fallback: kijk naar score veld
        if ($score === 0 && isset($result['score'])) {
            $score = intval($result['score']);
        }

        if (!empty($talent)) {
            $talent = sanitize_text_field($talent);
            $talenten[$talent] = ($talenten[$talent] ?? 0) + $score;
        }
    }

    arsort($talenten);
    return $talenten;
}

/**
 * Fallback: Haal gebruiker talenten op uit de lokale database
 */
function td_dashboard_get_user_talents_from_db(string $email): array {
    global $wpdb;
    return td_dashboard_query_talents_from_db($wpdb, $email);
}

/**
 * Query talenten uit een database instantie
 * @throws TD_DatabaseException
 */
function td_dashboard_query_talents_from_db($db, string $email): array {
    try {
        $all_tables = $db->get_col("SHOW TABLES LIKE '%modal\_survey%'");
        $participant = null;

        // Zoek participant tabel
        foreach ($all_tables as $table) {
            $table = td_validate_table_name($table);
            if (strpos($table, 'participants') !== false && strpos($table, 'details') === false) {
                $columns = $db->get_col("SHOW COLUMNS FROM `{$table}`");
                if (in_array('email', $columns)) {
                    $participant = $db->get_row($db->prepare("SELECT * FROM `{$table}` WHERE email = %s ORDER BY autoid DESC LIMIT 1", $email));
                    if ($participant) break;
                }
            }
        }

        if (!$participant) {
            return ['found' => false, 'message' => 'Geen Test gevonden.'];
        }

        // Zoek details en answers tabellen
        // Let op: de answers tabel is 'modal_survey_answers' NIET 'modal_survey_answers_text'
        $d_table = ""; $a_table = "";
        foreach ($all_tables as $table) {
            if (strpos($table, 'participants_details') !== false) {
                $d_table = $table;
            }
            // Zoek specifiek naar 'answers' maar NIET 'answers_text'
            if (strpos($table, '_answers') !== false && strpos($table, '_answers_text') === false) {
                $a_table = $table;
            }
        }

        // Debug logging
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("TD Debug - Details table: {$d_table}");
            error_log("TD Debug - Answers table: {$a_table}");
        }

        // Bereken alle talenten
        $scores = td_calculate_all_scores($db, intval($participant->autoid), $d_table, $a_table);

        if (empty($scores)) {
            return ['found' => true, 'testCompleted' => false, 'email' => $email, 'name' => $participant->name];
        }

        // Slicing conform PDF logica
        $keys = array_keys($scores);
        $top5_keys   = array_slice($keys, 0, 5);   // 1-5
        $risico_keys = array_slice($keys, 5, 5);   // 6-10
        $laag_keys   = array_slice($keys, 25, 5);  // 26-30

        return [
            'found'         => true,
            'email'         => sanitize_email($email),
            'name'          => sanitize_text_field($participant->name),
            'testCompleted' => true,
            'top5'          => td_format_for_js($top5_keys, $scores),
            'risico'        => td_format_for_js($risico_keys, $scores),
            'laag'          => td_format_for_js($laag_keys, $scores),
            'pdfUrl'        => site_url('/wp-content/plugins/talentmodel/pdf-talentoverzicht.php?userid=' . intval($participant->autoid)),
        ];
    } catch (Exception $e) {
        return ['found' => false, 'message' => $e->getMessage()];
    }
}

function td_format_for_js($keys, $scores) {
    $out = [];
    $max = !empty($scores) ? max($scores) : 1;
    foreach ($keys as $k) {
        $out[] = ['name' => $k, 'score' => round(($scores[$k] / $max) * 100)];
    }
    return $out;
}


function td_calculate_all_scores($db, $uid, $dt, $at) {
    $talenten = [];

    // Bepaal de juiste answers tabel naam (zonder _text suffix)
    // De tabel is CCSY8_modal_survey_answers, niet CCSY8_modal_survey_answers_text
    $answers_table = str_replace('_text', '', $at);

    // Haal eerst de kolomnamen op om te verifiëren dat ze bestaan
    $answer_columns = $db->get_col("SHOW COLUMNS FROM `{$answers_table}`");

    // Check of de tabel de juiste kolommen heeft
    $has_answer = in_array('answer', $answer_columns);
    $has_aoptions = in_array('aoptions', $answer_columns);

    if (!$has_answer || !$has_aoptions) {
        // Probeer de originele tabel als fallback
        $answer_columns = $db->get_col("SHOW COLUMNS FROM `{$at}`");
        if (in_array('answer', $answer_columns) && in_array('aoptions', $answer_columns)) {
            $answers_table = $at;
        }
    }

    $details = $db->get_results($db->prepare("SELECT qid, aid FROM `{$dt}` WHERE uid = %d", $uid));

    foreach ($details as $d) {
        // Gebruik SELECT * om alle kolommen te krijgen, ongeacht de structuur
        $row = $db->get_row($db->prepare(
            "SELECT * FROM `{$answers_table}` WHERE question_id = %s AND autoid = %d",
            $d->qid,
            $d->aid
        ));

        if ($row) {
            $name = td_extract_talent_name($row);
            $score = td_extract_score($row);
            if ($name) {
                $talenten[$name] = ($talenten[$name] ?? 0) + $score;
            }
        }
    }

    arsort($talenten);
    return $talenten;
}




/**
 * Bereken top 5 talenten uit survey antwoorden
 * Alle queries via $db->prepare()
 */
function td_calculate_top5($db, int $autoid, string $details_table, string $answers_table, array &$debug): array {
    $talenten = [];

    $details_table = td_validate_table_name($details_table);
    $answers_table = td_validate_table_name($answers_table);

    $detail_columns = $db->get_col("SHOW COLUMNS FROM `{$details_table}`");
    $answer_columns = $db->get_col("SHOW COLUMNS FROM `{$answers_table}`");

    // Bepaal juiste user ID kolom
    $uid_column = 'uid';
    foreach (['uid', 'user_id', 'participant_id', 'userid'] as $possible_col) {
        if (in_array($possible_col, $detail_columns)) {
            $uid_column = td_validate_column_name($possible_col);
            break;
        }
    }

    // Haal details op
    $details = $db->get_results($db->prepare(
        "SELECT * FROM `{$details_table}` WHERE `{$uid_column}` = %d ORDER BY qid ASC",
        $autoid
    ));

    if (empty($details)) {
        $details = $db->get_results($db->prepare(
            "SELECT * FROM `{$details_table}` WHERE `{$uid_column}` = %s ORDER BY qid ASC",
            (string) $autoid
        ));
    }

    if (empty($details)) {
        return [];
    }

    foreach ($details as $detail) {
        $qid = $detail->qid;
        $aid = $detail->aid;

        $answer_row = null;

        // Strategie 1: question_id + autoid (int)
        if (in_array('question_id', $answer_columns) && in_array('autoid', $answer_columns)) {
            $answer_row = $db->get_row($db->prepare(
                "SELECT * FROM `{$answers_table}` WHERE question_id = %s AND autoid = %d",
                $qid, $aid
            ));
        }

        // Strategie 2: question_id + autoid (string)
        if (!$answer_row && in_array('question_id', $answer_columns) && in_array('autoid', $answer_columns)) {
            $answer_row = $db->get_row($db->prepare(
                "SELECT * FROM `{$answers_table}` WHERE question_id = %s AND autoid = %s",
                (string) $qid, (string) $aid
            ));
        }

        // Strategie 3: question_id + id
        if (!$answer_row && in_array('question_id', $answer_columns) && in_array('id', $answer_columns)) {
            $answer_row = $db->get_row($db->prepare(
                "SELECT * FROM `{$answers_table}` WHERE question_id = %s AND id = %s",
                (string) $qid, (string) $aid
            ));
        }

        if ($answer_row) {
            $score = td_extract_score($answer_row);
            $talent = td_extract_talent_name($answer_row);

            if (!empty($talent)) {
                $talent = sanitize_text_field($talent);
                if (!isset($talenten[$talent])) {
                    $talenten[$talent] = 0;
                }
                $talenten[$talent] += $score;
            }
        }
    }

    // Sorteer en normaliseer naar 0-100
    arsort($talenten);
    $top5_keys = array_slice(array_keys($talenten), 0, 5);
    $maxScore = !empty($talenten) ? max($talenten) : 1;

    $result = [];
    foreach ($top5_keys as $talent) {
        $rawScore = intval($talenten[$talent]);
        if (($maxScore > 0)) {
            $normalizedScore = intval(round(($rawScore / $maxScore) * 100));
        } else {
            $normalizedScore = 0;
        }
        $result[] = [
            'name'     => esc_html($talent),
            'score'    => $normalizedScore,
            'rawScore' => $rawScore,
        ];
    }

    return $result;
}

/**
 * Haal score op uit het aoptions veld (serialized of JSON)
 */
function td_extract_score($answer_row): int {
    $ansoptions = $answer_row->aoptions ?? '';
    if (empty($ansoptions)) {
        return 0;
    }

    // Probeer unserialize
    $array = @unserialize($ansoptions);
    if (is_array($array)) {
        if (isset($array[4])) return intval($array[4]);
        if (isset($array['score'])) return intval($array['score']);
        if (isset($array[3])) return intval($array[3]);
    }

    // Probeer json_decode
    $json_data = json_decode($ansoptions, true);
    if (is_array($json_data)) {
        if (isset($json_data[4])) return intval($json_data[4]);
        if (isset($json_data['score'])) return intval($json_data['score']);
    }

    return 0;
}

/**
 * Haal talentnaam op uit het answer veld (tekst tussen [ en ])
 */
function td_extract_talent_name($answer_row): string {
    $answer_text = $answer_row->answer ?? '';

    // Zoek tekst tussen [ en ]
    $talent = td_get_string_between($answer_text, '[', ']');

    // Fallback: gebruik hele answer als het geen nummer is
    if (empty($talent) && !empty($answer_text)) {
        $talent = trim($answer_text);
        if (is_numeric($talent) || mb_strlen($talent) < 3) {
            $talent = '';
        }
    }

    return $talent;
}

/**
 * Helper: haal tekst op tussen twee karakters
 */
function td_get_string_between(string $string, string $start, string $end): string {
    $string = ' ' . $string;
    $ini = strpos($string, $start);
    if ($ini === false || $ini == 0) return '';
    $ini += strlen($start);
    $end_pos = strpos($string, $end, $ini);
    if ($end_pos === false) return '';
    return substr($string, $ini, $end_pos - $ini);
}
