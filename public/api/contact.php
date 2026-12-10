<?php
declare(strict_types=1);

/**
 * Endpoint del modulo contatti.
 * Riceve una POST (JSON oppure form-encoded) e invia l'email tramite Resend.
 *
 * La configurazione si legge in quest'ordine:
 *   1) file locale NON versionato (consigliato su Plesk, non viene toccato dai deploy):
 *        - <document root>/../api-config.local.php   (fuori dalla document root)
 *        - api/config.local.php                      (accanto a questo script)
 *   2) variabili d'ambiente (vedi .env / .env.example).
 *
 * Chiavi richieste: RESEND_API_KEY, MAIL_FROM, CONTACT_TO.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/** Ritorna JSON ed esce. */
function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Legge una variabile d'ambiente con fallback. */
function env(string $key, string $default = ''): string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? '';
    }
    return $value !== '' ? (string) $value : $default;
}

/** Conta i caratteri (usa mbstring se disponibile, altrimenti fallback). */
function char_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

/**
 * Limita gli invii per IP: al massimo $max in $window secondi.
 * Restituisce true se la richiesta è consentita.
 * Se la cartella temporanea non è scrivibile non blocca (fail-open).
 */
function throttle_allow(string $ip, int $max = 5, int $window = 600): bool
{
    if ($ip === '') {
        return true;
    }

    $file = sys_get_temp_dir() . '/3mt-contact-' . hash('sha256', $ip);
    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        return true;
    }

    $allowed = true;
    if (flock($handle, LOCK_EX)) {
        $now = time();
        $hits = json_decode((string) stream_get_contents($handle), true);
        $hits = is_array($hits) ? $hits : [];
        $hits = array_values(array_filter(
            $hits,
            static fn ($t): bool => is_int($t) && $t > $now - $window,
        ));

        if (count($hits) >= $max) {
            $allowed = false;
        } else {
            $hits[] = $now;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($hits));
            fflush($handle);
        }

        flock($handle, LOCK_UN);
    }

    fclose($handle);
    return $allowed;
}

/**
 * Invia un'email con l'API di Resend.
 * Restituisce [status HTTP, corpo della risposta]; status 0 = errore di rete.
 */
function resend_send(string $apiKey, array $payload, string $url): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return [0, 'Impossibile serializzare la richiesta.'];
    }

    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return [0, $error !== '' ? $error : 'Connessione a Resend non riuscita.'];
        }
        return [$status, (string) $body];
    }

    // Fallback se l'estensione curl non è disponibile.
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $json,
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) {
        return [0, 'Connessione a Resend non riuscita.'];
    }

    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
            $status = (int) $match[1];
        }
    }
    return [$status, (string) $body];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Metodo non consentito.']);
}

// --- Configurazione --------------------------------------------------------
// Priorità: 1) file locale non versionato  2) variabili d'ambiente.
$localConfig = [];
foreach ([
    dirname(__DIR__, 2) . '/api-config.local.php', // fuori dalla document root (consigliato)
    __DIR__ . '/config.local.php',                 // accanto a questo script
] as $localFile) {
    if (is_file($localFile)) {
        $loaded = require $localFile;
        if (is_array($loaded)) {
            $localConfig = $loaded;
            break;
        }
    }
}

/** Legge la configurazione locale o, in mancanza, le variabili d'ambiente. */
function cfg(string $key, string $default = ''): string
{
    global $localConfig;
    $value = $localConfig[$key] ?? env($key, '');
    return $value !== '' ? (string) $value : $default;
}

$apiKey     = cfg('RESEND_API_KEY');
$apiUrl     = cfg('RESEND_API_URL', 'https://api.resend.com/emails'); // override solo per test
$mailFrom   = cfg('MAIL_FROM');
$mailFromNm = cfg('MAIL_FROM_NAME', '3 Man’s Tour');
$mailTo     = cfg('CONTACT_TO');

// --- Lettura input ---------------------------------------------------------
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (str_contains($contentType, 'application/json')) {
    $data = json_decode((string) file_get_contents('php://input'), true) ?: [];
} else {
    $data = $_POST;
}

$name     = trim((string) ($data['name'] ?? ''));
$email    = trim((string) ($data['email'] ?? ''));
$subject  = trim((string) ($data['subject'] ?? ''));
$message  = trim((string) ($data['message'] ?? ''));
$honeypot = trim((string) ($data['cf_hp'] ?? ''));

// Antispam: se l'honeypot è compilato, è un bot. Fingiamo successo.
if ($honeypot !== '') {
    respond(200, ['ok' => true]);
}

// --- Validazione -----------------------------------------------------------
$subject = str_replace(["\r", "\n"], ' ', $subject);

$errors = [];
if ($name === '' || char_length($name) > 120) {
    $errors[] = 'Inserisci un nome valido.';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Inserisci un indirizzo email valido.';
}
if ($subject === '' || char_length($subject) > 200) {
    $errors[] = 'Inserisci un oggetto valido.';
}
if ($message === '' || char_length($message) > 5000) {
    $errors[] = 'Inserisci un messaggio valido (max 5000 caratteri).';
}
if ($errors) {
    respond(422, ['ok' => false, 'error' => implode(' ', $errors)]);
}

// --- Configurazione mancante -----------------------------------------------
if ($apiKey === '' || $mailFrom === '' || $mailTo === '') {
    error_log('[contact] Resend non configurato. Da ' . $email . ' — ' . $subject);
    respond(500, [
        'ok' => false,
        'error' => 'Il modulo non è ancora configurato per l\'invio. Riprova più tardi.',
    ]);
}
if (!filter_var($mailFrom, FILTER_VALIDATE_EMAIL)) {
    error_log('[contact] MAIL_FROM non valido: ' . $mailFrom);
    respond(500, ['ok' => false, 'error' => 'Configurazione del modulo non valida.']);
}

// --- Antiflood -------------------------------------------------------------
if (!throttle_allow((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
    respond(429, [
        'ok' => false,
        'error' => 'Hai inviato troppi messaggi. Riprova tra qualche minuto.',
    ]);
}

// --- Invio -----------------------------------------------------------------
$body =
    "Nuovo messaggio dal modulo contatti\n\n" .
    "Nome: {$name}\n" .
    "Email: {$email}\n" .
    "Oggetto: {$subject}\n\n" .
    "Messaggio:\n{$message}\n";

$payload = [
    'from' => sprintf('%s <%s>', $mailFromNm, $mailFrom),
    'to' => [$mailTo],
    'reply_to' => $email,
    'subject' => '[Sito] ' . $subject,
    'text' => $body,
];

[$status, $response] = resend_send($apiKey, $payload, $apiUrl);

if ($status >= 200 && $status < 300) {
    respond(200, ['ok' => true]);
}

$decoded = json_decode($response, true);
$detail = is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])
    ? $decoded['message']
    : substr($response, 0, 500);

error_log('[contact] Resend HTTP ' . $status . ': ' . $detail);
respond(500, ['ok' => false, 'error' => 'Invio non riuscito. Riprova più tardi.']);
