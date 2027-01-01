<?php
/**
 * Contact form handler for ntacpa.com.
 *
 * Emails each inquiry to the practice mailbox and stores nothing else. The only
 * thing written to disk is a rate limit counter: a keyed hash of the visitor's
 * IP address and the times of recent attempts, never anything they typed.
 *
 * Settings and the Turnstile secret key live in nta-contact-config.php, outside
 * the web root and outside this repository. See
 * server/nta-contact-config.example.php. Nothing secret belongs in this file.
 */

declare(strict_types=1);

const NAME_MAX = 100;
const EMAIL_MAX = 254;
const MESSAGE_MAX = 5000;
const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

function respond(int $status, string $error = ''): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    exit;
}

/** First nta-contact-config.php found one or two levels above the web root. */
function find_config(): ?string
{
    $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__), '/');
    $candidates = [
        (string) getenv('NTA_CONTACT_CONFIG'),
        dirname($root) . '/nta-contact-config.php',
        dirname($root, 2) . '/nta-contact-config.php',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && @is_file($path)) {
            return $path;
        }
    }
    return null;
}

/** A text field from the POST body. Arrays and invalid UTF-8 count as empty. */
function field(string $key): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || preg_match('//u', $value) !== 1) {
        return '';
    }
    return trim($value);
}

function length(string $value): int
{
    return (int) preg_match_all('/./us', $value);
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $public = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    // Behind the host's own reverse proxy every visitor shows the proxy's
    // address. Trust the forwarded header only in that case.
    if ($public === false || $remote === ($_SERVER['SERVER_ADDR'] ?? null)) {
        $forwarded = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? '');
        if (filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
            return $forwarded;
        }
    }
    return $remote;
}

/** Records this attempt and reports whether the visitor is still under the limit. */
function under_rate_limit(string $dir, string $key, int $max, int $window): bool
{
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        error_log('[contact] rate limit folder cannot be created');
        return false;
    }

    $now = time();
    // Now and then, clear out counters that have aged past the window.
    if (random_int(1, 20) === 1) {
        foreach (glob($dir . '/*.rate') ?: [] as $old) {
            if ((int) @filemtime($old) < $now - $window) {
                @unlink($old);
            }
        }
    }

    $handle = @fopen($dir . '/' . $key . '.rate', 'c+');
    if ($handle === false) {
        error_log('[contact] rate limit file cannot be opened');
        return false;
    }
    flock($handle, LOCK_EX);
    $times = array_filter(
        array_map('intval', explode("\n", (string) stream_get_contents($handle))),
        static fn (int $t): bool => $t > $now - $window
    );
    $allowed = count($times) < $max;
    if ($allowed) {
        $times[] = $now;
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, implode("\n", $times));
    flock($handle, LOCK_UN);
    fclose($handle);
    return $allowed;
}

/** Siteverify's answer for this token, or null if it did not pass. */
function turnstile_result(string $secret, string $token, string $ip, string $url): ?array
{
    $body = http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $ip]);

    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $reply = curl_exec($curl);
    } else {
        $reply = @file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => $body,
            'timeout' => 10,
        ]]));
    }

    $result = is_string($reply) ? json_decode($reply, true) : null;
    return is_array($result) && ($result['success'] ?? false) === true ? $result : null;
}

/**
 * The inquiry's subject line, with the visitor's name cut to 60 characters. The
 * name is already free of control characters. Anything beyond plain ASCII is
 * sent as MIME encoded words of whole UTF-8 characters, folded to stay short.
 */
function inquiry_subject(string $name): string
{
    preg_match('/^.{0,60}/us', $name, $short);
    $subject = 'Website inquiry from ' . trim($short[0]);
    if (preg_match('/[^\x20-\x7E]|=\?/', $subject) !== 1) {
        return $subject;
    }
    preg_match_all('/.{1,10}/us', $subject, $chunks);
    return implode("\r\n ", array_map(
        static fn (string $chunk): string => '=?UTF-8?B?' . base64_encode($chunk) . '?=',
        $chunks[0]
    ));
}

/**
 * Sends one message through a signed in SMTP mailbox over TLS (port 465).
 * Returns an empty string on success, or what failed. Never includes the password.
 */
function smtp_send(array $smtp, string $from, string $to, string $message): string
{
    $socket = @stream_socket_client("ssl://{$smtp['host']}:{$smtp['port']}", $errno, $errstr, 15);
    if ($socket === false) {
        return "connect failed: {$errstr} " . (error_get_last()['message'] ?? '');
    }
    stream_set_timeout($socket, 15);

    // Sends a line, if any, then reads the reply and checks its status code.
    $step = static function (?string $line, string $expect, string $label) use ($socket): string {
        if ($line !== null && @fwrite($socket, $line . "\r\n") === false) {
            return "{$label}: write failed";
        }
        do {
            $reply = fgets($socket, 515);
        } while ($reply !== false && ($reply[3] ?? '') === '-');
        return $reply !== false && strncmp($reply, $expect, 3) === 0
            ? ''
            : "{$label}: " . trim((string) $reply);
    };

    $error = $step(null, '220', 'greeting')
        ?: $step('EHLO ntacpa.com', '250', 'EHLO')
        ?: $step('AUTH LOGIN', '334', 'AUTH')
        ?: $step(base64_encode($smtp['user']), '334', 'username')
        ?: $step(base64_encode($smtp['password']), '235', 'password')
        ?: $step("MAIL FROM:<{$from}>", '250', 'sender')
        ?: $step("RCPT TO:<{$to}>", '250', 'recipient')
        ?: $step('DATA', '354', 'DATA')
        ?: $step($message . "\r\n.", '250', 'message');

    @fwrite($socket, "QUIT\r\n");
    fclose($socket);
    return $error;
}

/**
 * Plain text mail. Every header value here comes from config or a validated
 * address. Uses the SMTP mailbox when the config has one, otherwise PHP mail().
 */
function send_mail(array $config, string $to, string $from, string $subject, string $text, string $replyTo = ''): bool
{
    $headers = [
        'From' => 'NTA website <' . $from . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=utf-8',
        'Content-Transfer-Encoding' => 'base64',
    ];
    if ($replyTo !== '') {
        $headers['Reply-To'] = $replyTo;
    }
    // Base64 lines never start with a dot, so SMTP needs no dot stuffing.
    $body = chunk_split(base64_encode($text));

    $password = (string) ($config['smtp_password'] ?? '');
    if ($password !== '') {
        $message = 'Date: ' . date(DATE_RFC2822) . "\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(16)) . "@ntacpa.com>\r\n"
            . "To: {$to}\r\nSubject: {$subject}\r\n";
        foreach ($headers as $name => $value) {
            $message .= "{$name}: {$value}\r\n";
        }
        $error = smtp_send([
            'host' => (string) ($config['smtp_host'] ?? 'mail.ntacpa.com'),
            'port' => (int) ($config['smtp_port'] ?? 465),
            'user' => (string) ($config['smtp_user'] ?? $from),
            'password' => $password,
        ], $from, $to, $message . "\r\n" . rtrim($body));
        if ($error !== '') {
            error_log('[contact] SMTP ' . $error);
        }
        return $error === '';
    }

    // Some shared hosts refuse the -f sender argument, so try without it too.
    if (@mail($to, $subject, $body, $headers, '-f' . $from) || @mail($to, $subject, $body, $headers)) {
        return true;
    }
    error_log('[contact] mail() failed: ' . (error_get_last()['message'] ?? 'no reason given'));
    return false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'method');
}

// Browsers send Origin on a form post. Refuse posts made from another site.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '') {
    $originHost = (string) parse_url($origin, PHP_URL_HOST);
    $requestHost = (string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (strcasecmp($originHost, $requestHost) !== 0) {
        respond(403, 'origin');
    }
}

$configPath = find_config();
$config = $configPath === null ? null : require $configPath;
$secret = is_array($config) ? (string) ($config['turnstile_secret'] ?? '') : '';
$to = is_array($config) ? (string) ($config['to'] ?? '') : '';
$from = is_array($config) ? (string) ($config['from'] ?? '') : '';

if ($secret === '' || $to === '' || $from === '') {
    error_log('[contact] not configured');
    respond(503, 'unavailable');
}

// Cloudflare's published test secrets accept or reject everything. Refuse them
// unless the config says this is a test.
$testKey = preg_match('/^[123]x0{10,}/', $secret) === 1;
if ($testKey && ($config['allow_test_keys'] ?? false) !== true) {
    error_log('[contact] test secret key in use without allow_test_keys');
    respond(503, 'unavailable');
}

// Hidden trap field. People never see it, so anything in it is a bot. Report
// success so the bot has nothing to adjust to.
if (($_POST['nta_hp'] ?? '') !== '') {
    respond(200);
}

$name = field('name');
$email = field('email');
$message = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], field('message'));

// Control characters, including line breaks, never belong in a name or address.
if ($name === '' || length($name) > NAME_MAX || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
    respond(422, 'name');
}
if (
    strlen($email) > EMAIL_MAX
    || preg_match('/[\x00-\x20\x7F,;:<>()"\\\\]/', $email) === 1
    || filter_var($email, FILTER_VALIDATE_EMAIL) === false
) {
    respond(422, 'email');
}
if ($message === '' || length($message) > MESSAGE_MAX) {
    respond(422, 'message');
}

$ip = client_ip();
$rateDir = (string) ($config['rate_dir'] ?? dirname((string) $configPath) . '/nta-contact-rate');
$allowed = under_rate_limit(
    $rateDir,
    hash_hmac('sha256', $ip, $secret),
    (int) ($config['rate_max'] ?? 5),
    (int) ($config['rate_window'] ?? 3600)
);
if (!$allowed) {
    respond(429, 'rate');
}

$token = field('cf-turnstile-response');
$verifyUrl = (string) ($config['siteverify_url'] ?? SITEVERIFY_URL);
$result = $token === '' || strlen($token) > 2048
    ? null
    : turnstile_result($secret, $token, $ip, $verifyUrl);
if ($result === null) {
    respond(400, 'challenge');
}
// The token must come from this form on this site. Cloudflare's test keys send
// placeholder values, so there is nothing to compare during a test.
$hostnames = (array) ($config['hostnames'] ?? ['ntacpa.com']);
if (
    !$testKey
    && (($result['action'] ?? '') !== 'contact' || !in_array($result['hostname'] ?? '', $hostnames, true))
) {
    error_log('[contact] challenge passed for an unexpected action or hostname');
    respond(400, 'challenge');
}

$text = "Name: {$name}\nEmail: {$email}\n\n{$message}\n";
if (!send_mail($config, $to, $from, inquiry_subject($name), $text, $email)) {
    error_log('[contact] could not send the inquiry');
    respond(500, 'send');
}

// Optional heads up to a second address. It carries nothing the visitor typed.
// Leave alert_to empty to switch it off. A failure here does not fail the form.
$alertTo = (string) ($config['alert_to'] ?? '');
if ($alertTo !== '' && !send_mail($config, $alertTo, $from, 'New website inquiry', "A new website inquiry is waiting in {$to}.\n")) {
    error_log('[contact] could not send the alert');
}

respond(200);
