<?php
/**
 * Hasta Rekha — palm reading (entertainment).
 *
 * POST multipart: photo (jpg/png/webp, <= 8 MB), hand (left|right),
 *                 lang (te|en)
 * -> JSON {"reading": "...markdown-ish text..."}
 *
 * The photo is sent to a free vision model on OpenRouter and is NOT
 * stored on this server. Model: openrouter/free router (accepts image
 * input), falling back to nvidia/nemotron-3.5-super-vl:free on error.
 * Free tier is rate-limited upstream (bursty 429s), so one retry after
 * 15s, then an honest "busy" message. Stay-free is Gopi's standing call
 * for the Telugu apps (Nov 18).
 *
 * OpenRouter key, first hit wins (same as agama/sanatana/vemana):
 *   1. environment variable OPENROUTER_API_KEY
 *   2. config.php next to this file: define('OPENROUTER_API_KEY', 'sk-or-...');
 *   3. WordPress option wprag_openrouter_key, read via wp-config.php DB.
 *
 * No secrets are stored in this file.
 */

header('Content-Type: application/json; charset=utf-8');

define('WP_ROOT', '/var/www/vhosts/socialnews.xyz/httpdocs/specpals.com/clickandbuilds/SocialNewsXYZ');
define('CHAT_URL', 'https://openrouter.ai/api/v1/chat/completions');
define('CHAT_MODEL', 'qwen/qwen4-35b-a3b');
// Primary: Qwen4-35B (paid, ~0.013 cents/reading — Gopi's pick Dec 11,
// free pool was too bursty). Free vision models follow as backup; one
// model failing must not fail the reading.
define('MODEL_CHAIN', array(
    'qwen/qwen4-35b-a3b',
    'openrouter/free',
    'nvidia/nemotron-3.5-super-vl:free',
    'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free',
    'meta/muse-ember-1.1:free',
));
define('RATE_LIMIT_MAX', 20);      // readings per IP per hour
define('RATE_LIMIT_WINDOW', 3600); // seconds
define('MAX_BYTES', 8 * 1024 * 1024);

set_time_limit(150);

// ---- numerology (pure arithmetic from name + DOB, computed in code) ----
function num_reduce($n)
{
    while ($n > 9 && $n !== 11 && $n !== 22 && $n !== 33) {
        $s = 0;
        foreach (str_split((string) $n) as $ch) {
            $s += intval($ch);
        }
        $n = $s;
    }
    return $n;
}
function numerology_facts($name, $dob)
{
    $parts = explode('-', $dob);
    if (count($parts) !== 3) {
        return '';
    }
    $life = num_reduce(array_sum(array_map('intval', str_split($parts[0] . $parts[1] . $parts[2]))));
    $birth = num_reduce(intval($parts[2]));
    $total = 0;
    foreach (str_split(strtolower($name)) as $ch) {
        if ($ch >= 'a' && $ch <= 'z') {
            $total += (ord($ch) - ord('a')) % 9 + 1;
        }
    }
    $destiny = $total > 0 ? num_reduce($total) : 0;
    $f = "Numerology (exact, use as-is): Life Path number {$life} (from date of birth), "
        . "Birth number {$birth} (day of birth).";
    if ($destiny > 0) {
        $f .= " Destiny number {$destiny} (from name).";
    }
    return $f;
}

function fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

// ---- rate limit (per IP, file-based, fails open if the store is unusable) ----
function rate_limited($ip)
{
    $dir = __DIR__ . '/data';
    $file = $dir . '/ratelimit.json';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return false;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    $raw = stream_get_contents($fp);
    $store = $raw ? json_decode($raw, true) : array();
    if (!is_array($store)) {
        $store = array();
    }
    $now = time();
    $key = md5($ip);
    $hits = isset($store[$key]) ? $store[$key] : array();
    $hits = array_values(array_filter($hits, function ($t) use ($now) {
        return ($now - $t) < RATE_LIMIT_WINDOW;
    }));
    if (count($hits) >= RATE_LIMIT_MAX) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }
    $hits[] = $now;
    $store[$key] = $hits;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store));
    flock($fp, LOCK_UN);
    fclose($fp);
    return false;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'POST only.');
}

$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
if (rate_limited($ip)) {
    fail(429, 'Too many readings from this address — please wait a while and try again.');
}

$hand = (isset($_POST['hand']) && $_POST['hand'] === 'left') ? 'left' : 'right';
$lang = (isset($_POST['lang']) && $_POST['lang'] === 'en') ? 'en' : 'te';
$mode = (isset($_POST['mode']) && in_array($_POST['mode'], array('nadi', 'astro'), true)) ? $_POST['mode'] : 'palm';
// Nadi/astrology fields (sanitized, length-capped; used only in the prompt).
$nadi_name = isset($_POST['name']) ? mb_substr(trim((string) $_POST['name']), 0, 60) : '';
$nadi_dob = isset($_POST['dob']) ? mb_substr(trim((string) $_POST['dob']), 0, 20) : '';
$nadi_gender = (isset($_POST['gender']) && $_POST['gender'] === 'female') ? 'female' : 'male';
$astro_time = isset($_POST['tob']) ? mb_substr(trim((string) $_POST['tob']), 0, 10) : '';
$astro_place = isset($_POST['place']) ? mb_substr(trim((string) $_POST['place']), 0, 80) : '';
$astro_coords = isset($_POST['coords']) ? mb_substr(trim((string) $_POST['coords']), 0, 30) : '';
if ($mode === 'nadi' && ($nadi_name === '' || $nadi_dob === '')) {
    fail(400, 'Please enter name and date of birth for the Nadi reading.');
}
if ($mode === 'astro' && ($nadi_name === '' || $nadi_dob === '')) {
    fail(400, 'Please enter name and date of birth for the horoscope.');
}

$data_url = null;
if ($mode !== 'astro') {
if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    fail(400, 'Please choose a photo first.');
}
if ($_FILES['photo']['size'] > MAX_BYTES) {
    fail(400, 'Photo is too large — please keep it under 8 MB.');
}
$tmp = $_FILES['photo']['tmp_name'];
$info = @getimagesize($tmp);
$mime_map = array(IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp');
if ($info === false || !isset($mime_map[$info[2]])) {
    fail(400, 'That file is not a JPG, PNG or WebP photo.');
}
$mime = $mime_map[$info[2]];

// Downscale big photos to max 1024px on the long side (GD), re-encode JPEG.
$bytes = file_get_contents($tmp);
if (function_exists('imagecreatefromstring') && max($info[0], $info[1]) > 1024) {
    $img = @imagecreatefromstring($bytes);
    if ($img !== false) {
        $scale = 1024 / max($info[0], $info[1]);
        $nw = (int) round($info[0] * $scale);
        $nh = (int) round($info[1] * $scale);
        $small = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
        ob_start();
        imagejpeg($small, null, 85);
        $bytes = ob_get_clean();
        $mime = 'image/jpeg';
        imagedestroy($img);
        imagedestroy($small);
    }
}
$data_url = 'data:' . $mime . ';base64,' . base64_encode($bytes);
}

// ---- OpenRouter key: env, then config.php, then the WordPress option ----
$openrouter_key = getenv('OPENROUTER_API_KEY');
if (!$openrouter_key && file_exists(__DIR__ . '/config.php')) {
    include __DIR__ . '/config.php';
    if (defined('OPENROUTER_API_KEY')) {
        $openrouter_key = OPENROUTER_API_KEY;
    }
}
if (!$openrouter_key) {
    $wp_config = WP_ROOT . '/wp-config.php';
    $text = @file_get_contents($wp_config);
    if ($text !== false) {
        $get = function ($k) use ($text) {
            return preg_match("/define\(\s*'" . $k . "'\s*,\s*'([^']+)'/", $text, $m) ? $m[1] : null;
        };
        $prefix = preg_match("/\\\$table_prefix\s*=\s*'([^']+)'/", $text, $m) ? $m[1] : 'l9huvwhjjm';
        try {
            $pdo = new PDO(
                'mysql:host=' . ($get('DB_HOST') ?: '127.0.0.1') . ';dbname=' . $get('DB_NAME') . ';charset=utf8mb4',
                $get('DB_USER'),
                $get('DB_PASSWORD'),
                array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false)
            );
            $stmt = $pdo->prepare('SELECT option_value FROM ' . $prefix . 'options WHERE option_name = :name LIMIT 1');
            $stmt->execute(array(':name' => 'wprag_openrouter_key'));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['option_value'])) {
                $openrouter_key = trim($row['option_value']);
            }
        } catch (Exception $e) {
            // fall through to the not-configured error below
        }
    }
}
if (!$openrouter_key) {
    fail(500, 'The reading service is not configured on this server yet.');
}

// ---- prompt ----
$hand_word = $hand === 'left' ? 'left' : 'right';
if ($mode === 'astro') {
    // Force the model to reason from today, not its training cutoff.
    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('j F Y');
    $when = $nadi_dob . ($astro_time !== '' ? ' at ' . $astro_time : '');
    $where = $astro_place !== '' ? $astro_place : 'India';
    if ($astro_coords !== '') {
        $where .= ' (coordinates ' . $astro_coords . ')';
    }
    // Chart facts computed in code; model must use them as-is.
    require_once __DIR__ . '/vedic.php';
    $facts = vedic_facts($nadi_dob, $astro_time, $astro_coords);
    $facts_line = $facts
        ? ' Computed chart facts (exact, use as-is, do not recalculate or contradict): ' . $facts
        : '';
    $numo = numerology_facts($nadi_name, $nadi_dob);
    if ($numo !== '') {
        $facts_line .= ' ' . $numo;
    }
    if ($lang === 'te') {
        $prompt = "మీరు వేద జ్యోతిష్యంలో నిపుణుడైన జ్యోతిష్కుడు. ఖచ్చితంగా భారతీయ వేద పద్ధతి మాత్రమే వాడండి: నిరయన (sidereal) రాశిచక్రం, లాహిరి అయనాంశం. పాశ్చాత్య (tropical/Western) సూర్య రాశి పద్ధతి వాడకండి. రాశి అంటే చంద్రుడు ఉన్న రాశి (చంద్ర రాశి), నక్షత్రం చంద్రుని నక్షత్రం, దశ విమ్శోత్తరి దశ. {$nadi_name} అనే వ్యక్తి జనన వివరాలు: తేదీ మరియు సమయం {$when}, జనన స్థలం {$where}.{$facts_line} "
            . "నేటి తేదీ {$today}. ప్రస్తుత దశ మరియు రాబోయే సంవత్సరం నేటి తేదీ నుండి లెక్కించండి, మీ శిక్షణ తేదీ నుండి కాదు. ఈ వివరాల ఆధారంగా తెలుగులో సరళంగా జాతక ఫలితం చెప్పండి. ఈ విభాగాలతో చెప్పండి: "
            . "నేటి సందేశం, ఈ వారపు సందేశం, రాశి మరియు నక్షత్రం, వ్యక్తిత్వం, వృత్తి మరియు ధనం, కుటుంబం మరియు వివాహం, ఆరోగ్యం, ప్రస్తుత దశ మరియు రాబోయే సంవత్సరం, పరిహారాలు, సంఖ్యాశాస్త్రం. "
            . "ప్రతి విభాగం శీర్షికను **ఇలా** బోల్డ్ చేయండి. ప్రతి విభాగం 2-3 వాక్యాల్లోనే ముగించండి, అన్ని విభాగాలు పూర్తి చేయండి. నేటి సందేశంలో అదృష్ట సంఖ్య, అదృష్ట రంగు, ఉత్తమ సమయం చేర్చండి. "
            . "జనన సమయం ఇవ్వకపోతే లగ్నం ఖచ్చితంగా చెప్పలేమని నిజాయితీగా చెప్పండి. ఇది కేవలం వినోదం కోసమే అని చివర్లో ఒక వాక్యం చేర్చండి.";
    } else {
        $prompt = "You are an expert Vedic astrologer. Use strictly the Indian Vedic system: sidereal zodiac with Lahiri ayanamsa. Do NOT use the Western tropical zodiac or Western sun-sign astrology. Rashi means the Moon sign (Chandra rashi), nakshatra is the Moon nakshatra, and dasha is Vimshottari dasha. Birth details of {$nadi_name}: born {$when} at {$where}.{$facts_line} "
            . "Today's date is {$today}. Calculate the current dasha and the year ahead from today's date, not from your training cutoff. Give a horoscope reading in simple English with these sections: "
            . "Daily Message, Weekly Message, Rashi and Nakshatra, Personality, Career and Wealth, Family and Marriage, Health, Current Dasha and the Year Ahead, Remedies, Numerology. "
            . "Make each section heading **bold like this**. Keep each section to 2-3 sentences and complete every section. In the Daily Message, include the lucky number, lucky colour, and best time of day. "
            . "If birth time is not given, honestly note the lagna cannot be fixed exactly. "
            . "End with one sentence noting this is for entertainment.";
    }
} elseif ($mode === 'nadi') {
    $thumb_word = $nadi_gender === 'female' ? 'left' : 'right';
    $numo = numerology_facts($nadi_name, $nadi_dob);
    $numo_line = $numo !== '' ? ' ' . $numo . ' ' : '';
    if ($lang === 'te') {
        $prompt = "మీరు నాడీ జ్యోతిష్యంలో నిపుణుడైన నాడీ పాఠకుడు. ఇది {$nadi_name} అనే వ్యక్తి యొక్క {$thumb_word} బొటనవేలి ముద్ర ఫోటో. "
            . "పుట్టిన తేదీ: {$nadi_dob}.{$numo_line}"
            . "ముందు బొటనవేలి ముద్ర రకాన్ని (చక్రం/వలయం, ఉచ్చు, వంపు) గుర్తించి చెప్పండి. "
            . "తరువాత నాడీ జాతక శైలిలో తెలుగులో సరళంగా ఫలితం చెప్పండి. ఈ కాండాలతో చెప్పండి: "
            . "నేటి సందేశం, ఈ వారపు సందేశం, సాధారణ కాండం, కుటుంబ కాండం, వృత్తి మరియు ధన కాండం, ఆరోగ్య కాండం, పరిహార కాండం, సంఖ్యాశాస్త్రం. "
            . "ప్రతి కాండం శీర్షికను **ఇలా** బోల్డ్ చేయండి. ప్రతి కాండం 3-4 వాక్యాల్లోనే ముగించండి, అన్ని కాండాలు పూర్తి చేయండి. నేటి సందేశంలో అదృష్ట సంఖ్య, అదృష్ట రంగు, ఉత్తమ సమయం చేర్చండి. "
            . "ముద్ర స్పష్టంగా కనిపించకపోతే నిజాయితీగా చెప్పండి. ఇది కేవలం వినోదం కోసమే, నిజమైన తాటి ఆకు నాడీ పఠనం కాదని చివర్లో ఒక వాక్యం చేర్చండి. "
            . "ఫోటోలో బొటనవేలి ముద్ర లేకపోతే, ముద్ర ఫోటో పంపమని మాత్రమే చెప్పండి.";
    } else {
        $prompt = "You are an expert Nadi astrologer. This is a photo of the {$thumb_word} thumbprint of a person named {$nadi_name}, born {$nadi_dob}.{$numo_line}"
            . "First identify the thumbprint pattern type (whorl, loop, or arch). Then give a Nadi-style reading in simple English with these kandams: "
            . "Daily Message, Weekly Message, General Kandam, Family Kandam, Career and Wealth Kandam, Health Kandam, Remedies Kandam, Numerology. "
            . "Make each kandam heading **bold like this**. Keep each kandam to 3-4 sentences and complete every kandam. In the Daily Message, include the lucky number, lucky colour, and best time of day. "
            . "If the print is not clearly visible, say so honestly. End with one sentence noting this is for entertainment and not a real palm-leaf Nadi reading. "
            . "If the photo does not show a thumbprint, only ask for a thumbprint photo.";
    }
} elseif ($lang === 'te') {
    $prompt = "మీరు హస్త సాముద్రిక శాస్త్రంలో నిపుణుడైన జ్యోతిష్కుడు. ఇది ఒక వ్యక్తి యొక్క {$hand_word} అరచేతి ఫోటో. "
        . "ఫోటోలో కనిపించే రేఖలను మాత్రమే ఆధారంగా చేసుకుని, తెలుగులో సరళంగా, స్నేహపూర్వకంగా హస్తరేఖా ఫలితం చెప్పండి. "
        . "ఈ విభాగాలతో చెప్పండి: నేటి సందేశం, ఈ వారపు సందేశం, జీవన రేఖ, శిరో రేఖ (బుద్ధి రేఖ), హృదయ రేఖ, భాగ్య రేఖ, అరచేతి ఆకృతి మరియు వేళ్లు, మొత్తం ఫలితం. "
        . "ప్రతి విభాగం శీర్షికను **ఇలా** బోల్డ్ చేయండి. ప్రతి విభాగం 3-4 వాక్యాల్లోనే ముగించండి, అన్ని విభాగాలు పూర్తి చేయండి. నేటి సందేశంలో అదృష్ట సంఖ్య, అదృష్ట రంగు, ఉత్తమ సమయం చేర్చండి. రేఖ స్పష్టంగా కనిపించకపోతే, కనిపించడం లేదని నిజాయితీగా చెప్పండి, ఊహించకండి. "
        . "ఇది కేవలం వినోదం కోసమే అని చివర్లో ఒక వాక్యం చేర్చండి. ఫోటోలో అరచేయి లేకపోతే, అరచేతి ఫోటో పంపమని మాత్రమే చెప్పండి.";
} else {
    $prompt = "You are an expert palmist in the Indian hasta samudrika tradition. This is a photo of a person's {$hand_word} palm. "
        . "Give a friendly palm reading in simple English, based only on lines actually visible in the photo. "
        . "Use these sections: Daily Message, Weekly Message, Life Line, Head Line, Heart Line, Fate Line, Palm Shape and Fingers, Overall. "
        . "Make each section heading **bold like this**. Keep each section to 3-4 sentences and complete every section. In the Daily Message, include the lucky number, lucky colour, and best time of day. If a line is not clearly visible, say so honestly instead of inventing it. "
        . "End with one sentence noting this is for entertainment. If the photo does not show a palm, only ask for a palm photo.";
}

function http_post_json($url, $payload, $headers, $timeout)
{
    if (!function_exists('curl_init')) {
        return array(null, 'PHP curl is not available on this server.', 0);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false) {
        return array(null, 'Request failed: ' . $err, $code);
    }
    $data = json_decode($out, true);
    if ($code >= 400) {
        $detail = isset($data['error']['message']) ? $data['error']['message'] : ('HTTP ' . $code);
        return array(null, $detail, $code);
    }
    return array($data, null, $code);
}

function extract_text($data)
{
    if (!isset($data['choices'][0]['message'])) {
        return '';
    }
    $msg = $data['choices'][0]['message'];
    $c = isset($msg['content']) ? $msg['content'] : '';
    if (is_array($c)) {
        $parts = array();
        foreach ($c as $p) {
            if (isset($p['text'])) {
                $parts[] = $p['text'];
            }
        }
        $c = implode('', $parts);
    }
    $c = trim((string) $c);
    if ($c === '' && isset($msg['reasoning'])) {
        $c = trim((string) $msg['reasoning']);
    }
    return $c;
}

function ask_model($model, $key, $prompt, $data_url, $max_tokens = 3000)
{
    $content = array(array('type' => 'text', 'text' => $prompt));
    if ($data_url !== null) {
        $content[] = array('type' => 'image_url', 'image_url' => array('url' => $data_url));
    }
    $payload = array(
        'model' => $model,
        'messages' => array(
            array(
                'role' => 'user',
                'content' => $content,
            ),
        ),
        // Telugu tokenizes denser than English and Qwen4 may spend tokens
        // reasoning — 1200 truncated readings mid-section (tester reports
        // Dec 11). 3000 leaves room; output is billed per token used, so
        // the cap itself costs nothing.
        'max_tokens' => $max_tokens,
        'temperature' => 0.7,
        // Qwen flash/4 are reasoning models: thinking can eat the whole
        // token budget and return empty content (astro blank, Dec 11).
        'reasoning' => array('enabled' => false),
    );
    list($data, $err, $code) = http_post_json(
        CHAT_URL,
        $payload,
        array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
        90
    );
    if ($err !== null) {
        return array(null, $err, $code);
    }
    $text = extract_text($data);
    $finish = isset($data['choices'][0]['finish_reason']) ? $data['choices'][0]['finish_reason'] : '';
    if ($text !== '' && $finish === 'length') {
        // Truncated mid-reading: ask the same model to continue where it
        // stopped, once, and stitch the parts together.
        $payload2 = array(
            'model' => $model,
            'messages' => array(
                array('role' => 'user', 'content' => $prompt),
                array('role' => 'assistant', 'content' => $text),
                array('role' => 'user', 'content' => 'Continue exactly where you stopped and finish the remaining sections. Do not repeat anything.'),
            ),
            'max_tokens' => 3000,
            'temperature' => 0.7,
        );
        list($data2, $err2) = http_post_json(
            CHAT_URL,
            $payload2,
            array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
            90
        );
        if ($err2 === null) {
            $more = extract_text($data2);
            if ($more !== '') {
                $text .= "\n\n" . $more;
            }
        }
    }
    if ($text === '') {
        return array(null, 'Empty answer from model. Raw: ' . substr(json_encode($data), 0, 500), $code);
    }
    return array($text, null, $code);
}

function log_error($model, $code, $err)
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents(
        $dir . '/palm-errors.log',
        date('c') . ' model=' . $model . ' code=' . $code . ' err=' . $err . "\n",
        FILE_APPEND
    );
}

$reading = null;
$chain = ($mode === 'astro')
    ? array('qwen/qwen3.7-flash', 'qwen/qwen4-35b-a3b', 'openrouter/free')
    : MODEL_CHAIN;
$max_tokens = ($mode === 'astro') ? 2200 : 3000;
foreach ($chain as $model) {
    list($reading, $err, $code) = ask_model($model, $openrouter_key, $prompt, $data_url, $max_tokens);
    if ($reading !== null) {
        break;
    }
    log_error($model, $code, $err);
    if ($code === 429) {
        sleep(5); // brief pause before the next free model
    }
}
if ($reading === null) {
    // One last try on the router after a longer pause.
    sleep(15);
    list($reading, $err, $code) = ask_model($chain[0], $openrouter_key, $prompt, $data_url, $max_tokens);
    if ($reading === null) {
        log_error($chain[0] . ' (retry)', $code, $err);
    }
}
if ($reading === null) {
    fail(502, 'The reading service is busy right now — please try again in a minute.');
}

require_once __DIR__ . '/vedic.php';
echo json_encode(array(
    'reading' => $reading,
    'chart' => ($mode !== 'palm') ? vedic_chart($nadi_dob, $astro_time, $astro_coords) : null,
));
