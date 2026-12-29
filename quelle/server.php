<?php
/*
 * Familienzentrale: Kalender, Einkauf, Essen, Aufgaben und Packlisten für die Familie
 * Eine einzige Datei. Alle Daten liegen im Unterordner "daten" (wird beim ersten Start angelegt).
 * Neue Version: nur diese index.php ersetzen, den Ordner "daten" nicht anfassen.
 */
declare(strict_types=1);
const FZ_VERSION = '@@VERSION@@';
const FZ_ORDNER = __DIR__ . '/daten';
const FZ_SAMMLUNGEN = ['pers', 'term', 'eink', 'essen', 'aufg', 'reise', 'pack', 'vorl'];
date_default_timezone_set('Europe/Vienna');
ini_set('display_errors', '0');

/* ---------- Speicher ---------- */
function fz_lesen(string $name): ?array {
    $f = FZ_ORDNER . "/$name.php";
    if (!is_file($f)) return null;
    $s = (string) file_get_contents($f);
    $p = strpos($s, "\n");
    $d = $p === false ? null : json_decode(substr($s, $p + 1), true);
    if (!is_array($d)) fz_fehler(500, "Die Datei daten/$name.php ist beschädigt. Im Ordner „daten“ liegen tägliche Sicherungen.");
    return $d;
}
function fz_schreiben(string $name, array $d): void {
    $f = FZ_ORDNER . "/$name.php";
    // JSON_HEX_TAG: Im gespeicherten Text kann nie PHP-Code stehen
    $j = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp.php';
    $inhalt = "<?php http_response_code(404); exit; ?>\n" . $j;
    if ($j === false || @file_put_contents($tmp, $inhalt) !== strlen($inhalt)) {
        @unlink($tmp);
        fz_fehler(500, 'Speichern nicht möglich. Bitte prüfen, ob auf dem Webspace noch Platz ist und PHP im Ordner schreiben darf.');
    }
    if ($name === 'familie' && is_file($f)) {
        $s = FZ_ORDNER . '/sicherung-' . date('Y-m-d') . '.php';
        if (!is_file($s)) {
            @copy($f, $s);
            $alle = glob(FZ_ORDNER . '/sicherung-*.php') ?: [];
            sort($alle);
            foreach (array_slice($alle, 0, -14) as $alt) @unlink($alt);
        }
    }
    if (!@rename($tmp, $f)) { @unlink($tmp); fz_fehler(500, 'Speichern nicht möglich.'); }
}
function fz_sperre() {
    if (!is_dir(FZ_ORDNER)) {
        if (!@mkdir(FZ_ORDNER, 0755)) fz_fehler(500, 'Der Ordner „daten“ konnte nicht angelegt werden. Bitte leg ihn im File Manager neben der index.php selbst an und lade neu.');
        @file_put_contents(FZ_ORDNER . '/.htaccess', "Require all denied\n");
        @file_put_contents(FZ_ORDNER . '/index.php', '<?php http_response_code(404);');
    }
    $h = @fopen(FZ_ORDNER . '/sperre.php', 'c');
    if (!$h || !flock($h, LOCK_EX)) fz_fehler(500, 'Der Ordner „daten“ ist nicht beschreibbar.');
    return $h;
}
function fz_antwort(array $a, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}
function fz_fehler(int $code, string $text): void { fz_antwort(['fehler' => $text], $code); }
function fz_zufall(int $n = 24): string { return bin2hex(random_bytes($n)); }

/* ---------- Kalenderlogik (gleich wie im Browser) ---------- */
function fz_tag(string $d, int $n): string { return date('Y-m-d', strtotime("$d 12:00:00 " . ($n < 0 ? $n : "+$n") . ' days')); }
function fz_diff(string $a, string $b): int { return (int) round((strtotime("$b 12:00:00") - strtotime("$a 12:00:00")) / 86400); }
function fz_feiertage(int $j): array {
    static $c = [];
    if (isset($c[$j])) return $c[$j];
    $a = $j % 19; $b = intdiv($j, 100); $k = $j % 100;
    $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
    $l = (32 + 2 * ($b % 4) + 2 * intdiv($k, 4) - $h - $k % 4) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $s = $h + $l - 7 * $m + 114;
    $o = sprintf('%04d-%02d-%02d', $j, intdiv($s, 31), $s % 31 + 1);
    return $c[$j] = ["$j-01-01" => 1, "$j-01-06" => 1, fz_tag($o, 1) => 1, "$j-05-01" => 1, fz_tag($o, 39) => 1, fz_tag($o, 50) => 1,
        fz_tag($o, 60) => 1, "$j-08-15" => 1, "$j-10-26" => 1, "$j-11-01" => 1, "$j-12-08" => 1, "$j-12-25" => 1, "$j-12-26" => 1];
}
function fz_frei(string $d, array $ferien): bool {
    if (isset(fz_feiertage((int) substr($d, 0, 4))[$d])) return true;
    foreach ($ferien as $f) if ($d >= $f['d'] && $d <= (($f['bis'] ?? '') ?: $f['d'])) return true;
    return false;
}
function fz_beginnt(array $e, string $s, array $ferien): bool {
    $d = $e['d'] ?? '';
    if ($d === '' || $s < $d) return false;
    $w = $e['w'] ?? '';
    if ($w === '') return $s === $d;
    if (!empty($e['wbis']) && $s > $e['wbis']) return false;
    if (!empty($e['ex'][$s])) return false;
    $wt = (int) date('w', strtotime("$s 12:00:00"));
    if ($w === 'woche' || $w === 'woche2') {
        $tage = !empty($e['wt']) ? array_map('intval', $e['wt']) : [(int) date('w', strtotime("$d 12:00:00"))];
        if (!in_array($wt, $tage, true)) return false;
        if ($w === 'woche2') {
            $mo = fn($x) => fz_tag($x, -(((int) date('w', strtotime("$x 12:00:00")) + 6) % 7));
            if ((intdiv(fz_diff($mo($d), $mo($s)), 7)) % 2 !== 0) return false;
        }
    } elseif ($w === 'monat' || $w === 'jahr') {
        if ($w === 'jahr' && substr($s, 5, 2) !== substr($d, 5, 2)) return false;
        $max = (int) date('t', strtotime("$s 12:00:00"));
        if ((int) substr($s, 8, 2) !== min((int) substr($d, 8, 2), $max)) return false;
    } elseif ($w !== 'tag') return false;
    if (!empty($e['ff']) && fz_frei($s, $ferien)) return false;
    return true;
}

/* ---------- Kalender-Abo (iCal) ---------- */
function fz_ics_text(string $s): string {
    return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', ''], $s);
}
function fz_ics_zeile(string $z): string {
    $aus = ''; $n = 0;
    foreach (preg_split('//u', $z, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) {
        if ($n + strlen($c) > 73) { $aus .= "\r\n "; $n = 1; }
        $aus .= $c; $n += strlen($c);
    }
    return $aus . "\r\n";
}
function fz_ical(array $d, string $nur): string {
    $pers = $d['pers'] ?? []; $term = $d['term'] ?? [];
    $ferien = array_filter($term, fn($e) => ($e['art'] ?? '') === 'ferien');
    $name = fn($p) => $pers[$p]['n'] ?? (string) $p;
    $z = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Familienzentrale//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'X-WR-CALNAME:' . fz_ics_text('Familie' . ($nur !== '' && isset($pers[$nur]) ? ' ' . $name($nur) : '')), 'X-WR-TIMEZONE:Europe/Vienna', 'REFRESH-INTERVAL;VALUE=DURATION:PT15M', 'X-PUBLISHED-TTL:PT15M',
        'BEGIN:VTIMEZONE', 'TZID:Europe/Vienna', 'BEGIN:DAYLIGHT', 'TZOFFSETFROM:+0100', 'TZOFFSETTO:+0200', 'TZNAME:CEST', 'DTSTART:19700329T020000', 'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', 'END:DAYLIGHT',
        'BEGIN:STANDARD', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100', 'TZNAME:CET', 'DTSTART:19701025T030000', 'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', 'END:STANDARD', 'END:VTIMEZONE'];
    $host = preg_replace('/[^a-z0-9.-]/', '', strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))) ?: 'familienzentrale';
    $ab = fz_tag(date('Y-m-d'), -31); $stempel = gmdate('Ymd\THis\Z');
    foreach ($term as $id => $e) {
        $pp = $e['p'] ?? [];
        if ($nur !== '' && $pp && !in_array($nur, $pp, true)) continue;
        $lang = !empty($e['bis']) ? max(0, fz_diff($e['d'], $e['bis'])) : 0;
        $tage = [];
        if (($e['w'] ?? '') === '') { if (fz_tag($e['d'], $lang) >= $ab) $tage[] = $e['d']; }
        else for ($i = 0; $i < 431; $i++) { $s = fz_tag($ab, $i); if (fz_beginnt($e, $s, $ferien)) $tage[] = $s; }
        foreach ($tage as $s) {
            $wer = $pp ? implode(', ', array_map($name, $pp)) : '';
            $titel = $e['t'] ?? 'Termin';
            if (($e['art'] ?? '') === 'geb') {
                $titel = 'Geburtstag ' . $titel;
                if (!empty($e['gj'])) $titel .= ' (' . ((int) substr($s, 0, 4) - (int) $e['gj']) . ')';
            } elseif ($wer !== '' && $nur === '') $titel = "$wer: $titel";
            $notiz = [];
            if (!empty($e['fahrt'])) {
                $f = $e['f'][$s] ?? [];
                $b = $f['b'] ?? $e['b'] ?? ''; $h = $f['h'] ?? $e['h'] ?? '';
                $notiz[] = 'Bringt: ' . ($b !== '' ? $name($b) : 'offen');
                $notiz[] = 'Holt: ' . ($h !== '' ? $name($h) : 'offen');
            }
            if (!empty($e['notiz'])) $notiz[] = $e['notiz'];
            array_push($z, 'BEGIN:VEVENT', "UID:$id-$s@$host", "DTSTAMP:$stempel");
            $x = str_replace('-', '', $s); $endTag = fz_tag($s, $lang);
            if (empty($e['von'])) {
                array_push($z, "DTSTART;VALUE=DATE:$x", 'DTEND;VALUE=DATE:' . str_replace('-', '', fz_tag($endTag, 1)));
            } else {
                $von = $e['von']; $bis = ($e['ende'] ?? '') ?: '';
                if ($bis === '') { $t = strtotime("$endTag $von:00") + 3600; $endTag = date('Y-m-d', $t); $bis = date('H:i', $t); }
                elseif ($bis <= $von && $endTag === $s) $endTag = fz_tag($s, 1);
                array_push($z, "DTSTART;TZID=Europe/Vienna:{$x}T" . str_replace(':', '', $von) . '00', 'DTEND;TZID=Europe/Vienna:' . str_replace('-', '', $endTag) . 'T' . str_replace(':', '', $bis) . '00');
            }
            $z[] = 'SUMMARY:' . fz_ics_text($titel);
            if (!empty($e['ort'])) $z[] = 'LOCATION:' . fz_ics_text($e['ort']);
            if ($notiz) $z[] = 'DESCRIPTION:' . fz_ics_text(implode("\n", $notiz));
            $z[] = 'END:VEVENT';
        }
    }
    // Eingeplante, noch offene Aufgaben. Liegengebliebenes rutscht wie in der App auf heute.
    $heute = date('Y-m-d');
    foreach ($d['aufg'] ?? [] as $id => $a) {
        $pp = $a['p'] ?? [];
        if (empty($a['d']) || !empty($a['fertig']) || ($nur !== '' && $pp && !in_array($nur, $pp, true))) continue;
        $tage = [];
        if (empty($a['w'])) $tage[] = max($a['d'], $heute);
        else for ($i = 0; $i < 400; $i++) { $s = fz_tag($heute, $i); if (empty($a['e'][$s]) && fz_beginnt($a, $s, $ferien)) $tage[] = $s; }
        foreach ($tage as $s) {
            $x = str_replace('-', '', $s);
            array_push($z, 'BEGIN:VEVENT', "UID:$id-$s@$host", "DTSTAMP:$stempel");
            if (empty($a['von']) || $s !== $a['d'] && empty($a['w'])) array_push($z, "DTSTART;VALUE=DATE:$x", 'DTEND;VALUE=DATE:' . str_replace('-', '', fz_tag($s, 1)));
            else array_push($z, "DTSTART;TZID=Europe/Vienna:{$x}T" . str_replace(':', '', $a['von']) . '00', 'DURATION:PT30M');
            $z[] = 'SUMMARY:' . fz_ics_text('Aufgabe' . ($pp && $nur === '' ? ' ' . implode(', ', array_map($name, $pp)) : '') . ': ' . ($a['t'] ?? ''));
            if (!empty($a['notiz'])) $z[] = 'DESCRIPTION:' . fz_ics_text($a['notiz']);
            array_push($z, 'TRANSP:TRANSPARENT', 'END:VEVENT');
        }
    }
    $z[] = 'END:VCALENDAR';
    return implode('', array_map('fz_ics_zeile', $z));
}

/* ---------- Änderungen anwenden ---------- */
function fz_sauber($v, int $tiefe = 0) {
    if (is_string($v)) return mb_substr($v, 0, 4000);
    if (is_bool($v) || is_int($v) || is_float($v) || $v === null) return $v;
    if (!is_array($v) || $tiefe > 3) return null;
    $a = [];
    foreach (array_slice($v, 0, 1000, true) as $k => $x) $a[is_string($k) ? mb_substr($k, 0, 60) : $k] = fz_sauber($x, $tiefe + 1);
    return $a;
}
function fz_op(array &$d, $o): bool {
    if (!is_array($o)) return false;
    $c = $o['c'] ?? ''; $id = $o['id'] ?? '';
    if (!in_array($c, FZ_SAMMLUNGEN, true) || !is_string($id) || !preg_match('/^[a-z][a-z0-9-]{1,40}$/', $id)) return false;
    if (!empty($o['del'])) { unset($d[$c][$id]); return true; }
    if (!isset($d[$c][$id]) && empty($o['neu'])) return false;
    if (count($d[$c] ?? []) > 5000) return false;
    $x = $d[$c][$id] ?? [];
    foreach ((is_array($o['set'] ?? null) ? $o['set'] : []) as $k => $v) {
        $k = (string) $k;
        if (!preg_match('/^[a-z]{1,10}(\.[a-z0-9][a-z0-9-]{0,39})?$/', $k)) continue;
        $v = fz_sauber($v);
        $t = explode('.', $k);
        if (count($t) === 2) {
            if (!is_array($x[$t[0]] ?? null)) $x[$t[0]] = [];
            if ($v === null) unset($x[$t[0]][$t[1]]); else $x[$t[0]][$t[1]] = $v;
            if (!$x[$t[0]]) unset($x[$t[0]]);
        } elseif ($v === null) unset($x[$k]); else $x[$k] = $v;
    }
    $datum = '/^\d{4}-\d\d-\d\d$/';
    foreach (['d', 'bis', 'wbis'] as $k) if (!empty($x[$k]) && (!is_string($x[$k]) || !preg_match($datum, $x[$k]) || !strtotime($x[$k]))) unset($x[$k]);
    foreach (['von', 'ende'] as $k) if (!empty($x[$k]) && (!is_string($x[$k]) || !preg_match('/^\d\d:\d\d$/', $x[$k]))) unset($x[$k]);
    if ($c === 'term' && empty($x['d'])) return false;
    $d[$c][$id] = $x;
    return true;
}
function fz_aufraeumen(array &$d): void {
    $alt = fz_tag(date('Y-m-d'), -120);
    foreach ($d['aufg'] ?? [] as $id => $a) {
        foreach ($a['e'] ?? [] as $t => $_) if ($t < $alt) unset($d['aufg'][$id]['e'][$t]);
        if (!empty($a['fertig']) && $a['fertig'] < $alt) unset($d['aufg'][$id]);
    }
    $zu = array_filter($d['eink'] ?? [], fn($e) => empty($e['offen']));
    if (count($zu) > 400) {
        uasort($zu, fn($a, $b) => strcmp((string) ($a['am'] ?? ''), (string) ($b['am'] ?? '')));
        foreach (array_slice(array_keys($zu), 0, count($zu) - 400) as $id) unset($d['eink'][$id]);
    }
}
function fz_anfang(): array {
    $d = ['rev' => 1, 'pers' => [], 'term' => [], 'eink' => [], 'essen' => [], 'aufg' => []];
    foreach (@@PERSONEN@@ as $i => $p) $d['pers']['p' . ($i + 1)] = ['n' => $p[0], 'f' => $p[1], 'o' => $i + 1] + ($p[2] ? ['fahr' => 1] : []);
    foreach ([['Weihnachtsferien', '2026-12-24', '2027-01-06'], ['Semesterferien', '2027-02-01', '2027-02-06'], ['Osterferien', '2027-03-20', '2027-03-29'],
        ['Pfingstferien', '2027-05-15', '2027-05-17'], ['Sommerferien', '2027-07-03', '2027-09-05']] as $i => $f)
        $d['term']['ferien-' . ($i + 1)] = ['t' => $f[0], 'art' => 'ferien', 'd' => $f[1], 'bis' => $f[2], 'p' => []];
    return $d;
}

/* ---------- Zugang ---------- */
// Einrichtungscode: entsteht beim allerersten Aufruf und steht nur am Server in daten/einrichtungscode.php
function fz_code(): string {
    $c = fz_lesen('einrichtungscode')['code'] ?? '';
    if ($c === '') { $c = 'familie-' . fz_zufall(4); fz_schreiben('einrichtungscode', ['code' => $c]); }
    return $c;
}
function fz_token_neu(array &$z, string $geraet): string {
    $t = fz_zufall();
    $z['tokens'][hash('sha256', $t)] = ['g' => mb_substr($geraet, 0, 60), 'seit' => date('Y-m-d'), 'zul' => date('Y-m-d')];
    return $t;
}
function fz_versuche(array $z): void {
    if (($z['stopp'] ?? 0) > time()) fz_fehler(429, 'Zu viele falsche Versuche. Bitte in ' . (int) ceil(($z['stopp'] - time()) / 60) . ' Minuten noch einmal probieren.');
}
function fz_falsch(array $z, string $text): void {
    $z['falsch'] = ($z['falsch'] ?? 0) + 1;
    if ($z['falsch'] >= 10) { $z['falsch'] = 0; $z['stopp'] = time() + 600; }
    fz_schreiben('zugang', $z);
    usleep(400000);
    fz_fehler(403, $text);
}

/* ---------- Updates aus der GitHub-Ablage ---------- */
const FZ_ABLAGE = 'https://raw.githubusercontent.com/Herr2Bert/Familienzentrale/main/';
const FZ_ABLAGE_PRIVAT = 'https://api.github.com/repos/Herr2Bert/Familienzentrale/contents/';
/* Mit Schlüssel geht es auch, wenn die Ablage privat ist. Der Schlüssel verlässt den Server nur in Richtung GitHub. */
function fz_ablage(string $pfad, string $gh = ''): string {
    $u = ($gh === '' ? FZ_ABLAGE : FZ_ABLAGE_PRIVAT) . $pfad; $code = 0;
    if (!function_exists('curl_init')) fz_fehler(500, 'Auf dem Server fehlt cURL, deshalb geht das Update hier nicht.');
    $c = curl_init($u);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 25, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Familienzentrale']);
    if ($gh !== '') curl_setopt($c, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $gh, 'Accept: application/vnd.github.raw+json', 'X-GitHub-Api-Version: 2022-11-28']);
    $t = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($code === 404 && $gh === '') fz_fehler(502, 'Die GitHub-Ablage ist privat. Bitte trag einen Schlüssel ein.');
    if ($code === 401) fz_fehler(502, 'GitHub nimmt den Schlüssel nicht an. Er ist abgelaufen oder unvollständig kopiert.');
    if ($gh !== '' && ($code === 403 || $code === 404)) fz_fehler(502, 'Der Schlüssel darf die Ablage „Familienzentrale“ nicht lesen. Bitte bei GitHub die Ablage auswählen und „Contents“ auf „Read-only“ stellen.');
    if ($code !== 200 || !is_string($t)) fz_fehler(502, 'Die Updates sind gerade nicht erreichbar. Bitte später noch einmal probieren.');
    return $t;
}
function fz_neueste(string $gh = ''): array {
    $v = json_decode(fz_ablage('version.json', $gh), true);
    if (!is_array($v) || !preg_match('/^\d{1,3}(\.\d{1,3}){1,3}$/', (string) ($v['version'] ?? '')) || !preg_match('/^[0-9a-f]{64}$/', (string) ($v['sha256'] ?? ''))) fz_fehler(502, 'Die Angaben zur neuen Version sind unvollständig.');
    $neu = array_slice(array_map(fn($x) => mb_substr((string) $x, 0, 200), array_filter(is_array($v['neu'] ?? null) ? $v['neu'] : [], 'is_string')), 0, 12);
    return ['version' => $v['version'], 'sha256' => $v['sha256'], 'neu' => $neu];
}
function fz_code_pruefen(string $code): void {
    if (strpos($code, "<?php\n") !== 0 || strlen($code) < 50000) fz_fehler(502, 'Die neue Version ist unvollständig. Es wurde nichts geändert.');
    if (function_exists('token_get_all')) { try { token_get_all($code, TOKEN_PARSE); } catch (Throwable $e) { fz_fehler(502, 'Die neue Version ist fehlerhaft. Es wurde nichts geändert.'); } }
}
function fz_einspielen(string $code): void {
    $tmp = __FILE__ . '.' . bin2hex(random_bytes(4)) . '.neu';
    if (@file_put_contents($tmp, $code) !== strlen($code) || !@rename($tmp, __FILE__)) { @unlink($tmp); fz_fehler(500, 'Die neue Version konnte nicht gespeichert werden. Es wurde nichts geändert.'); }
    if (function_exists('opcache_invalidate')) @opcache_invalidate(__FILE__, true);
}

/* ---------- Google Kalender (nur lesen, über die Privatadresse im iCal-Format) ---------- */
const FZ_GOOGLE = 'https://calendar.google.com/calendar/ical/';
function fz_google_adresse(string $u): string {
    return preg_match('#^\s*(?:https|webcal)://(?:calendar|www)\.google\.com/calendar/ical/([^/?\#\s]+)/([^/?\#\s]+)/basic\.ics\s*$#i', $u, $m) ? "$m[1]/$m[2]/basic.ics" : '';
}
function fz_google_holen(string $a): array {
    $u = FZ_GOOGLE . $a; $code = 0; $t = '';
    if (function_exists('curl_init')) {
        $c = curl_init($u);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 15, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Familienzentrale']);
        $t = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    } else {
        $t = @file_get_contents($u, false, stream_context_create(['http' => ['timeout' => 15, 'follow_location' => 0, 'ignore_errors' => true, 'user_agent' => 'Familienzentrale']]));
        if (isset($http_response_header[0]) && preg_match('/ (\d{3})/', $http_response_header[0], $m)) $code = (int) $m[1];
    }
    if ($code === 404 || $code === 403) return ['fehler' => 'Google kennt diese Adresse nicht (mehr). Bitte die Privatadresse neu kopieren.'];
    if (!is_string($t) || $code !== 200 || strpos($t, 'BEGIN:VCALENDAR') === false) return ['fehler' => 'Google Kalender ist gerade nicht erreichbar.'];
    return fz_ics_lesen($t, fz_tag(date('Y-m-d'), -62), fz_tag(date('Y-m-d'), 400));
}
function fz_ics_zeit(string $v, string $p): array {
    $utc = new DateTimeZone('UTC');
    if (preg_match('/^\d{8}$/', $v)) return [new DateTimeImmutable($v . ' 00:00:00', $utc), true];
    if (!preg_match('/^(\d{8})T(\d{6})(Z?)$/', $v, $m)) return [null, false];
    $z = new DateTimeZone('Europe/Vienna');
    if ($m[3]) $z = $utc;
    elseif (preg_match('/;TZID="?([^";:]+)/i', $p, $q)) { try { $z = new DateTimeZone($q[1]); } catch (Throwable $e) { } }
    return [new DateTimeImmutable("$m[1]T$m[2]", $z), false];
}
function fz_serie(DateTimeImmutable $s, string $regel, int $ab, int $bis): array {
    $r = [];
    foreach (explode(';', strtoupper($regel)) as $x) { $x = explode('=', $x, 2); if (isset($x[1])) $r[$x[0]] = $x[1]; }
    $f = $r['FREQ'] ?? ''; $iv = max(1, (int) ($r['INTERVAL'] ?? 1)); $max = (int) ($r['COUNT'] ?? 0); $ende = null;
    if (!empty($r['UNTIL'])) $ende = strlen($r['UNTIL']) === 8 ? new DateTimeImmutable($r['UNTIL'] . ' 23:59:59', $s->getTimezone()) : fz_ics_zeit($r['UNTIL'], '')[0];
    $wt = ['MO' => 0, 'TU' => 1, 'WE' => 2, 'TH' => 3, 'FR' => 4, 'SA' => 5, 'SU' => 6]; $tage = [];
    foreach (explode(',', $r['BYDAY'] ?? '') as $x) if (preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $x, $m)) $tage[] = [(int) ($m[1] ?? 0), $wt[$m[2]]];
    $zahl = fn($k) => isset($r[$k]) ? array_map('intval', explode(',', $r[$k])) : [];
    $mt = $zahl('BYMONTHDAY'); $mo = $zahl('BYMONTH'); $sp = $zahl('BYSETPOS');
    $w = fn($d) => (int) $d->format('N') - 1; $aus = []; $n = 0;
    $monat = function ($d) use ($tage, $mt, $s, $w) {
        $l = (int) $d->format('t'); $e = (int) $d->format('j') - 1; $d = $d->modify("-$e days"); $k = [];
        for ($i = 1; $i <= $l; $i++) {
            $x = $d->modify('+' . ($i - 1) . ' days');
            if ($mt && !in_array($i, $mt, true) && !in_array($i - $l - 1, $mt, true)) continue;
            if ($tage) {
                $ok = false;
                foreach ($tage as [$o, $t]) if ($w($x) === $t && ($o === 0 || $o === intdiv($i - 1, 7) + 1 || $o === -intdiv($l - $i, 7) - 1)) $ok = true;
                if (!$ok) continue;
            } elseif (!$mt && $i !== (int) $s->format('j')) continue;
            $k[] = $x;
        }
        return $k;
    };
    $erster = $s->modify('-' . ((int) $s->format('j') - 1) . ' days');
    for ($i = 0; $i < 20000; $i++) {
        $j = $i * $iv;
        if ($f === 'DAILY') {
            $a = $s->modify("+$j days"); $k = [$a];
            if ($tage && !in_array($w($a), array_column($tage, 1), true) || $mo && !in_array((int) $a->format('n'), $mo, true) || $mt && !in_array((int) $a->format('j'), $mt, true)) $k = [];
        } elseif ($f === 'WEEKLY') {
            $st = $wt[$r['WKST'] ?? 'MO'] ?? 0; $a = $s->modify('-' . (($w($s) - $st + 7) % 7) . ' days')->modify('+' . ($j * 7) . ' days'); $k = [];
            foreach ($tage ?: [[0, $w($s)]] as [, $t]) $k[] = $a->modify('+' . (($t - $st + 7) % 7) . ' days');
            if ($mo) $k = array_filter($k, fn($x) => in_array((int) $x->format('n'), $mo, true));
        } elseif ($f === 'MONTHLY') {
            $a = $erster->modify("+$j months"); $k = $mo && !in_array((int) $a->format('n'), $mo, true) ? [] : $monat($a);
        } elseif ($f === 'YEARLY') {
            $a = $erster->modify("+$j years"); $k = [];
            foreach ($mo ?: [(int) $s->format('n')] as $m) $k = array_merge($k, $monat($a->setDate((int) $a->format('Y'), $m, 1)));
        } else return [$s];
        usort($k, fn($x, $y) => $x <=> $y);
        if ($sp) { $l = count($k); $k = array_values(array_filter($k, fn($x, $q) => in_array($q + 1, $sp, true) || in_array($q - $l, $sp, true), ARRAY_FILTER_USE_BOTH)); }
        foreach ($k as $x) {
            if ($x < $s) continue;
            if ($ende && $x > $ende) return $aus;
            $n++;
            if ($x->getTimestamp() >= $ab && $x->getTimestamp() <= $bis) $aus[] = $x;
            if ($max && $n >= $max) return $aus;
        }
        if ($a->getTimestamp() > $bis + 32 * 86400) break;
    }
    return $aus;
}
function fz_ics_lesen(string $ics, string $von, string $bis): array {
    $text = fn($s) => mb_substr(trim(preg_replace('/\s+/u', ' ', str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], [' ', ' ', ',', ';', '\\'], $s)) ?? ''), 0, 200);
    $alle = []; $e = null; $tief = 0; $name = '';
    foreach (preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $ics)) as $z) {
        if ($z === 'BEGIN:VEVENT') { $e = ['ex' => [], 'rd' => []]; $tief = 0; continue; }
        if ($e === null) { if (strpos($z, 'X-WR-CALNAME:') === 0) $name = $text(substr($z, 13)); continue; }
        if ($z === 'END:VEVENT') { if (isset($e['s'])) $alle[] = $e; $e = null; continue; }
        if (strpos($z, 'BEGIN:') === 0) { $tief++; continue; }
        if (strpos($z, 'END:') === 0) { $tief--; continue; }
        if ($tief || !preg_match('/^([\w-]+)((?:;[\w-]+=(?:"[^"]*"|[^:;"]*))*):(.*)$/s', $z, $m)) continue;
        [, $k, $p, $v] = $m;
        switch (strtoupper($k)) {
            case 'DTSTART': [$e['s'], $e['tag']] = fz_ics_zeit($v, $p); break;
            case 'DTEND': $e['e'] = fz_ics_zeit($v, $p)[0]; break;
            case 'DURATION': try { $e['dauer'] = new DateInterval($v); } catch (Throwable $x) { } break;
            case 'RRULE': $e['r'] = $v; break;
            case 'EXDATE': foreach (explode(',', $v) as $x) if ($x = fz_ics_zeit($x, $p)[0]) $e['ex'][$x->getTimestamp()] = 1; break;
            case 'RDATE': foreach (explode(',', $v) as $x) if ($x = fz_ics_zeit($x, $p)[0]) $e['rd'][] = $x; break;
            case 'RECURRENCE-ID': $e['rid'] = fz_ics_zeit($v, $p)[0]; break;
            case 'UID': $e['uid'] = $v; break;
            case 'SUMMARY': $e['t'] = $text($v); break;
            case 'LOCATION': $e['ort'] = $text($v); break;
            case 'STATUS': $e['weg'] = strtoupper($v) === 'CANCELLED'; break;
        }
    }
    $anders = [];
    foreach ($alle as $e) if (!empty($e['rid'])) $anders[$e['uid'] ?? ''][$e['rid']->getTimestamp()] = 1;
    $wien = new DateTimeZone('Europe/Vienna'); $aus = [];
    $ab = strtotime("$von 00:00:00"); $zu = strtotime("$bis 23:59:59");
    foreach ($alle as $e) {
        $s = $e['s']; if (!$s || !empty($e['weg'])) continue;
        $lang = isset($e['e']) ? $e['e']->getTimestamp() - $s->getTimestamp() : (isset($e['dauer']) ? $s->add($e['dauer'])->getTimestamp() - $s->getTimestamp() : ($e['tag'] ? 86400 : 0));
        $lang = max(0, $lang); $uid = $e['uid'] ?? '';
        $st = isset($e['r']) && empty($e['rid']) ? fz_serie($s, $e['r'], $ab - $lang, $zu) : [$s];
        foreach (array_merge($st, $e['rd']) as $x) {
            $ts = $x->getTimestamp();
            if ($ts > $zu || $ts + $lang < $ab || isset($e['ex'][$ts]) || empty($e['rid']) && isset($anders[$uid][$ts])) continue;
            $o = ['u' => substr(md5("$uid|$ts"), 0, 12), 't' => ($e['t'] ?? '') !== '' ? $e['t'] : 'Termin'];
            if ($e['tag']) {
                $o['d'] = $x->format('Y-m-d'); $l = $x->modify('+' . max(0, (int) round($lang / 86400) - 1) . ' days')->format('Y-m-d');
                if ($l > $o['d']) $o['bis'] = $l;
            } else {
                $x = $x->setTimezone($wien); $y = $x->setTimestamp($ts + $lang);
                $o['d'] = $x->format('Y-m-d'); $o['von'] = $x->format('H:i');
                if ($lang) $o['ende'] = $y->format('H:i');
                $l = $y->modify('-1 second')->format('Y-m-d'); if ($lang && $l > $o['d']) $o['bis'] = $l;
            }
            if (!empty($e['ort'])) $o['ort'] = $e['ort'];
            $aus[] = $o;
            if (count($aus) >= 4000) break 2;
        }
    }
    return ['e' => $aus, 'n' => $name];
}
/* Alle verbundenen Kalender zusammenführen. Gemeinsame Termine erscheinen einmal, mit allen Personen. */
function fz_google_termine(array $z, array $x): array {
    $aus = [];
    foreach ($z['google'] ?? [] as $id => $g) foreach ($x[$id]['e'] ?? [] as $e) {
        $k = 'g-' . $e['u']; unset($e['u']);
        if (!isset($aus[$k])) $aus[$k] = $e + ['p' => []];
        if ($g['p'] !== '' && !in_array($g['p'], $aus[$k]['p'], true)) $aus[$k]['p'][] = $g['p'];
    }
    return $aus;
}
function fz_google_liste(array $z, array $x): array {
    $l = [];
    foreach ($z['google'] ?? [] as $id => $g) $l[] = ['id' => $id, 'p' => $g['p'], 'n' => $x[$id]['n'] ?? '', 'anz' => count($x[$id]['e'] ?? []), 'am' => $x[$id]['am'] ?? 0, 'fehler' => $x[$id]['fehler'] ?? ''];
    return $l;
}

/* ---------- Anfragen ---------- */
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store, max-age=0');

if (isset($_GET['api'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fz_fehler(405, 'Nur POST.');
    $was = (string) $_GET['api'];
    $roh = (string) file_get_contents('php://input');
    if (strlen($roh) > 8000000) fz_fehler(413, 'Zu viele Daten auf einmal.');
    $in = json_decode($roh, true);
    if (!is_array($in)) $in = [];
    $sperre = fz_sperre();
    $z = fz_lesen('zugang');
    if ($was === 'status') { if ($z === null) fz_code(); fz_antwort(['da' => $z !== null]); }
    $pw = is_string($in['pw'] ?? null) ? $in['pw'] : '';
    $geraet = is_string($in['g'] ?? null) ? $in['g'] : 'Gerät';
    if ($was === 'start') {
        if ($z !== null) {
            if (isset($z['pw'])) fz_fehler(409, 'Die Familienzentrale ist schon eingerichtet.');
        } else $z = [];
        fz_versuche($z);
        if (!hash_equals(fz_code(), strtolower(trim((string) ($in['code'] ?? ''))))) {
            // noch nichts anlegen, nur bremsen
            usleep(800000);
            fz_fehler(403, 'Der Einrichtungscode stimmt nicht.');
        }
        if (mb_strlen($pw) < 8) fz_fehler(400, 'Bitte nimm mindestens 8 Zeichen.');
        $z = ['pw' => password_hash($pw, PASSWORD_DEFAULT), 'tokens' => [], 'tafel' => fz_zufall(), 'ical' => fz_zufall(16)];
        $t = fz_token_neu($z, $geraet);
        if (fz_lesen('familie') === null) fz_schreiben('familie', fz_anfang());
        fz_schreiben('zugang', $z); @unlink(FZ_ORDNER . '/einrichtungscode.php');
        fz_antwort(['token' => $t]);
    }
    if ($z === null) fz_fehler(401, 'Noch nicht eingerichtet.');
    if ($was === 'login') {
        fz_versuche($z);
        if (!password_verify($pw, $z['pw'])) fz_falsch($z, 'Das Passwort stimmt nicht.');
        $z['falsch'] = 0;
        $t = fz_token_neu($z, $geraet);
        fz_schreiben('zugang', $z);
        fz_antwort(['token' => $t]);
    }
    $tok = (string) ($_SERVER['HTTP_X_FAMILIE'] ?? '');
    $h = hash('sha256', $tok);
    $tafel = $tok !== '' && hash_equals($z['tafel'], $tok);
    if (!$tafel && !isset($z['tokens'][$h])) fz_fehler(401, 'Bitte neu anmelden.');
    if (!$tafel && $z['tokens'][$h]['zul'] !== date('Y-m-d')) {
        $z['tokens'][$h]['zul'] = date('Y-m-d');
        $alt = fz_tag(date('Y-m-d'), -365);
        $z['tokens'] = array_filter($z['tokens'], fn($x) => $x['zul'] >= $alt);
        fz_schreiben('zugang', $z);
    }
    if ($was === 'sync') {
        $d = fz_lesen('familie') ?? fz_anfang();
        $neu = false;
        foreach (array_slice(is_array($in['ops'] ?? null) ? $in['ops'] : [], 0, 500) as $o) $neu = fz_op($d, $o) || $neu;
        if ($neu) { $d['rev'] = max($d['rev'] + 1, (int) (microtime(true) * 1000)); fz_aufraeumen($d); fz_schreiben('familie', $d); }
        $a = ['rev' => $d['rev'], 'v' => FZ_VERSION] + (isset($d['reise']) ? [] : ['erst' => 1]);
        fz_antwort(($in['rev'] ?? 0) === $d['rev'] ? $a : $a + ['d' => $d]);
    }
    if ($was === 'extern') {
        $x = fz_lesen('google') ?? []; $holen = [];
        foreach ($z['google'] ?? [] as $id => $g) if (($x[$id]['versuch'] ?? 0) < time() - 600) { $holen[$id] = $g['a']; $x[$id]['versuch'] = time(); }
        if ($holen) {
            fz_schreiben('google', $x); fclose($sperre);   // während des Abrufs niemanden aufhalten
            $neu = array_map('fz_google_holen', $holen);
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? [];
            foreach ($neu as $id => $n) $x[$id] = isset($n['fehler']) ? ['fehler' => $n['fehler']] + ($x[$id] ?? []) : $n + ['am' => time(), 'versuch' => $x[$id]['versuch'] ?? time()];
            fz_schreiben('google', array_intersect_key($x, $z['google'] ?? []));
        }
        $t = fz_google_termine($z, $x); $rev = md5((string) json_encode($t));
        fz_antwort(['rev' => $rev] + (($in['rev'] ?? '') === $rev ? [] : ['e' => (object) $t]));
    }
    if ($tafel) fz_fehler(403, 'Das geht nur auf einem angemeldeten Gerät, nicht über den Dashboard-Link.');
    if ($was === 'links' || $was === 'linkneu') {
        if ($was === 'linkneu') {
            if (($in['was'] ?? '') === 'tafel') $z['tafel'] = fz_zufall();
            if (($in['was'] ?? '') === 'ical') $z['ical'] = fz_zufall(16);
            fz_schreiben('zugang', $z);
        }
        fz_antwort(['tafel' => $z['tafel'], 'ical' => $z['ical'], 'geraete' => count($z['tokens']), 'gh' => isset($z['gh'])]);
    }
    if ($was === 'update') {
        $w = (string) ($in['was'] ?? ''); $alt = fz_lesen('vorige');
        if ($w === 'zurueck') {
            if (!isset($alt['c'])) fz_fehler(404, 'Es gibt keine vorige Version.');
            $code = (string) base64_decode((string) $alt['c']); fz_code_pruefen($code); fz_einspielen($code); @unlink(FZ_ORDNER . '/vorige.php');
            fz_antwort(['ok' => 1]);
        }
        if ($w === 'schluessel') {
            $n = trim((string) ($in['s'] ?? ''));
            if ($n !== '') {
                if (!preg_match('/^(github_pat_|ghp_)[A-Za-z0-9_]{20,250}$/', $n)) fz_fehler(400, 'Das ist kein GitHub-Schlüssel. Er beginnt mit github_pat_');
                fclose($sperre); fz_neueste($n); $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? [];
            }
            if ($n === '') unset($z['gh']); else $z['gh'] = $n;
            fz_schreiben('zugang', $z);
            fz_antwort(['ok' => 1]);
        }
        $gh = (string) ($z['gh'] ?? '');
        fclose($sperre); $v = fz_neueste($gh); $da = version_compare($v['version'], FZ_VERSION, '>');
        if ($w !== 'holen') fz_antwort(['da' => $da, 'version' => $v['version'], 'neu' => $v['neu'], 'vorige' => $alt['v'] ?? '']);
        if (!$da) fz_fehler(409, 'Ihr habt schon die neueste Version.');
        $code = fz_ablage("versionen/index-$v[version].php", $gh);
        if (!hash_equals($v['sha256'], hash('sha256', $code)) || strpos($code, "const FZ_VERSION = '$v[version]';") === false) fz_fehler(502, 'Die neue Version passt nicht zu ihrer Prüfsumme. Es wurde nichts geändert.');
        fz_code_pruefen($code);
        $sperre = fz_sperre();
        fz_schreiben('vorige', ['v' => FZ_VERSION, 'c' => base64_encode((string) file_get_contents(__FILE__))]);
        fz_einspielen($code);
        fz_antwort(['ok' => 1, 'version' => $v['version']]);
    }
    if ($was === 'google') {
        $x = fz_lesen('google') ?? [];
        if (($in['was'] ?? '') === 'weg') {
            unset($z['google'][(string) ($in['id'] ?? '')], $x[(string) ($in['id'] ?? '')]);
            fz_schreiben('zugang', $z); fz_schreiben('google', $x);
        }
        if (($in['was'] ?? '') === 'neu') {
            $a = fz_google_adresse((string) ($in['a'] ?? '')); $p = preg_replace('/[^a-z0-9-]/', '', (string) ($in['p'] ?? ''));
            if ($a === '') fz_fehler(400, 'Das ist keine iCal-Adresse von Google Kalender. Sie beginnt mit https://calendar.google.com/calendar/ical/ und endet mit basic.ics.');
            foreach ($z['google'] ?? [] as $g) if ($g['a'] === $a && $g['p'] === $p) fz_fehler(409, 'Dieser Kalender ist hier schon verbunden.');
            if (count($z['google'] ?? []) >= 20) fz_fehler(400, 'Mehr als 20 Kalender gehen nicht.');
            fclose($sperre); $n = fz_google_holen($a);
            if (isset($n['fehler'])) fz_fehler(400, $n['fehler']);
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? []; $id = 'k' . fz_zufall(4);
            $z['google'][$id] = ['p' => $p, 'a' => $a]; $x[$id] = $n + ['am' => time(), 'versuch' => time()];
            fz_schreiben('zugang', $z); fz_schreiben('google', $x);
        }
        fz_antwort(['liste' => fz_google_liste($z, $x)]);
    }
    if ($was === 'ab') { unset($z['tokens'][$h]); fz_schreiben('zugang', $z); fz_antwort(['ok' => 1]); }
    if ($was === 'passwort') {
        fz_versuche($z);
        if (!password_verify((string) ($in['alt'] ?? ''), $z['pw'])) fz_falsch($z, 'Das alte Passwort stimmt nicht.');
        if (mb_strlen($pw) < 8) fz_fehler(400, 'Bitte nimm mindestens 8 Zeichen.');
        $z['pw'] = password_hash($pw, PASSWORD_DEFAULT);
        $z['falsch'] = 0;
        $z['tokens'] = [$h => $z['tokens'][$h]];
        fz_schreiben('zugang', $z);
        fz_antwort(['ok' => 1]);
    }
    if ($was === 'import') {
        $q = $in['d'] ?? null;
        if (!is_array($q) || !is_array($q['pers'] ?? null) || !is_array($q['term'] ?? null)) fz_fehler(400, 'Das ist keine Sicherung der Familienzentrale.');
        $d = array_fill_keys(FZ_SAMMLUNGEN, []);
        foreach (FZ_SAMMLUNGEN as $c) foreach ((is_array($q[$c] ?? null) ? $q[$c] : []) as $id => $x) {
            if (!is_array($x)) continue;
            $x = fz_sauber($x);
            if (fz_op($d, ['c' => $c, 'id' => (string) $id, 'neu' => 1, 'set' => array_filter($x, fn($v) => $v !== null)])) continue;
        }
        if (!$d['pers']) fz_fehler(400, 'In der Sicherung sind keine Personen enthalten.');
        $d['rev'] = (int) (microtime(true) * 1000);
        fz_schreiben('familie', $d);
        fz_antwort(['rev' => $d['rev'], 'v' => FZ_VERSION, 'd' => $d]);
    }
    fz_fehler(404, 'Unbekannte Anfrage.');
}

if (isset($_GET['ical'])) {
    $z = is_dir(FZ_ORDNER) ? fz_lesen('zugang') : null;
    if ($z === null || !hash_equals($z['ical'], (string) $_GET['ical'])) { http_response_code(404); exit('Dieser Kalender-Link gilt nicht mehr.'); }
    header('Content-Type: text/calendar; charset=utf-8');
    echo fz_ical(fz_lesen('familie') ?? [], preg_replace('/[^a-z0-9-]/', '', (string) ($_GET['wer'] ?? '')));
    exit;
}
if (isset($_GET['symbol'])) {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=604800');
    echo base64_decode($_GET['symbol'] === '512' ? '@@ICON512@@' : '@@ICON192@@');
    exit;
}
if (isset($_GET['manifest'])) {
    header('Content-Type: application/manifest+json; charset=utf-8');
    echo json_encode(['id' => './', 'name' => 'Familienzentrale', 'short_name' => 'Familie', 'lang' => 'de-AT', 'start_url' => './', 'scope' => './', 'display' => 'standalone',
        'background_color' => '#eef3f6', 'theme_color' => '#eef3f6',
        'icons' => [['src' => './?symbol=192', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'], ['src' => './?symbol=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'], ['src' => './?symbol=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable']]], JSON_UNESCAPED_SLASHES);
    exit;
}
if (isset($_GET['sw'])) {
    header('Content-Type: text/javascript; charset=utf-8');
    echo "const C='fz-" . FZ_VERSION . "';
self.addEventListener('install',e=>e.waitUntil(caches.open(C).then(c=>c.add(new Request('./',{cache:'reload'}))).then(()=>self.skipWaiting())));
self.addEventListener('activate',e=>e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(x=>x!==C).map(x=>caches.delete(x)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',e=>{if(e.request.mode!=='navigate')return;const u=new URL(e.request.url);if(u.search)return;
 e.respondWith(fetch(e.request).then(r=>{if(r.ok){const k=r.clone();caches.open(C).then(c=>c.put('./',k))}return r}).catch(()=>caches.match('./')))});";
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline' 'self'; style-src 'unsafe-inline'; font-src data:; img-src 'self' data:; connect-src 'self'; manifest-src 'self'; worker-src 'self'; form-action 'none'; base-uri 'none'");
?>
