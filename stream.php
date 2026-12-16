<?php
declare(strict_types=1);

/**
 * Endpoint API per controllare lo streaming verso un server SHOUTcast (v1 / v2 DNAS).
 *
 *   POST ?action=start    avvia lo streaming della playlist hardcodata in $config
 *   POST ?action=stop     ferma lo streaming
 *   GET  ?action=status   stato corrente
 *
 * Autenticazione: header "Authorization: Bearer <TOKEN>"
 * Configurazione: vedi config.php (token_hash, server SHOUTcast, playlist, compressore...)
 *
 * Funzionamento: lo start lancia in background un worker (questo stesso file, in CLI)
 * che apre il socket verso la SOURCE PORT di SHOUTcast (porta di ascolto + 1), esegue
 * l'handshake nativo e inoltra l'MP3 prodotto da ffmpeg.
 *
 * Requisiti: PHP 8+ (con CLI), ffmpeg + libmp3lame, exec()/proc_open() abilitate, ext posix.
 * Esporre l'endpoint SOLO via HTTPS.
 */

// SIGTERM/SIGKILL sono definite solo dall'estensione pcntl: valori di riserva (Linux)
if (!defined('SIGTERM')) define('SIGTERM', 15);
if (!defined('SIGKILL')) define('SIGKILL', 9);

// ===================== CONFIGURAZIONE =====================
// Le impostazioni stanno in config.php (stesso formato: restituisce un array)
$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    $msg = 'config.php non trovato accanto a stream.php';
    if (PHP_SAPI === 'cli') { fwrite(STDERR, $msg . "\n"); exit(1); }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}
$config = require $configFile;
// ==========================================================

function respond(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------- Autenticazione ----------
function authenticate(array $config): void
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');

    if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
        header('WWW-Authenticate: Bearer realm="stream"');
        respond(401, ['ok' => false, 'error' => 'Token mancante']);
    }
    if (!hash_equals(strtolower($config['token_hash']), hash('sha256', $m[1]))) {
        usleep(random_int(200000, 500000)); // rallenta brute force
        respond(403, ['ok' => false, 'error' => 'Token non valido']);
    }
}

// ---------- Stato / processi ----------
function stateFile(array $c): string { return rtrim($c['state_dir'], '/') . '/state.json'; }

function readState(array $c): ?array
{
    $f = stateFile($c);
    if (!is_file($f)) return null;
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

/** Il PID deve essere vivo E deve essere davvero il nostro worker (anti PID riciclato) */
function isWorkerPid(int $pid): bool
{
    if ($pid <= 1 || !posix_kill($pid, 0)) return false;
    $cmd = @file_get_contents("/proc/$pid/cmdline");
    return $cmd !== false && str_contains($cmd, basename(__FILE__)) && str_contains($cmd, 'worker');
}

function isFfmpegPid(int $pid): bool
{
    if ($pid <= 1 || !posix_kill($pid, 0)) return false;
    $cmd = @file_get_contents("/proc/$pid/cmdline");
    return $cmd !== false && str_contains($cmd, 'ffmpeg');
}

function isRunning(?array $state): bool
{
    return $state !== null && isWorkerPid((int)($state['pid'] ?? 0));
}

function ensureStateDir(array $c): void
{
    if (!is_dir($c['state_dir']) && !mkdir($c['state_dir'], 0750, true)) {
        respond(500, ['ok' => false, 'error' => 'Impossibile creare la cartella di stato']);
    }
}

function withLock(array $c, callable $fn): mixed
{
    ensureStateDir($c);
    // Lock con mkdir (atomico). NON si usa flock: il file aperto verrebbe ereditato dal
    // worker lanciato con exec() e il lock resterebbe tenuto finché lo streaming è attivo.
    $lockDir  = rtrim($c['state_dir'], '/') . '/lock.d';
    $acquired = false;
    for ($i = 0; $i < 100; $i++) {            // attende fino a ~10 s
        if (@mkdir($lockDir, 0700)) { $acquired = true; break; }
        clearstatcache(true, $lockDir);
        // lock orfano (richiesta morta): rimosso dopo 60 s
        if (is_dir($lockDir) && time() - (int)@filemtime($lockDir) > 60) {
            @rmdir($lockDir);
            continue;
        }
        usleep(100000);
    }
    if (!$acquired) {
        respond(503, ['ok' => false, 'error' => 'Un\'altra operazione è in corso, riprova tra poco']);
    }
    // exit() dentro respond() salta i blocchi finally: la rimozione va anche allo shutdown
    register_shutdown_function(static fn() => @rmdir($lockDir));
    try {
        return $fn();
    } finally {
        @rmdir($lockDir);
    }
}

function dbg(array $c, string $msg): void
{
    @file_put_contents(rtrim($c['state_dir'], '/') . '/debug.log',
        date('c') . ' [' . getmypid() . '] ' . $msg . "\n", FILE_APPEND);
}

function tailFile(string $f, int $bytes = 600): string
{
    return is_file($f) ? trim(substr((string)file_get_contents($f), -$bytes)) : '';
}

// ---------- Validazione playlist ----------
function validatePlaylist(array $config, mixed $playlist): array
{
    if (!is_array($playlist) || count($playlist) === 0) {
        respond(500, ['ok' => false, 'error' => 'Playlist di configurazione vuota o non valida']);
    }
    if (count($playlist) > $config['max_tracks']) {
        respond(500, ['ok' => false, 'error' => 'Playlist troppo lunga (max ' . $config['max_tracks'] . ')']);
    }
    $base = realpath($config['media_dir']);
    if ($base === false) {
        respond(500, ['ok' => false, 'error' => 'media_dir non valida']);
    }

    $allowedExt = ['mp3', 'aac', 'm4a', 'ogg', 'oga', 'opus', 'flac', 'wav'];
    $valid = [];
    foreach ($playlist as $i => $item) {
        if (!is_string($item) || $item === '' || str_contains($item, "\0")) {
            respond(500, ['ok' => false, 'error' => "Playlist: elemento #$i non valido"]);
        }
        $real = realpath($base . '/' . ltrim($item, '/'));
        if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            respond(500, ['ok' => false, 'error' => "File non trovato o non consentito: $item"]);
        }
        if (!in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), $allowedExt, true)) {
            respond(500, ['ok' => false, 'error' => "Estensione non consentita: $item"]);
        }
        $valid[] = $real;
    }
    return $valid;
}

// =====================================================================
//  WORKER (CLI): handshake SHOUTcast nativo + inoltro dell'MP3 di ffmpeg
// =====================================================================
/** Apre il socket verso la source port ed esegue l'handshake. Ritorna il socket o null (con $err). */
function openSourceConnection(array $w, ?string &$err)
{
    $sock = @stream_socket_client("tcp://{$w['host']}:{$w['port']}", $errno, $errstr, 10);
    if (!$sock) {
        $err = "connessione a {$w['host']}:{$w['port']} fallita: $errstr ($errno)";
        return null;
    }

    // Handshake: password -> "OK2" (v2) oppure "OK" (v1)
    stream_set_timeout($sock, 10);
    fwrite($sock, $w['password'] . "\r\n");
    $resp = trim((string)fgets($sock, 1024));
    if (stripos($resp, 'OK') !== 0) {
        fclose($sock);
        $err = "handshake rifiutato dal server (risposta: '$resp'): controlla password, SID e porta source";
        return null;
    }
    // DNAS v2 invia anche "icy-caps:..." + riga vuota: li consumiamo (timeout breve per v1)
    stream_set_timeout($sock, 2);
    for ($i = 0; $i < 10; $i++) {
        $l = fgets($sock, 1024);
        if ($l === false || trim($l) === '') break;
    }
    stream_set_timeout($sock, 60);

    $clean = fn(string $x) => str_replace(["\r", "\n"], ' ', $x);
    fwrite($sock, "icy-name:" . $clean($w['name']) . "\r\n"
                . "icy-genre:" . $clean($w['genre']) . "\r\n"
                . "icy-url:\r\n"
                . "icy-pub:0\r\n"
                . "icy-br:" . (int)$w['bitrate'] . "\r\n"
                . "content-type:audio/mpeg\r\n\r\n");
    return $sock;
}

/**
 * Worker: mantiene lo streaming attivo. Se la connessione cade o ffmpeg termina,
 * si riconnette da solo, senza limite di tentativi (attesa crescente 5s -> 60s).
 * Si ferma solo con ?action=stop, oppure a fine playlist se 'loop' è false.
 */
function runWorker(array $c): never
{
    $dir     = rtrim($c['state_dir'], '/');
    $cfgFile = "$dir/worker.json";
    $w = is_file($cfgFile) ? json_decode((string)file_get_contents($cfgFile), true) : null;
    @unlink($cfgFile); // contiene la password: cancellato subito (resta in memoria)
    if (!is_array($w)) {
        fwrite(STDERR, "Configurazione del worker mancante\n");
        exit(1);
    }

    $log        = function (string $m): void { fwrite(STDERR, date('c') . ' ' . $m . "\n"); };
    $startedAt  = date('c');
    $reconnects = 0;
    $lastError  = null;
    $delay      = 5;
    $everUp     = false;

    $saveState = function (array $extra) use ($c, $w, &$startedAt, &$reconnects, &$lastError): void {
        file_put_contents(stateFile($c), json_encode($extra + [
            'pid'        => getmypid(),
            'started_at' => $startedAt,
            'tracks'     => $w['tracks'],
            'loop'       => $w['loop'],
            'reconnects' => $reconnects,
            'last_error' => $lastError,
        ]), LOCK_EX);
    };

    while (true) {
        // ---- 1) connessione al server ----
        $err  = null;
        $sock = openSourceConnection($w, $err);
        if (!$sock) {
            $lastError = $err;
            $log("$err. Nuovo tentativo tra {$delay}s");
            if ($everUp) $saveState(['connected' => false, 'ffmpeg_pid' => null, 'retry_in' => $delay]);
            sleep($delay);
            $delay = min($delay * 2, 60);
            continue;
        }

        // ---- 2) ffmpeg -> stdout (MP3), senza shell ----
        $cmd = [$w['ffmpeg'], '-hide_banner', '-loglevel', 'warning', '-re'];
        if ($w['loop']) array_push($cmd, '-stream_loop', '-1');
        array_push(
            $cmd, '-f', 'concat', '-safe', '0', '-i', $w['list'],
            '-vn'
        );
        if (!empty($w['filter'])) array_push($cmd, '-af', $w['filter']);   // compressore + limitatore
        array_push(
            $cmd, '-c:a', 'libmp3lame', '-b:a', $w['bitrate'], '-ar', '44100', '-ac', '2',
            '-f', 'mp3', 'pipe:1'
        );
        $proc = proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', "$dir/ffmpeg.log", 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            @fclose($sock);
            $lastError = 'impossibile avviare ffmpeg';
            $log("$lastError. Nuovo tentativo tra {$delay}s");
            if ($everUp) $saveState(['connected' => false, 'ffmpeg_pid' => null, 'retry_in' => $delay]);
            sleep($delay);
            $delay = min($delay * 2, 60);
            continue;
        }
        $ffPid = (int)(proc_get_status($proc)['pid'] ?? 0);

        if ($everUp) $reconnects++;
        $everUp      = true;
        $connectedAt = time();
        $saveState(['connected' => true, 'ffmpeg_pid' => $ffPid, 'connected_since' => date('c')]);
        $log('Connesso e in streaming' . ($reconnects ? " (riconnessione n. $reconnects)" : ''));

        // ---- 3) inoltro dei dati ----
        $out = $pipes[1];
        $ok  = true;
        while ($ok && !feof($out)) {
            $buf = fread($out, 16384);
            if ($buf === false || $buf === '') { usleep(10000); continue; }
            $len = strlen($buf);
            $off = 0;
            while ($off < $len) {
                $n = @fwrite($sock, substr($buf, $off));
                if ($n === false || $n === 0) { $ok = false; break; }
                $off += $n;
            }
        }

        // ---- 4) pulizia della sessione ----
        $exit = null;
        for ($i = 0; $i < 10; $i++) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = $st['exitcode']; break; }
            if (!$ok) break;            // socket perso: ffmpeg va fermato noi
            usleep(200000);
        }
        if ((proc_get_status($proc)['running'] ?? false)) proc_terminate($proc);
        @fclose($out);
        @proc_close($proc);
        @fclose($sock);

        // fine naturale della playlist (solo senza loop): il worker termina
        if ($ok && $exit === 0 && !$w['loop']) {
            $log('Playlist terminata');
            break;
        }

        $lastError = !$ok
            ? 'connessione con il server persa'
            : 'ffmpeg terminato (codice ' . var_export($exit, true) . ') ' . tailFile("$dir/ffmpeg.log", 200);
        // sessione lunga: riparte con attesa breve; sessione brevissima: attesa crescente
        $delay = (time() - $connectedAt >= 30) ? 5 : min($delay * 2, 60);
        $log("$lastError. Riconnessione tra {$delay}s");
        $saveState(['connected' => false, 'ffmpeg_pid' => null, 'retry_in' => $delay]);
        sleep($delay);
    }

    $cur = readState($c);
    if ($cur && (int)($cur['pid'] ?? 0) === getmypid()) @unlink(stateFile($c));
    exit(0);
}

// ---------- Azioni web ----------
/** Pulisce host (toglie http://, porta e slash) e valida la porta source */
function normalizeScConfig(array $c): array
{
    $host = trim((string)$c['sc_host']);
    $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host);  // via "http://"
    $host = preg_replace('#[/:].*$#', '', $host);                  // via ":porta" e "/percorso"
    if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
        respond(500, ['ok' => false, 'error' => 'sc_host non valido: usa solo il nome host, es. sp3.server89.com']);
    }
    $port = (int)$c['sc_source_port'];
    if ($port < 1 || $port > 65535) {
        respond(500, ['ok' => false, 'error' => 'sc_source_port non valida: deve essere un numero (di solito porta di ascolto + 1, es. 8101)']);
    }
    $c['sc_host'] = $host;
    $c['sc_source_port'] = $port;
    return $c;
}

/** Costruisce la catena di filtri ffmpeg (compressore + limitatore) dalla configurazione */
function buildAudioFilter(array $c): ?string
{
    $k = $c['compressor'] ?? [];
    if (empty($k['enabled'])) return null;

    $clamp = fn(float $v, float $min, float $max): float => max($min, min($max, $v));
    $db    = fn(float $d): float => 10 ** ($d / 20);                       // dB -> lineare
    $num   = fn(float $v): string => rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');

    $threshold = $clamp($db((float)($k['threshold'] ?? -18)), 0.000976563, 1.0);
    $ratio     = $clamp((float)($k['ratio']   ?? 3),   1,    20);
    $attack    = $clamp((float)($k['attack']  ?? 20),  0.01, 2000);
    $release   = $clamp((float)($k['release'] ?? 250), 0.01, 9000);
    $knee      = $clamp((float)($k['knee']    ?? 2.8), 1,    8);
    $makeup    = $clamp($db((float)($k['makeup'] ?? 0)), 1, 64);

    $f = sprintf(
        'acompressor=threshold=%s:ratio=%s:attack=%s:release=%s:knee=%s:makeup=%s',
        $num($threshold), $num($ratio), $num($attack), $num($release), $num($knee), $num($makeup)
    );
    if (!empty($k['limiter'])) {
        $limit = $clamp((float)($k['limit'] ?? 0.95), 0.0625, 1.0);
        $f .= ',alimiter=limit=' . $num($limit) . ':level=disabled';
    }
    return $f;
}

function actionStart(array $c): never
{
    $c = normalizeScConfig($c);
    $tracks = validatePlaylist($c, $c['playlist']);
    $loop   = (bool)$c['loop'];
    if (!empty($c['shuffle'])) shuffle($tracks);
    $filter = buildAudioFilter($c);

    withLock($c, function () use ($c, $tracks, $loop, $filter) {
        $state = readState($c);
        if (isRunning($state)) {
            respond(409, ['ok' => false, 'error' => 'Streaming già in corso', 'pid' => $state['pid']]);
        }

        $dir = rtrim($c['state_dir'], '/');

        // playlist per il concat demuxer di ffmpeg
        $lines = array_map(fn(string $p) => "file '" . str_replace("'", "'\\''", $p) . "'", $tracks);
        $listFile = "$dir/playlist.txt";
        file_put_contents($listFile, implode("\n", $lines) . "\n", LOCK_EX);

        // configurazione per il worker (via file 0600: niente password nella command line)
        $pass = $c['sc_password'] . ($c['sc_sid'] !== '' ? ':#' . $c['sc_sid'] : '');
        $cfgFile = "$dir/worker.json";
        touch($cfgFile);
        chmod($cfgFile, 0600);
        file_put_contents($cfgFile, json_encode([
            'host'     => $c['sc_host'],
            'port'     => $c['sc_source_port'],
            'password' => $pass,
            'name'     => $c['stream_name'],
            'genre'    => $c['genre'],
            'bitrate'  => $c['bitrate'],
            'ffmpeg'   => $c['ffmpeg'],
            'list'     => $listFile,
            'loop'     => $loop,
            'tracks'   => count($tracks),
            'filter'   => $filter,
        ]));

        @unlink(stateFile($c));
        @unlink("$dir/worker.log");
        @unlink("$dir/ffmpeg.log");

        $cmd = sprintf(
            'nohup %s %s worker < /dev/null > %s 2>&1 & echo $!',
            escapeshellarg($c['php_cli']),
            escapeshellarg(__FILE__),
            escapeshellarg("$dir/worker.log")
        );
        $out = [];
        exec($cmd, $out);
        $workerPid = (int)($out[0] ?? 0);

        // attende (max ~10 s) che il worker completi handshake e avvii ffmpeg
        $connected = false;
        for ($i = 0; $i < 50; $i++) {
            usleep(200000);
            $s = readState($c);
            if ($s && (int)($s['pid'] ?? 0) === $workerPid) { $connected = true; break; }
            if (!isWorkerPid($workerPid)) break; // il worker è morto
        }
        if ($connected) {
            sleep(1); // ffmpeg potrebbe morire subito (file corrotti, codec mancante)
        }

        $s = readState($c);
        if (!$connected || !isRunning($s)) {
            @unlink($cfgFile);
            if ($workerPid > 1 && isWorkerPid($workerPid)) posix_kill($workerPid, SIGKILL);
            $log = trim(tailFile("$dir/worker.log") . "\n" . tailFile("$dir/ffmpeg.log"));
            $log = str_replace([$pass, rawurlencode($pass)], '***', $log);
            respond(502, ['ok' => false, 'error' => 'Impossibile avviare lo streaming', 'log' => $log]);
        }

        respond(200, ['ok' => true, 'message' => 'Streaming avviato'] + $s);
    });
    exit;
}

/** Cerca TUTTI i nostri processi (worker e ffmpeg), anche se lo state file è andato perso */
function findOurProcesses(array $c): array
{
    $list = rtrim($c['state_dir'], '/') . '/playlist.txt';
    $workers = $ffmpegs = [];
    foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $p) {
        $pid = (int)basename($p);
        if ($pid === getmypid() || $pid === posix_getppid()) continue;
        $cmd = @file_get_contents("$p/cmdline");
        if ($cmd === false || $cmd === '') continue;
        if (str_contains($cmd, basename(__FILE__)) && str_contains($cmd, "\0worker")) {
            $workers[] = $pid;
        } elseif (str_contains($cmd, 'ffmpeg') && str_contains($cmd, $list)) {
            $ffmpegs[] = $pid;
        }
    }
    return [$workers, $ffmpegs];
}

function actionStop(array $c): never
{
    withLock($c, function () use ($c) {
        $state = readState($c);
        dbg($c, 'stop: inizio');
        [$workers, $ffmpegs] = findOurProcesses($c);
        dbg($c, 'stop: scan workers=' . json_encode($workers) . ' ffmpeg=' . json_encode($ffmpegs));

        // aggiunge i PID dello state file (se validi)
        if ($state) {
            if (isWorkerPid((int)($state['pid'] ?? 0)))       $workers[] = (int)$state['pid'];
            if (isFfmpegPid((int)($state['ffmpeg_pid'] ?? 0))) $ffmpegs[] = (int)$state['ffmpeg_pid'];
        }
        $workers = array_values(array_unique($workers));
        $ffmpegs = array_values(array_unique($ffmpegs));

        if (!$workers && !$ffmpegs) {
            @unlink(stateFile($c));
            respond(200, ['ok' => true, 'message' => 'Nessuno streaming attivo', 'found' => ['workers' => [], 'ffmpeg' => []]]);
        }

        $failed = [];
        $send = function (int $pid, int $sig) use (&$failed) {
            if (!posix_kill($pid, $sig)) {
                $failed[$pid] = posix_strerror(posix_get_last_error());
            }
        };

        dbg($c, 'stop: invio SIGTERM a workers=' . json_encode($workers) . ' ffmpeg=' . json_encode($ffmpegs));
        // 1) SIGTERM
        // prima i worker: se morisse prima ffmpeg, il worker lo rilancerebbe (riconnessione automatica)
        foreach ($workers as $pid) $send($pid, SIGTERM);
        foreach ($ffmpegs as $pid) $send($pid, SIGTERM);

        $alive = fn() => array_values(array_filter(
            array_merge($workers, $ffmpegs),
            fn(int $p) => posix_kill($p, 0)
        ));
        for ($i = 0; $i < 50 && $alive(); $i++) usleep(100000);

        // 2) i superstiti: SIGKILL
        foreach ($alive() as $pid) $send($pid, SIGKILL);
        usleep(300000);

        $left = $alive();
        dbg($c, 'stop: fine, rimasti=' . json_encode($left) . ' errori=' . json_encode($failed));
        @unlink(stateFile($c));

        respond($left ? 500 : 200, [
            'ok'            => !$left,
            'message'       => $left ? 'Alcuni processi non si sono fermati' : 'Streaming fermato',
            'stopped'       => ['workers' => $workers, 'ffmpeg' => $ffmpegs],
            'still_running' => $left,
            'kill_errors'   => $failed,
        ]);
    });
    exit;
}

function actionStatus(array $c): never
{
    $state   = readState($c);
    $running = isRunning($state);
    respond(200, ['ok' => true, 'running' => $running] + ($running ? $state : []));
}

// ===================== ENTRY POINT =====================
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === 'worker') runWorker($config);
    fwrite(STDERR, "Uso: questo file è un endpoint web (il worker è avviato da ?action=start)\n");
    exit(1);
}

@mkdir($config['state_dir'], 0750, true);
ini_set('log_errors', '1');
ini_set('error_log', rtrim($config['state_dir'], '/') . '/php-error.log');
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
        echo json_encode(['ok' => false, 'error' => 'Errore fatale PHP', 'detail' => $e['message'], 'line' => $e['line']]);
    }
});

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

authenticate($config);

// Dopo l'autenticazione: ogni errore PHP diventa JSON (mai più risposte vuote)
set_exception_handler(function (Throwable $e): void {
    error_log('stream.php: ' . $e);
    if (!headers_sent()) http_response_code(500);
    echo json_encode([
        'ok'     => false,
        'error'  => 'Errore interno',
        'detail' => get_class($e) . ': ' . $e->getMessage(),
        'line'   => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
});

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($action) {
    case 'start':
        if ($method !== 'POST') respond(405, ['ok' => false, 'error' => 'Usa POST']);
        actionStart($config);
    case 'stop':
        if ($method !== 'POST') respond(405, ['ok' => false, 'error' => 'Usa POST']);
        actionStop($config);
    case 'status':
        actionStatus($config);
    default:
        respond(400, ['ok' => false, 'error' => 'Azione non valida (start | stop | status)']);
}
