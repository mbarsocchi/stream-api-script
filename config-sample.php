<?php
declare(strict_types=1);

/**
 * Configurazione di stream.php
 *
 * Contiene password e hash del token: tienilo FUORI dalla webroot se possibile
 * (in tal caso cambia il percorso nel require di stream.php), oppure negane
 * l'accesso dal web server. Permessi consigliati: chmod 640, proprietario = utente PHP.
 *
 * Hash del token API:
 *   TOKEN=$(php -r 'echo bin2hex(random_bytes(32));'); echo $TOKEN
 *   echo -n "$TOKEN" | sha256sum      # <- l'hash va in 'token_hash'
 */

$scPort = (int)(getenv('SC_PORT') ?: 8100);   // porta di ASCOLTO (quella degli ascoltatori)

return [
    // sha256 del token API (NON il token in chiaro)
    'token_hash'     => getenv('STREAM_API_TOKEN_HASH') ?: 'SOSTITUISCI_CON_HASH_SHA256_DEL_TOKEN',

    // Server SHOUTcast
    'sc_host'        => getenv('SC_HOST') ?: 'sp3.server89.com',
    // Porta a cui si collega il SOURCE: di norma porta di ascolto + 1 (es. 8100 -> 8101)
    'sc_source_port' => (int)(getenv('SC_SOURCE_PORT') ?: ($scPort + 1)),
    'sc_password'    => getenv('SC_PASSWORD') ?: 'password_source',
    // SHOUTcast v2 con più stream: stream id (SID). Vuoto per v1 / stream 1
    'sc_sid'         => getenv('SC_SID') ?: '',

    'media_dir'      => getenv('MEDIA_DIR') ?: '/var/media/music',      // solo file qui dentro
    'state_dir'      => getenv('STATE_DIR') ?: '/var/lib/radio-stream', // PID, log: fuori dalla webroot
    'ffmpeg'         => getenv('FFMPEG_BIN') ?: '/usr/bin/ffmpeg',
    'php_cli'        => getenv('PHP_CLI_BIN') ?: '/usr/bin/php',        // binario CLI (non php-fpm)

    'bitrate'        => '128k',
    'stream_name'    => 'Web Radio',
    'genre'          => 'Various',
    'max_tracks'     => 500,

    // ---- PLAYLIST HARDCODATA (percorsi relativi a media_dir) ----
    'playlist'       => [
        'rock/brano1.mp3',
        'rock/brano2.mp3',
        'pop/brano3.mp3',
        'jingle/jingle_radio.mp3',
    ],
    'loop'           => true,
    'shuffle'        => false,

    // ---- COMPRESSORE AUDIO (applicato da ffmpeg prima della codifica MP3) ----
    // Le modifiche hanno effetto al prossimo ?action=start
    'compressor'     => [
        'enabled'   => true,
        'threshold' => -18,    // dB: sopra questo livello il segnale viene compresso (-30 ... -10)
        'ratio'     => 3,      // rapporto di compressione 3:1 (2 = leggero, 4-6 = deciso)
        'attack'    => 20,     // ms: rapidità d'intervento
        'release'   => 250,    // ms: rapidità di rilascio
        'knee'      => 2.8,    // 1..8: morbidezza dell'attacco (più alto = più dolce)
        'makeup'    => 3,      // dB di guadagno dopo la compressione (compensa il volume perso)
        'limiter'   => true,   // limitatore finale anti-clipping
        'limit'     => 0.95,   // tetto del limitatore (0.95 = circa -0.4 dBFS)
    ],
];
