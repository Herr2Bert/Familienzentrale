<?php
/*
 * Familienzentrale: Kalender, Einkauf, Essen, Aufgaben und Packlisten für die Familie
 * Eine einzige Datei. Alle Daten liegen im Unterordner "daten" (wird beim ersten Start angelegt).
 * Neue Version: nur diese index.php ersetzen, den Ordner "daten" nicht anfassen.
 */
declare(strict_types=1);
const FZ_VERSION = '3.1';
const FZ_ORDNER = __DIR__ . '/daten';
const FZ_SAMMLUNGEN = ['pers', 'term', 'eink', 'essen', 'aufg', 'reise', 'pack', 'vorl', 'muell', 'ausg', 'opt'];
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
    if ($c === 'ausg' && (empty($x['d']) || !is_numeric($x['s'] ?? null))) return false;
    $d[$c][$id] = $x;
    return true;
}
function fz_aufraeumen(array &$d): void {
    $alt = fz_tag(date('Y-m-d'), -120);
    foreach ($d['aufg'] ?? [] as $id => $a) {
        foreach ($a['e'] ?? [] as $t => $_) if ($t < $alt) unset($d['aufg'][$id]['e'][$t]);
        if (!empty($a['fertig']) && $a['fertig'] < $alt) unset($d['aufg'][$id]);
    }
    foreach ($d['muell'] ?? [] as $id => $m) foreach (['x', 'ex', 'raus'] as $k) {
        foreach ($m[$k] ?? [] as $t => $_) if ($t < $alt) unset($d['muell'][$id][$k][$t]);
        if (isset($d['muell'][$id][$k]) && !$d['muell'][$id][$k]) unset($d['muell'][$id][$k]);
    }
    $alt2 = fz_tag(date('Y-m-d'), -800);   // alte Rechnungen: Summe bleibt, die einzelnen Zeilen gehen
    foreach ($d['ausg'] ?? [] as $id => $a) if (($a['d'] ?? '') < $alt2 && isset($a['pos'])) unset($d['ausg'][$id]['pos']);
    $vorbei = fz_tag(date('Y-m-d'), -3);
    foreach ($d['eink'] ?? [] as $id => $e) foreach (is_array($e['akt'] ?? null) ? $e['akt'] : [] as $k => $x) if ((string) ($x['bis'] ?? '') < $vorbei) {
        unset($d['eink'][$id]['akt'][$k]);
        if (!$d['eink'][$id]['akt']) unset($d['eink'][$id]['akt']);
    }
    $zu = array_filter($d['eink'] ?? [], fn($e) => empty($e['offen']));
    if (count($zu) > 400) {
        uasort($zu, fn($a, $b) => strcmp((string) ($a['am'] ?? ''), (string) ($b['am'] ?? '')));
        foreach (array_slice(array_keys($zu), 0, count($zu) - 400) as $id) unset($d['eink'][$id]);
    }
}
function fz_anfang(): array {
    $d = ['rev' => 1, 'pers' => [], 'term' => [], 'eink' => [], 'essen' => [], 'aufg' => []];
    foreach ([['Ich','#8ec5ee',true]] as $i => $p) $d['pers']['p' . ($i + 1)] = ['n' => $p[0], 'f' => $p[1], 'o' => $i + 1] + ($p[2] ? ['fahr' => 1] : []);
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
function fz_ablage(string $pfad, string $gh = '', int $lang = 25): string {
    $u = ($gh === '' ? FZ_ABLAGE : FZ_ABLAGE_PRIVAT) . $pfad; $code = 0;
    if (!function_exists('curl_init')) fz_fehler(500, 'Auf dem Server fehlt cURL, deshalb geht das Update hier nicht.');
    $c = curl_init($u);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => $lang, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Familienzentrale']);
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
    // Was die Familienzentrale selbst nach Google geschrieben hat, nicht noch einmal anzeigen
    $alle = array_filter($alle, fn($e) => !preg_match('/^fa[0-9a-f]{32}@google\.com$/', $e['uid'] ?? ''));
    return ['e' => fz_termine_bauen($alle, $von, $bis), 'n' => $name];
}
function fz_termine_bauen(array $alle, string $von, string $bis): array {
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
            $o = ['u' => substr(md5(($e['mu'] ?? $uid) . "|$ts"), 0, 12), 't' => ($e['t'] ?? '') !== '' ? $e['t'] : 'Termin'];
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
            if (isset($e['g'])) {
                $y = $e['rid'] ?? $x; $o['g'] = $e['g'] + (isset($e['g']['r']) ? ['o' => $e['tag'] && empty($e['rid']) || !empty($e['rid']) && $y->format('His e') === '000000 UTC' ? $y->format('Y-m-d') : $y->format('c')] : []);
                if ($e['notiz'] !== '') $o['notiz'] = $e['notiz'];
            }
            $aus[] = $o;
            if (count($aus) >= 4000) break 2;
        }
    }
    return $aus;
}
/* Alle verbundenen Kalender zusammenführen. Gemeinsame Termine erscheinen einmal, mit allen Personen. */
function fz_google_termine(array $z, array $x): array {
    $aus = [];
    foreach ($z['google'] ?? [] as $id => $g) foreach ($x[$id]['e'] ?? [] as $e) {
        $k = 'g-' . $e['u']; unset($e['u']); if (isset($e['g'])) $e['g']['k'] = $id;
        if (!isset($aus[$k])) $aus[$k] = $e + ['p' => []]; elseif (isset($e['g']) && !isset($aus[$k]['g'])) $aus[$k] = $e + $aus[$k];
        if ($g['p'] !== '' && !in_array($g['p'], $aus[$k]['p'], true)) $aus[$k]['p'][] = $g['p'];
    }
    return $aus;
}
function fz_google_liste(array $z, array $x): array {
    $l = [];
    foreach ($z['google'] ?? [] as $id => $g) $l[] = ['id' => $id, 'p' => $g['p'], 'n' => $x[$id]['n'] ?? '', 'anz' => count($x[$id]['e'] ?? []), 'am' => $x[$id]['am'] ?? 0, 'fehler' => $x[$id]['fehler'] ?? ''] + (isset($g['c']) ? ['w' => 1, 'eigen' => $x[$id]['eigen'] ?? 0] : ['c' => rawurldecode(explode('/', $g['a'])[0])]);
    return $l;
}

/* ---------- Google Kalender lesen und schreiben (Dienstkonto) ----------
   Eigene Termine werden in die Kalender der betroffenen Personen gespiegelt. „gsync“ merkt sich je Kalender,
   welcher Termin welcher Eintrag in Google ist (i), was zuletzt gesendet wurde (h) und wie Google es gespeichert hat (s).
   Weicht Google von s ab, hat dort jemand etwas geändert: Das wird übernommen. Ändert sich h, wird gesendet. */
const FZ_GTOKEN = 'https://oauth2.googleapis.com/token';
const FZ_GAPI = 'https://www.googleapis.com/calendar/v3/calendars/';
class FzGoogle extends RuntimeException { }
function fz_http(string $art, string $u, array $kopf, ?string $text): array {
    if (!function_exists('curl_init')) throw new FzGoogle('Auf diesem Server fehlt cURL.', 500);
    $c = curl_init($u);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $art, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $kopf, CURLOPT_USERAGENT => 'Familienzentrale']);
    if ($text !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $text);
    $t = curl_exec($c);
    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), is_string($t) ? $t : ''];
}
function fz_gtoken(array $k, bool $neu = false): string {
    $t = fz_lesen('gtoken');
    if (!$neu && $t && ($t['mail'] ?? '') === $k['mail'] && $t['bis'] > time() + 60) return $t['t'];
    $b = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $x = $b((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $k['kid']])) . '.' . $b((string) json_encode(['iss' => $k['mail'], 'scope' => 'https://www.googleapis.com/auth/calendar.events', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => time() - 10, 'exp' => time() + 3500], JSON_UNESCAPED_SLASHES));
    if (!function_exists('openssl_sign') || !@openssl_sign($x, $u, $k['key'], OPENSSL_ALGO_SHA256)) throw new FzGoogle('Der Schlüssel lässt sich nicht verwenden.', 400);
    [$c, $a] = fz_http('POST', FZ_GTOKEN, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $x . '.' . $b($u)]));
    $j = json_decode($a, true);
    if ($c !== 200 || empty($j['access_token'])) throw new FzGoogle($c >= 400 && $c < 500 ? 'Google nimmt den Schlüssel nicht an. Vielleicht wurde er gelöscht.' : 'Google ist gerade nicht erreichbar.', $c >= 400 && $c < 500 ? 400 : 503);
    fz_schreiben('gtoken', ['mail' => $k['mail'], 't' => $j['access_token'], 'bis' => time() + (int) ($j['expires_in'] ?? 3000)]);
    return $j['access_token'];
}
function fz_gapi(array $k, string $art, string $pfad, ?array $in = null): array {
    for ($i = 0; $i < 2; $i++) {
        [$c, $a] = fz_http($art, FZ_GAPI . $pfad, ['Authorization: Bearer ' . fz_gtoken($k, $i > 0), 'Content-Type: application/json'], $in === null ? null : (string) json_encode($in, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($c !== 401) break;
    }
    $j = json_decode($a, true);
    if ($c >= 200 && $c < 300) return is_array($j) ? $j : [];
    $g = (string) ($j['error']['errors'][0]['reason'] ?? '');
    if ($c === 403 && (strpos($a, 'accessNotConfigured') !== false || strpos($a, 'SERVICE_DISABLED') !== false)) throw new FzGoogle('Im Google-Projekt ist die „Google Calendar API“ noch nicht aktiviert.', 412);
    if ($c === 429 || $c >= 500 || $c === 0 || $c === 403 && stripos($g, 'limit') !== false) throw new FzGoogle('Google ist gerade nicht erreichbar.', 503);
    if ($c === 403) throw new FzGoogle('Google erlaubt das Schreiben nicht. Bitte bei der Freigabe „Änderungen an Terminen vornehmen“ wählen.', 403);
    if ($c === 404 || $c === 410) throw new FzGoogle('Google findet diesen Kalender oder Termin nicht.', 404);
    throw new FzGoogle($c === 409 ? 'Gibt es schon.' : 'Google hat das abgelehnt.', $c);
}
function fz_gliste(array $k, string $kal): array {
    $aus = ['n' => '', 'rolle' => '', 'items' => []]; $s = '';
    $q = http_build_query(['singleEvents' => 'false', 'showDeleted' => 'true', 'maxResults' => 2500, 'timeMin' => gmdate('Y-m-d\TH:i:s\Z', time() - 62 * 86400), 'timeMax' => gmdate('Y-m-d\TH:i:s\Z', time() + 400 * 86400),
        'fields' => 'summary,accessRole,nextPageToken,items(id,iCalUID,status,summary,location,description,start,end,recurrence,recurringEventId,originalStartTime,eventType,organizer(self))']);
    for ($i = 0; $i < 200; $i++) {
        $a = fz_gapi($k, 'GET', rawurlencode($kal) . "/events?$q" . ($s !== '' ? '&pageToken=' . rawurlencode($s) : ''));
        $aus['n'] = (string) ($a['summary'] ?? ''); $aus['rolle'] = (string) ($a['accessRole'] ?? '');
        foreach ($a['items'] ?? [] as $x) if (isset($x['id'])) $aus['items'][$x['id']] = $x;
        $s = (string) ($a['nextPageToken'] ?? '');
        if ($s === '') return $aus;
    }
    throw new FzGoogle('Der Kalender hat zu viele Einträge.', 400);   // lieber gar nichts als nur einen Teil
}
function fz_gdarf(string $rolle): bool { return $rolle === 'owner' || strpos($rolle, 'writer') === 0; }
function fz_gzeit(?array $x): ?DateTimeImmutable {
    if (!empty($x['date'])) return new DateTimeImmutable($x['date'] . ' 00:00:00', new DateTimeZone('UTC'));
    if (empty($x['dateTime'])) return null;
    try { $z = new DateTimeZone($x['timeZone'] ?? 'Europe/Vienna'); } catch (Throwable $e) { $z = new DateTimeZone('Europe/Vienna'); }
    return (new DateTimeImmutable($x['dateTime']))->setTimezone($z);
}
function fz_gnotiz(string $t): string {
    if (preg_match('/<(br|p|b|i|u|a|ul|ol|li|span|div|html-blob)\b/i', $t)) $t = html_entity_decode(strip_tags(preg_replace(['#<br\s*/?>#i', '#</(p|li|div)>#i'], "\n", $t) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(str_replace("\r", '', $t));
}
/* So steht ein Eintrag in Google, in der Schreibweise der Familienzentrale */
function fz_gnorm(array $x): array {
    $s = fz_gzeit($x['start'] ?? null); $e = fz_gzeit($x['end'] ?? null) ?? $s; $rr = '';
    foreach ($x['recurrence'] ?? [] as $r) if (strpos($r, 'RRULE:') === 0) $rr = substr($r, 6);
    $n = ['t' => trim((string) ($x['summary'] ?? '')), 'ort' => trim((string) ($x['location'] ?? '')), 'notiz' => fz_gnotiz((string) ($x['description'] ?? '')), 'rr' => $rr, 'd' => '', 'von' => '', 'bis' => '', 'ende' => ''];
    if (!$s) return $n;
    if (!empty($x['start']['date'])) { $n['d'] = $s->format('Y-m-d'); $l = $e->modify('-1 day')->format('Y-m-d'); }
    else {
        $w = new DateTimeZone('Europe/Vienna'); $s = $s->setTimezone($w); $e = $e->setTimezone($w);
        $n['d'] = $s->format('Y-m-d'); $n['von'] = $s->format('H:i'); $n['ende'] = $e > $s ? $e->format('H:i') : ''; $l = $e->modify('-1 second')->format('Y-m-d');
    }
    if ($l > $n['d']) $n['bis'] = $l;
    return $n;
}
/* Einträge aus Google in die Form bringen, die auch der iCal-Leser liefert */
function fz_gitem(array $x, bool $darf): array {
    $s = fz_gzeit($x['start'] ?? null); $reihe = $x['recurringEventId'] ?? '';
    $a = ['ex' => [], 'rd' => [], 'uid' => $reihe !== '' ? $reihe : $x['id'], 'mu' => $x['iCalUID'] ?? $x['id'], 's' => $s, 'tag' => !empty($x['start']['date']), 't' => mb_substr(trim((string) ($x['summary'] ?? '')), 0, 200), 'ort' => mb_substr(trim((string) ($x['location'] ?? '')), 0, 200), 'weg' => ($x['status'] ?? '') === 'cancelled'];
    if ($e = fz_gzeit($x['end'] ?? null)) $a['e'] = $e;
    if ($reihe !== '') $a['rid'] = fz_gzeit($x['originalStartTime'] ?? null);
    foreach ($x['recurrence'] ?? [] as $r) if (preg_match('/^(RRULE|EXDATE|RDATE)((?:;[^:]*)?):(.*)$/s', $r, $m)) {
        if ($m[1] === 'RRULE') $a['r'] = $m[3];
        else foreach (explode(',', $m[3]) as $v) if ($v = fz_ics_zeit($v, $m[2])[0]) { if ($m[1] === 'EXDATE') $a['ex'][$v->getTimestamp()] = 1; else $a['rd'][] = $v; }
    }
    if ($darf && ($x['eventType'] ?? 'default') === 'default' && !empty($x['organizer']['self'])) {
        $a['g'] = ['i' => $reihe !== '' ? $reihe : $x['id']] + ($reihe !== '' || isset($a['r']) ? ['r' => 1] : []);
        $a['notiz'] = mb_substr(fz_gnotiz((string) ($x['description'] ?? '')), 0, 2000);
    }
    return $a;
}
const FZ_WT = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];
/* Termin der Familienzentrale als Google-Eintrag. $x: Tage, die in Google schon eigene Ausnahmen sind */
function fz_gkoerper(array $e, string $vor, array $pers, array $ferien, array $x): ?array {
    $d = $e['d']; $w = $e['w'] ?? ''; $lang = !empty($e['bis']) ? max(0, fz_diff($d, $e['bis'])) : 0; $von = $e['von'] ?? ''; $rec = [];
    if ($w !== '') {
        $g = $e; unset($g['ex'], $g['ff']);
        for ($i = 0, $s = $d; $i < 800 && !fz_beginnt($g, $s, []); $i++) $s = fz_tag($s, 1);
        if ($i >= 800) return null;
        $d = $s; $t = (int) substr($e['d'], 8, 2); $klemm = $t > 28 ? ';BYMONTHDAY=' . implode(',', range(28, $t)) . ';BYSETPOS=-1' : '';
        $by = implode(',', array_map(fn($n) => FZ_WT[(int) $n % 7], !empty($e['wt']) ? $e['wt'] : [date('w', strtotime("$e[d] 12:00:00"))]));
        $r = ['tag' => 'FREQ=DAILY', 'woche' => "FREQ=WEEKLY;BYDAY=$by", 'woche2' => "FREQ=WEEKLY;INTERVAL=2;WKST=MO;BYDAY=$by", 'monat' => 'FREQ=MONTHLY' . $klemm, 'jahr' => 'FREQ=YEARLY' . (substr($e['d'], 5) === '02-29' ? ';BYMONTH=2' . $klemm : '')][$w] ?? null;
        if ($r === null) return null;
        if (!empty($e['wbis'])) $r .= ';UNTIL=' . ($von === '' ? str_replace('-', '', $e['wbis']) : gmdate('Ymd\THis\Z', strtotime("$e[wbis] 23:59:59")));
        $rec[] = "RRULE:$r";
        if (!empty($e['ex']) || !empty($e['ff'])) {
            $zu = min($e['wbis'] ?? '9999', ((int) date('Y') + 1) . '-12-31');
            for ($i = 0, $s = $d; $i < 4000 && $s <= $zu; $i++, $s = fz_tag($s, 1)) if (empty($x[$s]) && fz_beginnt($g, $s, []) && !fz_beginnt($e, $s, $ferien))
                $rec[] = 'EXDATE;' . ($von === '' ? 'VALUE=DATE:' : 'TZID=Europe/Vienna:') . str_replace('-', '', $s) . ($von === '' ? '' : 'T' . str_replace(':', '', $von) . '00');
        }
    }
    $l = fz_tag($d, $lang);
    if ($von === '') { $s = ['date' => $d, 'dateTime' => null, 'timeZone' => null]; $z = ['date' => fz_tag($l, 1), 'dateTime' => null, 'timeZone' => null]; }
    else {
        $b = ($e['ende'] ?? '') ?: '';
        if ($b === '') { $t = strtotime("$l $von:00") + 3600; $l = date('Y-m-d', $t); $b = date('H:i', $t); } elseif ($b <= $von && $l === $d || $b === '00:00') $l = fz_tag($l, 1);
        $s = ['date' => null, 'dateTime' => date('c', strtotime("$d $von:00")), 'timeZone' => 'Europe/Vienna']; $z = ['date' => null, 'dateTime' => date('c', strtotime("$l $b:00")), 'timeZone' => 'Europe/Vienna'];
    }
    return ['summary' => $vor . ($e['t'] ?? 'Termin'), 'location' => (string) ($e['ort'] ?? ''), 'description' => trim(fz_gfahrt($e, $pers) . ($e['notiz'] ?? '')), 'start' => $s, 'end' => $z, 'recurrence' => $rec];
}
function fz_gfahrt(array $e, array $pers): string {
    if (empty($e['fahrt'])) return '';
    $f = ($e['w'] ?? '') === '' ? ($e['f'][$e['d']] ?? []) : []; $n = fn($k) => ($p = $f[$k] ?? $e[$k] ?? '') !== '' ? ($pers[$p]['n'] ?? $p) : 'offen';
    return 'Bringt: ' . $n('b') . "\nHolt: " . $n('h') . "\n";
}
/* Wiederholung aus Google übersetzen; null, wenn die Familienzentrale sie nicht abbilden kann */
function fz_grr(string $rr, array $n): ?array {
    if ($rr === '') return ['w' => null, 'wt' => null, 'wbis' => null, 'ff' => null];
    $r = []; foreach (explode(';', strtoupper($rr)) as $x) { $x = explode('=', $x, 2); $r[$x[0]] = $x[1] ?? ''; }
    $f = $r['FREQ'] ?? ''; $iv = (int) ($r['INTERVAL'] ?? 1); $tg = (int) substr($n['d'], 8, 2); $aus = ['w' => null, 'wt' => null, 'wbis' => null];
    if (array_diff(array_keys($r), ['FREQ', 'INTERVAL', 'WKST', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'BYSETPOS', 'UNTIL', 'COUNT'])) return null;
    $klemm = $tg > 28 ? ($r['BYMONTHDAY'] ?? '') === implode(',', range(28, $tg)) && ($r['BYSETPOS'] ?? '') === '-1' : (!isset($r['BYSETPOS']) && ($r['BYMONTHDAY'] ?? "$tg") === "$tg");
    if ($f === 'DAILY' && $iv === 1 && !isset($r['BYDAY']) && !isset($r['BYMONTHDAY']) && !isset($r['BYMONTH'])) $aus['w'] = 'tag';
    elseif ($f === 'WEEKLY' && ($iv === 1 || $iv === 2) && !isset($r['BYMONTH'])) {
        $wt = [];
        foreach (isset($r['BYDAY']) ? explode(',', $r['BYDAY']) : [FZ_WT[(int) date('w', strtotime("$n[d] 12:00:00"))]] as $t) { $i = array_search($t, FZ_WT, true); if ($i === false) return null; $wt[] = $i; }
        if ($iv === 2 && ($r['WKST'] ?? 'MO') !== 'MO' && in_array(0, $wt, true)) return null;
        sort($wt); $aus['w'] = $iv === 2 ? 'woche2' : 'woche'; $aus['wt'] = $wt;
    } elseif ($f === 'MONTHLY' && $iv === 1 && !isset($r['BYDAY']) && !isset($r['BYMONTH']) && $klemm) $aus['w'] = 'monat';
    elseif ($f === 'YEARLY' && $iv === 1 && !isset($r['BYDAY']) && (int) ($r['BYMONTH'] ?? substr($n['d'], 5, 2)) === (int) substr($n['d'], 5, 2) && ($klemm || !isset($r['BYMONTHDAY']) && substr($n['d'], 5) !== '02-29')) $aus['w'] = 'jahr';
    else return null;
    $w = new DateTimeZone('Europe/Vienna');
    if (!empty($r['COUNT'])) { $l = fz_serie(new DateTimeImmutable("$n[d] " . ($n['von'] ?: '00:00'), $w), $rr, 0, time() + 3650 * 86400); $aus['wbis'] = $l ? end($l)->format('Y-m-d') : $n['d']; }
    if (!empty($r['UNTIL'])) {
        if (strlen($r['UNTIL']) === 8) $u = DateTimeImmutable::createFromFormat('!Ymd', $r['UNTIL'], $w); else { $u = fz_ics_zeit($r['UNTIL'], '')[0]; $u = $u ? $u->setTimezone($w) : null; if ($u && $n['von'] !== '' && $u->format('H:i') < $n['von']) $u = $u->modify('-1 day'); }
        if (!$u) return null;
        $aus['wbis'] = max($n['d'], $u->format('Y-m-d'));
    }
    return $aus;
}
/* In welche Kalender gehört ein Termin? Wer keinen eigenen hat, landet mit Namen im Kalender für alle */
function fz_gziele(array $e, array $kal, array $pers): array {
    $da = array_keys(array_filter($pers, fn($x) => empty($x['weg']))); $p = array_values(array_filter($e['p'] ?? [], fn($x) => isset($pers[$x])));
    $je = []; $alle = null; foreach ($kal as $k => $g) if ($g['p'] === '') $alle = $alle ?? $k; else $je[$g['p']] = $je[$g['p']] ?? $k;
    if (!$p || count($da) > 1 && !array_diff($da, $p)) return $alle !== null ? [$alle => ''] : array_fill_keys(array_values($je), '');
    $z = []; $ohne = false;
    foreach ($p as $x) if (isset($je[$x])) $z[$je[$x]] = ''; else $ohne = true;
    if ($ohne && $alle !== null) $z[$alle] = implode(', ', array_map(fn($x) => $pers[$x]['n'] ?? $x, $p)) . ': ';
    return $z;
}
function fz_gid(string $k, string $kal, string $id): string { return 'fa' . md5("$k|$kal|$id"); }
/* Unterschiede aus Google in den Termin übernehmen */
function fz_gueber(array $e, array $s, array $n, string $vor): ?array {
    $set = []; $leer = fn($v) => $v === '' ? null : $v;
    if ($n['t'] !== $s['t'] && $n['t'] !== '') $set['t'] = $vor !== '' && strpos($n['t'], $vor) === 0 && $n['t'] !== $vor ? substr($n['t'], strlen($vor)) : $n['t'];
    if ($n['ort'] !== $s['ort']) $set['ort'] = $leer($n['ort']);
    if ($n['notiz'] !== $s['notiz']) $set['notiz'] = $leer(trim(preg_replace('/^Bringt: [^\n]*(\nHolt: [^\n]*)?\n?/u', '', $n['notiz']) ?? ''));
    if ([$n['d'], $n['von'], $n['bis'], $n['ende']] !== [$s['d'], $s['von'], $s['bis'], $s['ende']]) $set += ['d' => $n['d'], 'von' => $leer($n['von']), 'bis' => $leer($n['bis']), 'ende' => $leer($n['ende'])];
    if ($n['rr'] !== $s['rr'] || isset($set['d']) && $n['rr'] !== '' && $n['d'] !== $s['d']) { $r = fz_grr($n['rr'], $n); if ($r === null) return null; $set += $r + ['d' => $n['d']]; }
    return $set;
}
function fz_ghash(?array $b): string { return $b === null ? '' : md5((string) json_encode($b)); }

/* Der eigentliche Abgleich. Rückgabe: geändert, noch Arbeit übrig, gerade belegt */
function fz_gabgleich(array $z, bool $sofort = true): array {
    $r = ['d' => false, 'rest' => false, 'warte' => false]; $K = $z['gkonto'] ?? null;
    $kal = array_filter($z['google'] ?? [], fn($g) => isset($g['c']));
    if (!$K || !$kal) return $r;
    $lauf = @fopen(FZ_ORDNER . '/gsperre.php', 'c');
    if (!$lauf || !flock($lauf, LOCK_EX | LOCK_NB)) return ['warte' => true] + $r;
    @set_time_limit(120); ignore_user_abort(true); $start = microtime(true); $los = time();
    // Zwischendurch nur kurz fragen, ob sich etwas getan hat. Alle zehn Minuten wird trotzdem alles verglichen.
    $puls = fz_lesen('gpuls') ?? []; @touch(FZ_ORDNER . '/gpuls.php');
    if (!$sofort && ($puls['am'] ?? 0) > $los - 600 && ($puls['kal'] ?? '') === implode(',', array_keys($kal)) && ($puls['rev'] ?? 0) === (fz_lesen('familie')['rev'] ?? 1)) {
        try {
            $da = false; $q = http_build_query(['updatedMin' => gmdate('Y-m-d\TH:i:s\Z', $puls['am'] - 20), 'showDeleted' => 'true', 'maxResults' => 1, 'fields' => 'items(id),nextPageToken']);
            foreach ($kal as $g) { $a = fz_gapi($K, 'GET', rawurlencode($g['c']) . "/events?$q"); if (!empty($a['items']) || !empty($a['nextPageToken'])) { $da = true; break; } }
            if (!$da) return $r;
        } catch (FzGoogle $e) { }
    }
    $st = fz_lesen('gsync') ?? []; $L = []; $F = []; $fund = []; $fehlt = 0;
    foreach ($kal as $k => $g) {
        try {
            $L[$k] = fz_gliste($K, $g['c']);
            // Nicht in der Liste heißt nicht gelöscht: Es kann auch außerhalb des Zeitraums liegen
            foreach ($st[$k]['m'] ?? [] as $t => $m) {
                if (!empty($m['weg']) || !empty($m['alt'])) continue;
                $x = $L[$k]['items'][$m['i']] ?? null;
                if (!$x) { try { $x = fz_gapi($K, 'GET', rawurlencode($g['c']) . '/events/' . rawurlencode($m['i'])); if (($x['status'] ?? '') !== 'cancelled') $st[$k]['m'][$t]['alt'] = 1; } catch (FzGoogle $e) { if ($e->getCode() !== 404) throw $e; $x = ['status' => 'cancelled']; } }
                $fund[$k][$t] = $x; if (($x['status'] ?? '') === 'cancelled') $fehlt++;
            }
        } catch (FzGoogle $e) { unset($L[$k], $fund[$k]); $F[$k] = $e->getCode() === 404 ? 'Der Kalender ist nicht mehr für die Familienzentrale freigegeben.' : $e->getMessage(); }
    }
    $sperre = fz_sperre(); $d = fz_lesen('familie');
    if (!$d) { fclose($sperre); return $r; }
    $z = fz_lesen('zugang') ?? $z; $kal = array_filter($z['google'] ?? [], fn($g) => isset($g['c'])); $L = array_intersect_key($L, $kal); $st = array_intersect_key($st, $kal);
    $pers = $d['pers'] ?? []; $neu = false; $op = function (string $id, ?array $set, bool $an = false) use (&$d, &$neu) { $neu = fz_op($d, $set === null ? ['c' => 'term', 'id' => $id, 'del' => 1] : ['c' => 'term', 'id' => $id, 'set' => $set] + ($an ? ['neu' => 1] : [])) || $neu; };
    $ferien = fn() => array_filter($d['term'] ?? [], fn($e) => ($e['art'] ?? '') === 'ferien');
    $koerper = fn(array $e, string $vor, array $m) => fz_gkoerper($e, $vor, $pers, $ferien(), $m['x'] ?? []);
    if ($fehlt > 20) { foreach ($fund as $k => $f) if (array_filter($f, fn($x) => ($x['status'] ?? '') === 'cancelled')) $F[$k] = "In Google fehlen auf einmal $fehlt Termine. Zur Sicherheit wurde hier nichts gelöscht."; }
    // 1. Was wurde in Google geändert?
    foreach ($L as $k => $l) {
        $rueck = []; foreach ($st[$k]['m'] ?? [] as $t => $m) $rueck[$m['i']] = $t;
        foreach ($fund[$k] ?? [] as $t => $x) {
            $m = &$st[$k]['m'][$t]; $e = $d['term'][$t] ?? null;
            if (($x['status'] ?? '') === 'cancelled') {
                if (!$e) { unset($m, $st[$k]['m'][$t]); continue; }
                if ($fehlt > 20) { unset($m); continue; }
                $wo = 0; foreach ($st as $q) if (isset($q['m'][$t]) && empty($q['m'][$t]['weg'])) $wo++;
                $p = $e['p'] ?? []; $ich = $kal[$k]['p'];
                if ($wo > 1 || !empty($e['r'])) { $m['weg'] = 1; if ($ich !== '' && count($p) > 1 && in_array($ich, $p, true)) $op($t, ['p' => array_values(array_diff($p, [$ich]))]); }
                else { $op($t, null); unset($m, $st[$k]['m'][$t]); continue; }
                unset($m); continue;
            }
            if (!$e) { unset($m); continue; }
            $n = fz_gnorm($x);
            if ($n !== $m['s']) {
                if (!empty($e['r'])) { $m['h'] = ''; $m['s'] = $n; unset($m); continue; }
                $offen = fz_ghash($koerper($e, $m['v'], $m)) !== $m['h'];
                $set = fz_gueber($e, $m['s'], $n, $m['v']);
                if ($set === null) { foreach ($st as $kk => $_) if ($kk === $k) unset($st[$kk]['m'][$t]); unset($m, $rueck[$x['id']]); $op($t, null); continue; }
                if ($set) $op($t, $set);
                $m['s'] = $n; if (!$offen) $m['h'] = fz_ghash($koerper($d['term'][$t], $m['v'], $m));
            }
            unset($m);
        }
        // Einzelne Tage einer Serie, die in Google gelöscht oder geändert wurden
        foreach ($l['items'] as $x) {
            $t = $rueck[$x['recurringEventId'] ?? ''] ?? null; $e = $t === null ? null : ($d['term'][$t] ?? null);
            if (!$e || isset($rueck[$x['id']]) || !isset($st[$k]['m'][$t]) || empty($e['w'])) continue;
            $o = fz_gzeit($x['originalStartTime'] ?? null); if (!$o) continue;
            $o = (!empty($x['originalStartTime']['date']) ? $o : $o->setTimezone(new DateTimeZone('Europe/Vienna')))->format('Y-m-d');
            if (!empty($st[$k]['m'][$t]['x'][$o])) continue;
            if (($x['status'] ?? '') === 'cancelled') { if (empty($e['ex'][$o])) $op($t, ["ex.$o" => 1]); $st[$k]['m'][$t]['x'][$o] = 1; continue; }
            $n = fz_gnorm($x); $s = $st[$k]['m'][$t]['s'];
            if ([$n['t'], $n['ort'], $n['notiz'], $n['von'], $n['ende'], $n['d']] === [$s['t'], $s['ort'], $s['notiz'], $s['von'], $s['ende'], $o]) continue;
            $v = $st[$k]['m'][$t]['v']; $id = 't' . substr(md5($x['id']), 0, 14); $f = $e['f'][$o] ?? [];
            $set = ['t' => $e['t'] ?? 'Termin', 'd' => $n['d'], 'von' => $n['von'] ?: null, 'ende' => $n['ende'] ?: null, 'bis' => $n['bis'] ?: null, 'ort' => $e['ort'] ?? null, 'notiz' => $e['notiz'] ?? null, 'p' => $e['p'] ?? null, 'fahrt' => $e['fahrt'] ?? null, 'b' => $f['b'] ?? $e['b'] ?? null, 'h' => $f['h'] ?? $e['h'] ?? null];
            $set = array_diff_key(fz_gueber($e, ['rr' => '', 'd' => $n['d'], 'von' => $n['von'], 'bis' => $n['bis'], 'ende' => $n['ende']] + $s, ['rr' => ''] + $n, $v) ?? [], ['w' => 1]) + $set;
            $op($t, ["ex.$o" => 1]); $op($id, $set, true); $st[$k]['m'][$t]['x'][$o] = 1;
            $m = ['i' => $x['id'], 'inst' => 1, 's' => $n, 'v' => $v]; $m['h'] = fz_ghash($koerper($d['term'][$id], $v, $m)); $st[$k]['m'][$id] = $m; $rueck[$x['id']] = $id;
        }
    }
    if ($neu) { $d['rev'] = max($d['rev'] + 1, (int) (microtime(true) * 1000)); fz_schreiben('familie', $d); $r['d'] = true; }
    fz_schreiben('gsync', $st); fclose($sperre);
    // 2. Was ist hier neu oder anders?
    $heute = date('Y-m-d'); $fe = $ferien(); $tun = []; $soll = [];
    foreach ($d['term'] ?? [] as $t => $e) {
        if (($e['art'] ?? '') !== '' || empty($e['d'])) continue;
        foreach (fz_gziele($e, $kal, $pers) as $k => $vor) {
            if (!isset($L[$k])) continue;
            $soll[$k][$t] = 1; $m = $st[$k]['m'][$t] ?? null;
            if (!empty($m['weg'])) continue;
            if (!$m && (($e['w'] ?? '') === '' ? max($e['d'], $e['bis'] ?? '') < $heute : ($e['wbis'] ?? '9999') < $heute)) continue;
            $b = fz_gkoerper($e, $vor, $pers, $fe, $m['x'] ?? []); $h = fz_ghash($b);
            if ($b === null || ($m['h'] ?? null) === $h || ($st[$k]['f'][$t] ?? '') === $h) continue;
            if ($m && !empty($m['inst']) && $b['recurrence']) { $tun[] = [$k, $t, 'weg', null, '', '']; $m = null; }
            $tun[] = [$k, $t, $m ? 'aendern' : 'neu', $b, $h, $vor];
        }
    }
    foreach ($L as $k => $_) foreach ($st[$k]['m'] ?? [] as $t => $m) if (!isset($soll[$k][$t])) { if (!empty($m['weg'])) unset($st[$k]['m'][$t]); else $tun[] = [$k, $t, 'weg', null, '', '']; }
    $tot = [];
    foreach ($tun as $nr => [$k, $t, $was, $b, $h, $vor]) {
        if ($nr >= 60 || microtime(true) - $start > 40) { $r['rest'] = true; break; }
        if (isset($F[$k])) continue;
        $c = rawurlencode($kal[$k]['c']) . '/events'; $m = $st[$k]['m'][$t] ?? null;
        $ohne = fn($b) => ['start' => array_filter($b['start']), 'end' => array_filter($b['end'])] + array_filter($b);
        try {
            if ($was === 'weg') { try { fz_gapi($K, 'DELETE', "$c/" . rawurlencode($m['i'])); } catch (FzGoogle $e) { if ($e->getCode() !== 404) throw $e; } $tot[$k][$m['i']] = 1; unset($st[$k]['m'][$t]); continue; }
            if ($was === 'neu') {
                $i = fz_gid($k, $kal[$k]['c'], $t);
                try { $a = fz_gapi($K, 'POST', $c, ['id' => $i] + $ohne($b)); }
                catch (FzGoogle $e) { if ($e->getCode() !== 409) throw $e; $a = fz_gapi($K, 'PATCH', "$c/$i", ['status' => 'confirmed'] + $b); }
                $m = ['i' => $i];
            } else { if (!empty($m['inst'])) unset($b['recurrence']); $a = fz_gapi($K, 'PATCH', "$c/" . rawurlencode($m['i']), $b); unset($m['alt']); }
            $m['h'] = $h; $m['v'] = $vor; $m['s'] = fz_gnorm($a); $st[$k]['m'][$t] = $m; unset($st[$k]['f'][$t]);
            $L[$k]['items'][$m['i']] = $a + ['id' => $m['i']];
        } catch (FzGoogle $e) {
            if (in_array($e->getCode(), [503, 412, 403], true)) { $F[$k] = $e->getMessage(); $r['rest'] = false; }
            elseif ($e->getCode() === 404) unset($st[$k]['m'][$t]);
            else { $st[$k]['f'][$t] = $h; $F[$k] = 'Ein Termin ließ sich nicht übertragen: ' . ($d['term'][$t]['t'] ?? ''); }
        }
    }
    // 3. Alles andere aus Google anzeigen
    $fertig = [];
    foreach ($L as $k => $l) {
        $eigen = $tot[$k] ?? []; foreach ($st[$k]['m'] ?? [] as $t => $m) $eigen[$m['i']] = 1;
        foreach ($d['term'] ?? [] as $t => $e) $eigen[fz_gid($k, $kal[$k]['c'], $t)] = 1;
        $X = []; foreach ($l['items'] as $x) if (!isset($eigen[$x['id']]) && !isset($eigen[$x['recurringEventId'] ?? '']) && ($x['eventType'] ?? '') !== 'workingLocation') $X[] = fz_gitem($x, fz_gdarf($l['rolle']));
        $fertig[$k] = ['e' => fz_termine_bauen($X, fz_tag($heute, -62), fz_tag($heute, 400)), 'n' => $l['n'], 'eigen' => count($st[$k]['m'] ?? []), 'am' => time(), 'versuch' => time()] + (isset($F[$k]) ? ['fehler' => $F[$k]] : []);
    }
    $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? [];
    foreach ($kal as $k => $_) $x[$k] = $fertig[$k] ?? ['fehler' => $F[$k] ?? '', 'versuch' => time()] + ($x[$k] ?? []);
    fz_schreiben('google', array_intersect_key($x, $z['google'] ?? [])); fz_schreiben('gsync', array_intersect_key($st, $z['google'] ?? []));
    fz_schreiben('gpuls', $F || $r['rest'] ? [] : ['am' => $los, 'rev' => $d['rev'], 'kal' => implode(',', array_keys($kal))]);
    fclose($sperre); fclose($lauf);
    return $r;
}
/* Einen Termin, der in Google entstanden ist, dort ändern oder löschen */
function fz_gtermin(array $z, array $in): void {
    $g = $z['google'][(string) ($in['k'] ?? '')] ?? null; $K = $z['gkonto'] ?? null; $i = (string) ($in['i'] ?? ''); $o = (string) ($in['o'] ?? '');
    if (!$K || !isset($g['c']) || !preg_match('/^[A-Za-z0-9_@.-]{4,1100}$/', $i)) fz_fehler(400, 'Diesen Termin kann die Familienzentrale nicht ändern.');
    $c = rawurlencode($g['c']) . '/events/';
    try {
        if ($o !== '') {
            $a = fz_gapi($K, 'GET', $c . rawurlencode($i) . '/instances?originalStart=' . rawurlencode($o));
            $i = (string) ($a['items'][0]['id'] ?? ''); if ($i === '') fz_fehler(404, 'Diesen Tag gibt es in Google nicht mehr.');
        }
        if (($in['was'] ?? '') === 'weg') { try { fz_gapi($K, 'DELETE', $c . rawurlencode($i)); } catch (FzGoogle $e) { if ($e->getCode() !== 404) throw $e; } return; }
        $s = is_array($in['set'] ?? null) ? array_map(fn($v) => is_string($v) ? mb_substr($v, 0, 4000) : '', $in['set']) : []; $b = [];
        foreach (['t' => 'summary', 'ort' => 'location', 'notiz' => 'description'] as $x => $y) if (isset($s[$x])) $b[$y] = $s[$x];
        if (isset($s['d']) || isset($s['von'])) {
            $alt = fz_gapi($K, 'GET', $c . rawurlencode($i)); $n = fz_gnorm($alt); $reihe = !empty($alt['recurrence']);
            $d = $reihe ? $n['d'] : ($s['d'] ?? $n['d']); $l = $reihe && $n['bis'] ? $n['bis'] : ($reihe ? '' : ($s['bis'] ?? ''));
            foreach ([$d, $l] as $x) if ($x !== '' && (!preg_match('/^\d{4}-\d\d-\d\d$/', $x) || !strtotime($x))) fz_fehler(400, 'Das Datum stimmt nicht.');
            foreach (['von', 'ende'] as $x) if (($s[$x] ?? '') !== '' && !preg_match('/^\d\d:\d\d$/', $s[$x])) fz_fehler(400, 'Die Uhrzeit stimmt nicht.');
            if ($reihe && (($s['von'] ?? '') === '') !== ($n['von'] === '')) fz_fehler(400, 'Eine ganze Serie zwischen ganztägig und Uhrzeit umstellen geht nur in Google.');
            $k = fz_gkoerper(array_filter(['d' => $d, 'bis' => $l, 'von' => $s['von'] ?? '', 'ende' => $s['ende'] ?? '']), '', [], [], []); $b += ['start' => $k['start'], 'end' => $k['end']];
        }
        if ($b) fz_gapi($K, 'PATCH', $c . rawurlencode($i), $b);
    } catch (FzGoogle $e) { fz_fehler($e->getCode() === 404 ? 404 : 502, $e->getCode() === 404 ? 'Diesen Termin gibt es in Google nicht mehr.' : $e->getMessage()); }
}

/* ---------- Preise von heisse-preise.io (Billa und Spar, freie Rohdaten laut Projektseite, einmal am Tag) ---------- */
const FZ_PQUELLE = 'https://heisse-preise.io/data/latest-canonical.%s.compressed.json';
const FZ_PLAEDEN = ['billa' => 'Billa', 'spar' => 'Spar'];
/* Abteilung der Einkaufsliste => Warengruppen der Quelle (erste Ziffer oder ganzer Code) */
const FZ_PGRUPPEN = ['Obst und Gemüse' => '0', 'Brot und Gebäck' => '1', 'Fleisch und Wurst' => '32|37|38|39|3B|43', 'Kühlregal' => '3', 'Tiefkühl' => '4', 'Vorrat' => '5|22|03', 'Süßes und Knabberzeug' => '6|13|03', 'Getränke' => '2', 'Drogerie und Haushalt' => '7|8', 'Haustier' => '9'];
/* Was man einfach „Milch“ nennt, heißt im Regal anders: [Artikel, Warengruppe, muss vorkommen, darf nicht vorkommen] */
const FZ_PWORT = [
    ['milch|frischmilch|vollmilch|heumilch', '34', '(?:voll|frisch|heu|berg|alpen|land|weide|leicht|trink|^| )milch\b', 'laktosefrei|minus l|schoko|kakao|butterm|sauer|ziege|schaf|erdbeer|vanille|bananen|kaffee|haltbar|h milch|kondens|mager|reis|shake|drink|dessert'],
    ['haltbarmilch|h-milch|haltbare milch', '34', 'haltbar.*milch|h milch|laenger.*milch|milch.*(?:haltbar|laenger)', 'schoko|kakao|laktosefrei|kondens'],
    ['laktosefreie milch', '34', '(?:laktosefrei|minus l).*milch|milch.*(?:laktosefrei|minus l)', 'schoko|kakao|butterm|joghurt'],
    ['hafermilch|haferdrink', '', 'hafer ?(?:drink|milch)|hafer.*drink', 'schoko|kakao|vanille|barista|kaffee|riegel'],
    ['butter|teebutter', '34', '(?:tee|suessrahm|sauerrahm|heumilch|^| )butter\b', 'kraeuter|erdnuss|peanut|schmalz|knoblauch|trueffel|streichfein|streichzart|gesalzen|laktosefrei|halbfett|keks|ghee|geschmack|krapfen|pflanz|vegan|mit '],
    ['eier?|hendleier|huehnereier', '31', '\beier\b|\w+eier\b|\bei\b', 'gekocht|gefaerbt|ostereier|wachtel|eierspeis|bunt|fluessig|schaum|salat|jausen'],
    ['schlagobers|obers|sahne', '34', '(?:schlag|kaffee|^| )obers\b', 'vegan|hafer|soja|spray|dose|kaffeeobers|sauer|suppen|kochobers|haltbar'],
    ['sauerrahm|rahm', '34', 'sauerrahm', 'butter|dip'],
    ['joghurt|naturjoghurt', '34', '(?:natur ?joghurt|joghurt (?:natur|cremig|mild|3|stichfest)|^(?:\S+ ){0,7}joghurt(?: \d.*| aus .*)?$)', 'griech|soja|vegan|schoko|erdbeer|frucht|vanille|drink|hafer|kokos|laktosefrei'],
    ['topfen', '34', '(?:mager|speise|gourmet|bauern|^| )topfen\b', 'creme|strudel|knoedel|dessert|schoko|frucht|vanille|kraeuter|topfengolatsche|tasche'],
    ['mozzarella', '33|34', 'mozzarella', 'gerieben|sticks|bueffel|salat|tomate|geraspelt|mini|gerauchert|geraeuchert|scheiben|laktosefrei'],
    ['käse|schnittkäse|käsescheiben', '33', '\b(?:gouda|edamer|emmentaler|bergbaron|butterkaese|tilsiter|geheimratskaese)\b.*(?:scheiben|gereift)?', 'gerieben|geraspelt|vegan|snack|stueck|salat|sticks|ziege'],
    ['parmesan', '33', 'parmigiano|parmesan|grana padano', 'chips|cracker|pesto'],
    ['frischkäse', '33|34', 'frischkaese', 'ziege|schaf'],
    ['bananen?', '00', '\bbananen?\b', 'chips|mini|getrocknet|mus'],
    ['äpfel|apfel', '00', '\b(?:aepfel|apfel|gala|golden delicious|braeburn|jonagold|idared|elstar|pinova|evelina)\b', 'mus|chips|ring|saft|getrocknet|granat'],
    ['birnen?', '00', '\bbirnen?\b|williams|conference', 'mus|getrocknet|saft'],
    ['orangen?', '00', '\borangen?\b', 'saft|getrocknet'],
    ['zitronen?', '00', '\bzitronen?\b', 'saft|gras|melisse'],
    ['(?:wein)?trauben?', '00', 'trauben?\b', 'getrocknet|saft|zucker'],
    ['erdäpfel|erdapfel|kartoffeln?', '01', 'erdaepfel|kartoffel', 'suess|puree|salat|chips|knoedel|roesti|pommes|vorgekocht|geschaelt|gekocht|ofen|grill|babykart'],
    ['karotten?|möhren?', '01', 'karotten?\b', 'saft|gerieben|mus|salat|erbsen'],
    ['zwiebeln?', '01', '(?:gelbe |speise|^| )zwiebeln?\b', 'rot|jung|roest|schalotte|geschnitten|weiss|frueh|lauch'],
    ['knoblauch', '01', 'knoblauch', 'granul|pulver|oel|butter|zopf|geschaelt|schwarz|baguette'],
    ['paradeiser|tomaten?|rispenparadeiser|rispentomaten', '01', 'paradeiser|tomaten?\b|rispe', 'getrocknet|passiert|salsa|sauce|mark|ketchup|cherry|cocktail|datteln?|mini|snack|salat'],
    ['gurken?|salatgurken?', '01', '\b(?:salat|feld)?gurken?\b', 'essig|gewuerz|salz|cornichon|mini|snack|salat'],
    ['paprika', '01', '\bpaprika', 'pulver|gefuellt|chips|snack|edelsuess|mini|geschnitten'],
    ['salat|häuptelsalat|eisbergsalat|eissalat|kopfsalat', '01|02', '(?:haeuptel|eisberg|kopf|eis)salat|salatherzen', 'dressing|mix|schuessel'],
    ['semmeln?|handsemmeln?|kaisersemmeln?', '1', '(?:hand|kaiser|knopf|korn|^| )semmeln?\b', 'broesel|knoedel|wuerfel|glutenfrei'],
    ['brot|schwarzbrot|bauernbrot|hausbrot', '11', '(?:bauern|haus|misch|roggen|schwarz|land|sauerteig|^| )brot\b', 'knaecke|glutenfrei|aufstrich|chips|weckerl|toast|protein|eiweiss'],
    ['toast|toastbrot|buttertoast', '10|11', 'toast', 'glutenfrei|schinken|burger|sandwich|mini|protein'],
    ['mehl|weizenmehl|glattes mehl', '59|52', '(?:weizen|universal|glatt).*mehl|mehl.*(?:glatt|universal|griffig|weizen)', 'vollkorn|dinkel|roggen|glutenfrei|mandel|kokos|broesel'],
    ['zucker|kristallzucker|feinkristallzucker', '5E|52', '(?:kristall|gelier|back|^| )zucker\b', 'vanille|gelier|puder|staub|braun|rohr|wuerfel|birken|trauben|kokos|hagel|ersatz'],
    ['salz', '55', '\b(?:tafel|speise|siede|jod|kristall|voll)*salz\b', 'kala|natrium|stangen|meer|himalaya|kraeuter|gewuerz|grob|streuer|muehle|brezel|fleur|nudel'],
    ['nudeln?|pasta|teigwaren', '5B', 'penne|spaghetti|fusilli|spiralen|hoernchen|farfalle|rigatoni|nudeln', 'glutenfrei|sauce|sugo|vollkorn|linsen|kichererbsen|fertig|instant|dinkel|suppen|reisnudeln|glas|mie|lasagne'],
    ['spaghetti', '5B', 'spaghetti|spaghettini', 'glutenfrei|sauce|sugo|vollkorn|linsen|fix|bolognese|miracoli|dinkel'],
    ['reis|langkornreis', '5B', '(?:langkorn|rund|basmati|jasmin|parboiled|risotto|^| )reis\b', 'waffel|milch|nudel|express|minuten|essig|drink|wild|sushi'],
    ['öl|sonnenblumenöl|pflanzenöl', '53', '(?:sonnenblumen|raps|pflanzen|maiskeim)oel', 'bio|spray|kalt|brat'],
    ['olivenöl', '53', 'olivenoel', 'spray|brat|trueffel|knoblauch|zitrone|basilikum|chili'],
    ['essig', '53', 'essig\b', 'balsam|essenz|reiniger|crema'],
    ['kaffee|bohnenkaffee|kaffeebohnen', '22', '(?:kaffee|espresso|bohne|crema)', 'kapsel|pads|loeslich|instant|eis|filter|cappuccino|latte|milch|weisser|ersatz|3in1|2in1|sticks|entkalk|nescafe|dose'],
    ['mineralwasser|mineral|wasser', '26', 'mineralwasser|wasser|prickelnd|still|mild', 'geschmack|zitrone|lemon|holunder|himbeer|sport|emotion|plus|fresh|apfel|pfirsich|orange|flavour|balance|ginger|kraeuter'],
    ['bier', '21', 'maerzen|lager|helles|bier|pils', 'alkoholfrei|radler|weizen|weiss|natur|zitrone|0 0|ipa|stout|sour|ale\b|biere'],
    ['orangensaft', '20', 'orangen?saft\b|orange.*100|orange.*saft\b', 'nektar|limonade|mango|karotte|multi|maracuja'],
    ['apfelsaft', '20', 'apfelsaft', 'gespritzt|karotte|mango|birne|trueb'],
    ['cola', '20', '\bcola\b', 'light|zero|cherry|vanille|mix|orange|lemon|sirup|koffeinfrei|eis'],
    ['klopapier|toilettenpapier|wc-papier|häuslpapier', '84', 'toiletten ?papier|wc papier|klopapier', 'feucht|halter|nass'],
    ['küchenrollen?', '84', 'kuechenrolle|haushaltsrolle|kuechentuch|wischtuch', 'halter|mikrofaser'],
    ['taschentücher', '89', 'taschentuecher', 'box|balsam|feucht|menthol'],
    ['waschmittel|vollwaschmittel', '8A', 'waschmittel|waschgaenge|vollwasch|color', 'weichspueler|wolle|fein|handwasch|reisetube|entfaerber|schwarz|farb.*fang'],
    ['weichspüler', '8A', 'weichspueler', 'tuecher'],
    ['spülmittel|geschirrspülmittel', '88', '(?:geschirr)?spuelmittel|handgeschirr', 'tabs|maschine|salz|klar'],
    ['(?:geschirrspül|spülmaschinen|geschirr)?tabs', '88|83', '(?:geschirr|spuel|somat|finish|all in|tabs)', 'wc|entkalk|klar|salz|pfleg|gebiss|wasch|deo|mittel'],
    ['müllsäcke|müllsack|müllbeutel', '86', 'muell(?:saecke|sack|beutel)', 'bio'],
    ['zahnpasta|zahncreme', '76', 'zahn(?:pasta|creme|pasten)', 'kinder|buerste|junior|kids|prothese|haft'],
    ['shampoo', '73', 'shampoo', 'trocken|hund|katze|baby|festes'],
    ['duschgel', '78', 'dusch(?:gel|bad)|cremedusche', 'kinder|haube'],
    ['faschiertes|hackfleisch|faschiertes gemischt', '32', 'faschiert', 'laibchen|vegan|balls|pute|huhn|hendl|lamm|burger'],
    ['hühnerfilet|hendlfilet|hühnerbrust|hendlbrust|huhn|hendl|hühnerfleisch', '32', '(?:huehner|hendl).*(?:filet|brust|innenfilet)', 'roma|schnitzel|mariniert|paniert|gewuerzt|geraeuchert|schinken|tk|spiess|keule|natur gebraten'],
    ['schinken', '37|38', 'schinken\b', 'pute|huhn|hendl|roh|prosciutto|serrano|speck|wuerfel|streifen|vegan|fleck'],
    ['extrawurst|extra', '37|38', 'extra ?wurst', 'vegan|pute|huhn|gefluegel|pikant'],
    ['frankfurter|würstel', '37|38', 'frankfurter|wuerstel', 'vegan|pute|huhn|gefluegel|kaese|grill|brat|kren|schlafrock'],
    ['lachs|räucherlachs|lachsfilet', '39|43', 'lachs', 'forelle|ersatz|aufstrich|tatar|seelachs|salat'],
    ['thunfisch', '57', 'thunfisch', 'oliven|salat|dressing|katze|creme|mais|bohnen|mexic|pizza|snack|curry|puttanesca|gemuese|pikant|chili|tomat'],
    ['pommes|pommes frites', '45', 'pommes|frites', 'suess|kroketten|wedges'],
    ['pizza|tiefkühlpizza', '46', 'pizza', 'baguette|teig|snack|mini|glutenfrei|burger|stangerl'],
    ['chips|kartoffelchips', '63', '\bchips\b', 'linsen|gemuese|tortilla|bananen|apfel|protein|mais|kichererbsen|nacho|brot'],
    ['schokolade|milchschokolade', '64', '(?:vollmilch|milch|alpenmilch).*', 'biscuit|keks|riegel|hase|nikolo|linsen|pralinen|waffel|minis|ostern|weihnacht|snack|rosinen|nuss|eier|bonbon'],
    ['honig', '56', 'honig\b', 'musli|senf|creme|akazien|manuka|kastanien'],
    ['marmelade', '56', 'marmelade|konfituere|fruchtaufstrich', 'diaet|mini|portion'],
    ['müsli', '5A', 'muesli', 'riegel|drink|protein|to go'],
    ['haferflocken', '5A|59', 'haferflocken', 'glutenfrei|porridge|riegel|schoko'],
    ['tomatensauce|passierte tomaten|paradeissauce|polpa|passata', '57|5B|5C', 'passiert|passata|polpa|tomatensauce', 'fisch|sardinen|thunfisch|ravioli|bohnen'],
    ['prosecco', '23', 'prosecco', 'alkoholfrei|aperol|dose|hugo|0 0'],
    ['sekt', '23', 'sekt\b', 'alkoholfrei|aperol|dose|hugo|0 0|orange'],
    ['eistee', '20', 'eistee', 'zero|light|pulver'],
    ['gummibärchen|gummibärli|gummizeug', '64', 'goldbaeren|gummib|fruchtgummi', 'vegan|minis'],
    ['pesto', '5B|5C|57', 'pesto', 'gnocchi|tortelli|ravioli|nudel'],
    ['katzenfutter', '91|9', 'katze|\bcat\b|whiskas|felix|sheba|kitekat', 'streu|snack|stick|milch|spielzeug|leckerli|kratz|gras|napf'],
    ['katzenstreu|streu', '9', 'streu', 'hamster|voegel|klein'],
    ['hundefutter', '9', 'hund|\bdog\b|pedigree|cesar|frolic', 'snack|stick|kau|leckerli|spielzeug|katze|beutel|napf|leine'],
];
function fz_pnorm(string $t): string {
    $t = strtr(mb_strtolower($t), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'á' => 'a', 'ñ' => 'n', 'ç' => 'c', 'î' => 'i', 'ô' => 'o', 'û' => 'u', "'" => '', '’' => '', '´' => '', '`' => '']);
    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $t));
}
function fz_pstamm(string $w): string { return strlen($w) > 4 ? (string) preg_replace('/(?:en|n|e)$/', '', $w) : $w; }
function fz_pcode(string $c, string $gruppen): bool {
    foreach (explode('|', $gruppen) as $g) if (strncmp($c, $g, strlen($g)) === 0) return true;
    return false;
}
/* Kompakte Rohdaten => Zeilen: normierter Name, Nummer, Name, Preis, Gruppe, Einheit, Menge, seit, vorher, bio */
function fz_plesen(string $json): array {
    $j = json_decode($json, true);
    if (!is_array($j) || !is_array($j['data'] ?? null) || !is_array($j['dates'] ?? null) || !is_array($j['stores'] ?? null)) return ['fehler' => 'Die Preisdaten haben ein anderes Format als erwartet.'];
    $d = $j['data']; $D = $j['dates']; $n = (int) ($j['n'] ?? 0); $i = 0; $m = count($d); $r = []; $st = $D ? max($D) : ''; unset($j);
    for ($l = 0; $l < $n; $l++) {
        $k = (int) ($d[$i + 5] ?? -1); if ($k < 0 || $i + 11 + 2 * $k > $m) return ['fehler' => 'Die Preisdaten sind unvollständig.'];
        [$id, $name, $cat, $weg] = [(string) $d[$i + 1], trim((string) preg_replace('/\s+/', ' ', (string) $d[$i + 2])), (string) $d[$i + 3], $d[$i + 4]];
        $a = $i + 6; $i = $a + 2 * $k;
        $p = $k ? (float) $d[$a + 1] : 0.0; $seit = $k ? (string) ($D[$d[$a]] ?? '') : ''; $vor = $k > 1 ? (float) $d[$a + 3] : 0.0;
        $e = strtolower((string) ($d[$i] ?? '')); $q = (float) ($d[$i + 1] ?? 0); $bio = $d[$i + 3] ? 1 : 0; $i += 5;
        if ($weg || $p <= 0 || $name === '') continue;
        if ($e === 'kg' || $e === 'l') { $q *= 1000; $e = $e === 'l' ? 'ml' : 'g'; } elseif (!in_array($e, ['g', 'ml', 'cm', 'wg'], true)) $e = 'stk';
        $r[] = fz_pnorm($name) . "\t" . implode("\t", [$id, $name, $p, $cat, $e, $q, $seit, $vor, $bio]);
    }
    return ['z' => $r, 'stand' => $st];
}
function fz_pzeile(string $z): array {
    $x = explode("\t", $z);
    return ['s' => $x[0], 'id' => $x[1], 'n' => $x[2], 'p' => (float) $x[3], 'c' => $x[4], 'e' => $x[5], 'q' => (float) $x[6], 'd' => $x[7], 'v' => (float) $x[8], 'b' => $x[9] === '1' || preg_match('/\b(?:bio|ja natuerlich|natur pur|zurueck zum ursprung)\b/', $x[0]) === 1];
}
function fz_ptreffer(array $Z, string $name, string $abt, bool $nurbio = false): array {
    $q = fz_pnorm($name); $bio = $nurbio || preg_match('/\bbio\b/', $q); $q = trim((string) preg_replace('/\b(?:bio|frische?[rs]?|grosse?|kleine?|gute?|und|mit|fuer|vom|von|oder|der|die|das|ein|eine)\b|\b\d+(?: ?(?:g|kg|dag|l|ml|cl|stk|er))?\b/', ' ', $q));
    $q = (string) preg_replace('/\s+/', ' ', $q); if (strlen($q) < 2) return [];
    $regel = null; $roh = trim((string) preg_replace('/\bbio\b/iu', '', mb_strtolower($name)));
    foreach (FZ_PWORT as $w) if (preg_match('/^(?:' . $w[0] . ')$/u', $roh)) { $regel = $w; break; }
    $T = [];
    $nicht = $regel ? ($bio ? trim((string) preg_replace('/(^|\|)bio(?=\||$)/', '', $regel[3]), '|') : $regel[3]) : ''; if ($nicht === '') $nicht = '(?!)';
    if ($regel) foreach ($Z as $z) {
        $t = strtok($z, "\t"); if (!preg_match('/' . $regel[2] . '/', $t) || preg_match('/' . $nicht . '/', $t)) continue;
        $x = fz_pzeile($z); if (($regel[1] === '' || fz_pcode($x['c'], $regel[1])) && (!$bio || $x['b'])) $T[] = $x;
    }
    if ($T || $regel && $nurbio) return $T;
    $W = array_values(array_filter(explode(' ', $q), fn($w) => strlen($w) > 1)); if (!$W) return [];
    $S = array_map('fz_pstamm', $W); $gr = FZ_PGRUPPEN[$abt] ?? ''; $fund = [];
    foreach ($Z as $z) {
        $t = strtok($z, "\t"); foreach ($S as $s) if (strpos($t, $s) === false) continue 2;
        $g = 2; $N = array_map('fz_pstamm', explode(' ', $t));
        foreach ($S as $s) { if (in_array($s, $N, true)) continue; $ok = false; if (strlen($s) > 3) foreach ($N as $x) if (substr($x, -strlen($s)) === $s) { $ok = true; break; } if (!$ok) continue 2; $g = 1; }
        $x = fz_pzeile($z); if ($bio && !$x['b'] || $x['c'] === '51' && !preg_match('/baby|brei/', $q)) continue;
        if ($abt === 'Fleisch und Wurst' && preg_match('/vegan|vegetar|veggie|pflanz/', $t) && !preg_match('/vegan|vegetar|veggie|pflanz/', $q)) continue;
        $passt = $gr !== '' && fz_pcode($x['c'], $gr); if (!$passt && ($g < 2 || $abt === 'Obst und Gemüse')) continue;
        $fund[($passt ? 2 : 0) + ($g - 1)][] = $x;
    }
    foreach ([3, 2, 1, 0] as $g) if (!empty($fund[$g])) return $fund[$g];
    return [];
}
/* Aus den Treffern das günstigste in üblicher Packungsgröße */
function fz_pbest(array $T): ?array {
    if (!$T) return null;
    $E = []; foreach ($T as $x) $E[$x['e']][] = $x; uasort($E, fn($a, $b) => count($b) <=> count($a)); $T = reset($E);
    $Q = array_column($T, 'q'); sort($Q); $m = $Q[intdiv(count($Q), 2)] ?: 1;
    $T = array_values(array_filter($T, fn($x) => $x['q'] >= $m * .5 && $x['q'] <= $m * 2.1)) ?: $T;
    usort($T, fn($a, $b) => $a['p'] / max($a['q'], .001) <=> $b['p'] / max($b['q'], .001));
    return $T[0];
}
function fz_pgroesse(array $x): array { return ['id' => $x['id'], 'n' => $x['n'], 'p' => $x['p'], 'q' => $x['q'], 'e' => $x['e']] + ($x['b'] ? ['b' => 1] : []); }
function fz_pdatei(string $l): array {
    $f = FZ_ORDNER . "/preise-$l.php"; if (!is_file($f)) return [];
    $z = explode("\n", (string) file_get_contents($f)); array_shift($z); return $z;
}
/* Fällig ist einmal am Tag ab 8 Uhr, nach einem Fehler frühestens nach einer Stunde wieder */
function fz_pfaellig(array $s): bool {
    $ab = strtotime(date('G') < 8 ? 'yesterday 08:00' : 'today 08:00');
    return ($s['am'] ?? 0) < $ab && ($s['versuch'] ?? 0) < time() - 3600;
}
function fz_pabruf(string $l): array {
    if (!function_exists('curl_init')) return ['fehler' => 'Auf dem Server fehlt cURL.'];
    $t = ''; $c = curl_init(sprintf(FZ_PQUELLE, $l));
    curl_setopt_array($c, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 50, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Familienzentrale (private Einkaufsliste, ein Abruf am Tag)',
        CURLOPT_WRITEFUNCTION => function ($c, $s) use (&$t) { $t .= $s; return strlen($t) > 60000000 ? 0 : strlen($s); }]);
    $ok = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($ok === false || $code !== 200) return ['fehler' => $code && $code !== 200 ? "heisse-preise.io antwortet mit Code $code." : 'heisse-preise.io ist gerade nicht erreichbar.'];
    return fz_plesen($t);
}

/* ---------- Texterkennung für Rechnungen: einmal aus der Ablage geholt, liegt dann in daten/lesen ---------- */
const FZ_LESEN = ['ort.js' => '63a7b31b3c58e6f838a90ce0b48c5bcac4d19782f0b469a79880b6814f28c17a', 'kern.mjs' => '30ed0b5cd1182ede931fea448afb567d4dc705ec957af09f108a2be5f770dac3', 'arbeiter.js' => '735b05d170b0915e0c664216f24862688f2b24e50d1ff3fb361da98d15a89fbc', 'kern.wasm.gz' => 'ff3ceb5edf9744c42bf1467c8fe7d23c42b571ab7ada82a0dcdbad635964c3f9', 'finden.onnx.gz' => '674b87cab1241686c0cdbb595d3f65cf0ecdc20154683024c1df4794109b514b', 'lesen.onnx.gz' => '8427dd36fedef763eb40676625377ae47cdec048ab990751987d79931efca506'];
function fz_lesen_da(string $n): bool { $f = FZ_ORDNER . "/lesen/$n"; return is_file($f) && is_file("$f.ok") && file_get_contents("$f.ok") === FZ_LESEN[$n]; }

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
    if ($was === 'kalenderdatei') {
        fclose($sperre);
        $i = substr((string) ($in['ics'] ?? ''), 0, 1500000); $r = [];
        if (stripos($i, 'BEGIN:VCALENDAR') === false) fz_fehler(400, 'Das ist keine Kalenderdatei. Sie endet auf .ics');
        try { $l = fz_ics_lesen($i, date('Y-m-d'), fz_tag(date('Y-m-d'), 400)); } catch (Throwable $e) { fz_fehler(400, 'Diese Kalenderdatei lässt sich nicht lesen.'); }
        foreach ($l['e'] as $e) $r[mb_substr(trim($e['t']) ?: 'Müll', 0, 60)][$e['d']] = 1;
        ksort($r); fz_antwort(['arten' => array_map(null, array_keys($r), array_map(fn($x) => array_slice(array_keys($x), 0, 120), array_values($r)))]);
    }
    if ($was === 'gtermin') {
        fclose($sperre); fz_gtermin($z, $in);
        $was = 'extern'; $in['jetzt'] = 1; $sperre = fz_sperre();
    }
    if ($was === 'extern') {
        $x = fz_lesen('google') ?? []; $holen = [];
        foreach ($z['google'] ?? [] as $id => $g) if (isset($g['a']) && ($x[$id]['versuch'] ?? 0) < time() - 600) { $holen[$id] = $g['a']; $x[$id]['versuch'] = time(); }
        if ($holen) {
            fz_schreiben('google', $x); fclose($sperre);   // während des Abrufs niemanden aufhalten
            $neu = array_map('fz_google_holen', $holen);
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? [];
            foreach ($neu as $id => $n) $x[$id] = isset($n['fehler']) ? ['fehler' => $n['fehler']] + ($x[$id] ?? []) : $n + ['am' => time(), 'versuch' => $x[$id]['versuch'] ?? time()];
            fz_schreiben('google', array_intersect_key($x, $z['google'] ?? []));
        }
        $api = array_keys(array_filter($z['google'] ?? [], fn($g) => isset($g['c']))); $r = [];
        if ($api && !empty($z['gkonto']) && (!empty($in['jetzt']) || (int) @filemtime(FZ_ORDNER . '/gpuls.php') < time() - (array_filter($api, fn($k) => !empty($x[$k]['fehler'])) ? 55 : 8))) {
            fclose($sperre);
            for ($i = 0; $i < (empty($in['jetzt']) ? 1 : 12); $i++) { $r = fz_gabgleich($z, !empty($in['jetzt'])); if (!$r['warte']) break; usleep(700000); }
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? [];
        }
        $t = fz_google_termine($z, $x); $rev = md5((string) json_encode($t));
        fz_antwort(['rev' => $rev] + ($api ? ['w' => 1] : []) + (!empty($r['d']) ? ['d' => 1] : []) + (!empty($r['rest']) || !empty($r['warte']) && !empty($in['jetzt']) ? ['warte' => 1] : []) + (($in['rev'] ?? '') === $rev ? [] : ['e' => (object) $t]));
    }
    if ($was === 'lesen') {
        $fehlt = array_filter(array_keys(FZ_LESEN), fn($n) => !fz_lesen_da($n)); fclose($sperre);
        if ($fehlt) {
            @set_time_limit(160); ignore_user_abort(true); $o = FZ_ORDNER . '/lesen';
            if (!is_dir($o) && !@mkdir($o, 0755)) fz_fehler(500, 'Der Ordner für die Texterkennung konnte nicht angelegt werden.');
            foreach ($fehlt as $n) {
                $t = fz_ablage("lesen/$n", (string) ($z['gh'] ?? ''), 60);
                if (!hash_equals(FZ_LESEN[$n], hash('sha256', $t))) fz_fehler(502, 'Die Texterkennung wurde unvollständig geladen. Bitte noch einmal probieren.');
                $tmp = "$o/$n." . bin2hex(random_bytes(4));
                if (@file_put_contents($tmp, $t) !== strlen($t) || !@rename($tmp, "$o/$n")) { @unlink($tmp); fz_fehler(500, 'Die Texterkennung konnte nicht gespeichert werden. Ist auf dem Webspace noch Platz?'); }
                file_put_contents("$o/$n.ok", FZ_LESEN[$n]);
            }
            foreach (glob("$o/*") ?: [] as $f) if (!isset(FZ_LESEN[preg_replace('/\.ok$/', '', basename($f))]) && filemtime($f) < time() - 600) @unlink($f);
        }
        fz_antwort(['ok' => 1]);
    }
    if ($was === 'preisholen') {
        $s = fz_lesen('preise') ?? [];
        if (!fz_pfaellig($s) && (empty($in['jetzt']) || ($s['versuch'] ?? 0) > time() - 60)) fz_antwort(['ok' => 1]);
        $s['versuch'] = time(); fz_schreiben('preise', $s); fclose($sperre);
        @set_time_limit(150); @ini_set('memory_limit', '512M'); ignore_user_abort(true); $f = '';
        foreach (FZ_PLAEDEN as $l => $n) {
            $r = fz_pabruf($l); if (!isset($r['fehler']) && count($r['z']) < 500) $r = ['fehler' => "Für $n sind gerade keine Preise da."];
            if (isset($r['fehler'])) { $f = $r['fehler']; continue; }
            $ziel = FZ_ORDNER . "/preise-$l.php"; $tmp = "$ziel." . bin2hex(random_bytes(4)) . '.tmp.php'; $inhalt = "<?php http_response_code(404); exit; ?>\n" . str_replace('<?', '', implode("\n", $r['z']));
            if (@file_put_contents($tmp, $inhalt) !== strlen($inhalt) || !@rename($tmp, $ziel)) { @unlink($tmp); $f = 'Die Preise konnten nicht gespeichert werden.'; continue; }
            $s['stand'][$l] = $r['stand'];
        }
        $s['fehler'] = $f; if ($f === '') $s['am'] = time();
        $sperre = fz_sperre(); fz_schreiben('preise', $s); fz_antwort(['ok' => $f === '' ? 1 : 0]);
    }
    if ($was === 'preise' || $was === 'preissuche') {
        $s = fz_lesen('preise') ?? []; fclose($sperre); $alt = date('Ymd', time() - 10 * 86400); $e = []; $st = [];
        foreach (FZ_PLAEDEN as $l => $n) if (($s['stand'][$l] ?? '') >= $alt) $st[$l] = $s['stand'][$l];   // zu alte Preise lieber gar nicht
        if ($was === 'preissuche') {
            $l = (string) ($in['l'] ?? ''); $q = mb_substr((string) ($in['q'] ?? ''), 0, 80); if (!isset($st[$l])) fz_antwort(['e' => []]);
            $Z = fz_pdatei($l); $T = fz_ptreffer($Z, $q, (string) ($in['a'] ?? '')); usort($T, fn($a, $b) => $a['p'] / max($a['q'], .001) <=> $b['p'] / max($b['q'], .001));
            $r = []; foreach (array_slice(!empty($in['bio']) ? array_merge(array_filter($T, fn($x) => $x['b']), array_filter($T, fn($x) => !$x['b'])) : $T, 0, 40) as $x) $r[$x['id']] = fz_pgroesse($x);
            $W = array_filter(array_map('fz_pstamm', explode(' ', fz_pnorm($q)))); $M = [];
            if ($W) foreach ($Z as $z) { $t = strtok($z, "\t"); foreach ($W as $w) if (strpos($t, $w) === false) continue 2; $x = fz_pzeile($z); if (!isset($r[$x['id']])) $M[] = $x; if (count($M) > 400) break; }
            usort($M, fn($a, $b) => strlen($a['s']) <=> strlen($b['s'])); foreach (array_slice($M, 0, 40) as $x) $r[$x['id']] = fz_pgroesse($x);
            if (!empty($in['bio'])) uasort($r, fn($a, $b) => ($b['b'] ?? 0) <=> ($a['b'] ?? 0));
            fz_antwort(['e' => array_values($r)]);
        }
        foreach ($st as $l => $stand) {
            $Z = fz_pdatei($l); $frisch = date('Ymd', (int) strtotime($stand) - 14 * 86400);
            foreach (array_slice(is_array($in['q'] ?? null) ? $in['q'] : [], 0, 150) as $x) {
                if (!is_array($x) || !is_string($x[0] ?? null) || !is_string($x[1] ?? null)) continue;
                $w = (string) (is_array($x[3] ?? null) && is_scalar($x[3][$l] ?? '') ? $x[3][$l] ?? '' : ''); if ($w === '-') continue;
                $b = null; if ($w !== '') foreach ($Z as $z) if (strpos($z, "\t$w\t") !== false && ($y = fz_pzeile($z))['id'] === $w) { $b = $y; break; }
                $fest = $b !== null; $n = mb_substr($x[1], 0, 80); $a = (string) ($x[2] ?? '');
                if (!$b && !empty($in['bio']) && !in_array($a, ['Drogerie und Haushalt', 'Haustier'], true)) $b = fz_pbest(fz_ptreffer($Z, $n, $a, true));
                $b ??= fz_pbest(fz_ptreffer($Z, $n, $a)); if (!$b) continue;
                $nb = !$fest && !$b['b'] && !empty($in['bio']) && !fz_pcode($b['c'], '7|8|9|26|A');
                $e[$x[0]][$l] = fz_pgroesse($b) + ($fest ? ['f' => 1] : []) + ($nb ? ['nb' => 1] : []) + ($b['v'] > $b['p'] && $b['d'] >= $frisch ? ['v' => $b['v']] : []);
            }
        }
        fz_antwort(['e' => (object) $e, 'stand' => (object) $st] + (fz_pfaellig($s) ? ['holen' => 1] : []) + (!empty($s['fehler']) ? ['fehler' => $s['fehler']] : []));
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
        if (($in['was'] ?? '') === 'konto') {
            $j = json_decode((string) ($in['s'] ?? ''), true); $m = (string) ($j['client_email'] ?? ''); $key = (string) ($j['private_key'] ?? '');
            if (($j['type'] ?? '') !== 'service_account' || !preg_match('/^[a-z0-9.-]+@[a-z0-9.-]+\.gserviceaccount\.com$/', $m)) fz_fehler(400, 'Das ist nicht die richtige Datei. Es ist die JSON-Datei, die Google beim Erstellen des Schlüssels für das Dienstkonto herunterlädt.');
            if (!function_exists('openssl_pkey_get_private') || !@openssl_pkey_get_private($key)) fz_fehler(400, 'Der Schlüssel in der Datei ist beschädigt. Bitte lade die Datei unverändert hoch.');
            $k = ['mail' => $m, 'key' => $key, 'kid' => mb_substr((string) ($j['private_key_id'] ?? ''), 0, 100)];
            fclose($sperre);
            try { fz_gtoken($k, true); } catch (FzGoogle $e) { fz_fehler(400, $e->getMessage()); }
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $z['gkonto'] = $k; fz_schreiben('zugang', $z);
        }
        if (($in['was'] ?? '') === 'schreib') {
            $c = trim((string) ($in['c'] ?? '')); $p = preg_replace('/[^a-z0-9-]/', '', (string) ($in['p'] ?? ''));
            if (empty($z['gkonto'])) fz_fehler(400, 'Zuerst fehlt der Google-Schlüssel.');
            if (!preg_match('/^[^\s\/?#@]+@[^\s\/?#@]+\.[a-z]+$/i', $c)) fz_fehler(400, 'Das ist keine Kalender-ID. Sie sieht aus wie eine E-Mail-Adresse.');
            if ($c === $z['gkonto']['mail']) fz_fehler(400, 'Das ist die Adresse der Familienzentrale. Gebraucht wird die ID eures Kalenders.');
            foreach ($z['google'] ?? [] as $g) if (strcasecmp($g['c'] ?? '', $c) === 0) fz_fehler(409, 'Dieser Kalender ist schon verbunden.');
            if (count($z['google'] ?? []) >= 20) fz_fehler(400, 'Mehr als 20 Kalender gehen nicht.');
            fclose($sperre);
            try { $l = fz_gapi($z['gkonto'], 'GET', rawurlencode($c) . '/events?maxResults=1&fields=summary,accessRole'); }
            catch (FzGoogle $e) { fz_fehler(400, $e->getCode() === 404 ? 'Google zeigt diesen Kalender noch nicht her. Bitte prüf die Kalender-ID und ob er für die Adresse der Familienzentrale freigegeben ist.' : $e->getMessage()); }
            if (!fz_gdarf((string) ($l['accessRole'] ?? ''))) fz_fehler(400, 'Der Kalender ist nur zum Lesen freigegeben. Bitte in Google „Änderungen an Terminen vornehmen“ wählen.');
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? [];
            // Derselbe Kalender über die Leseadresse wird dadurch ersetzt
            foreach ($z['google'] ?? [] as $id => $g) if (isset($g['a']) && strcasecmp(rawurldecode(explode('/', $g['a'])[0]), $c) === 0) unset($z['google'][$id], $x[$id]);
            $id = 'k' . fz_zufall(4); $z['google'][$id] = ['p' => $p, 'c' => $c]; $x[$id] = ['n' => (string) ($l['summary'] ?? ''), 'e' => []];
            fz_schreiben('zugang', $z); fz_schreiben('google', $x);
        }
        if (($in['was'] ?? '') === 'neu') {
            $a = fz_google_adresse((string) ($in['a'] ?? '')); $p = preg_replace('/[^a-z0-9-]/', '', (string) ($in['p'] ?? ''));
            if ($a === '') fz_fehler(400, 'Das ist keine iCal-Adresse von Google Kalender. Sie beginnt mit https://calendar.google.com/calendar/ical/ und endet mit basic.ics.');
            foreach ($z['google'] ?? [] as $g) if (isset($g['c']) && $g['c'] === rawurldecode(explode('/', $a)[0])) fz_fehler(409, 'Dieser Kalender ist schon mit Lesen und Schreiben verbunden.');
            foreach ($z['google'] ?? [] as $g) if (($g['a'] ?? '') === $a && $g['p'] === $p) fz_fehler(409, 'Dieser Kalender ist hier schon verbunden.');
            if (count($z['google'] ?? []) >= 20) fz_fehler(400, 'Mehr als 20 Kalender gehen nicht.');
            fclose($sperre); $n = fz_google_holen($a);
            if (isset($n['fehler'])) fz_fehler(400, $n['fehler']);
            $sperre = fz_sperre(); $z = fz_lesen('zugang') ?? []; $x = fz_lesen('google') ?? []; $id = 'k' . fz_zufall(4);
            $z['google'][$id] = ['p' => $p, 'a' => $a]; $x[$id] = $n + ['am' => time(), 'versuch' => time()];
            fz_schreiben('zugang', $z); fz_schreiben('google', $x);
        }
        fz_antwort(['liste' => fz_google_liste($z, $x), 'konto' => $z['gkonto']['mail'] ?? '']);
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
if (isset($_GET['lesen'])) {
    $n = basename((string) $_GET['lesen']);
    if (!isset(FZ_LESEN[$n]) || !fz_lesen_da($n)) { http_response_code(404); exit; }
    header('Content-Type: ' . (substr($n, -2) === 'js' ? 'text/javascript' : 'application/octet-stream'));
    header('Cache-Control: private, max-age=2592000'); header('Content-Length: ' . filesize(FZ_ORDNER . "/lesen/$n")); header('X-Content-Type-Options: nosniff');
    while (ob_get_level()) ob_end_clean();
    header("Content-Security-Policy: default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self' data:");
    readfile(FZ_ORDNER . "/lesen/$n"); exit;
}
if (isset($_GET['symbol'])) {
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=604800');
    echo base64_decode($_GET['symbol'] === '512' ? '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' : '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');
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
<!DOCTYPE html>
<html lang="de-AT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#eaf0f4"><meta name="robots" content="noindex"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="Familie">
<title>Familienzentrale</title><link rel="manifest" href="./?manifest=1"><link rel="icon" href="./?symbol=192"><link rel="apple-touch-icon" href="./?symbol=192"><style>@font-face{font-family:FG;font-weight:400 700;font-display:block;src:url(data:font/woff2;base64,d09GMgABAAAAAEcEABQAAAAArcQAAEaWAAEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAGoFsG9sSHIlyP0hWQVKCWwZgP1NUQVRyJyIAhS4vTBEICvdI33ULhC4AMNoAATYCJAOIWAQgBYc4ByAMBxtmngfQ23ZIoHYCVX3J7GxHnoybeNAdmtRTIQlnI2LYOAD4flOS//8Tko4xZFiDgV7rv0eLTEtUKpEWDKxISj2XdXfDJ2VSTatIa6M6xidd0iPdHeGRA5WWeNZnPgfegU3cVpfH4/fD8XV1XffN+3K954BGZArnxyAExl3+sjdgMS0XSC7pki552S6oI6vb7QZVWpDJAAaQwLaAMvkqE2GmLyKN54A7OywbR6T/PG3rz73zGAYYB4SxEcdYlkVQLCyMiO9Ht4qNLH9UJsvw/Nx61GcqUeJHcYyRg8GCGr2xscrPijFWRQ0YiEHbKAa0nYcRiXpcYcV1KcI///vj2wf3C2OEDiatbpQ6rpPBVKY2+BH/vX/812uf+8kMxAjKAEeSMqjyedkgVwZnZ1BnlZKBxMAyybJMMiYOOLh7OUIosbyJ758r7Npv2gOgIcoc6aqs6moCwWg1cMCQfRoLZm/P5ih2+qkjR44fABZwRhp0++qTAHmiY7LiWl11XX3lD5y09RexWZ+1J2gEiMPz7356S+kXyStJIN1T4SoMSqAhuwk1TyA8EAg1vQg30t/C24ok8DyUBJa+wDgej5+Pj4+PH5IG86oshfs/1s/3QSqGhcM2GfhyLRO7O1/1RFD+kjpKAWB8VW2dQQUEBwnQ8W9DmnYbLwdHyFsl7US9ATY8uPlfuvR94cx/p0BHVapUZarwrvbOOjNWwK3cAsA5QNzazuDcyHRSgJJNersbpneZQP91A/27j44OjoOkiQ6i4riZEuzvTU3b/8jjeHERUPzOC99xZp1Jhd4hl6qcKtWefvcD0CassFiCOixA3n2m0+LigkpLnDn5OGBQiJlSxXP8YFweeTNLRTqFzrmLiZZTLmPTa1ypLFU6paIvbHi+1jK7f1464dnqAKAxwC4VFSVnJ7N0vR2i2QMmR6A2wp08eRLJ2quzaOlsqao1Z0uXbj/P0E+iusaI3G5uN60rnEOCxDqs+UPlZQL/X1c+T12gA5jsmCYNcAQW67ogeTVAWXZqsChulPydhyBC8KGPsax/1Y3JXO50goiIyP7Dn35meTiteDRCDkLEQRzyeXY36Z9Xqu+ZvK6HSy89TNVXExXzxFMRE/9nzPWReWubkSESW3gCIXn+v08NInGqf/cPA27EXIiCWDkRXTaSw4cElCEVKpBKTUiLNqRDD9JnHJluPhKzBFlmNbLWWmS9TcgW27G4KT4BBVIEKZAQBhgAFVHETQVQSJCJZDKDUBQQoBwBVAaA4NM/ammdh02T+RVsPsd6WETkLHg2OiY5twDQEkIj4R9UWPkM4/3O8hGgXXC3oRpoBACJXwCESec/dFeDvK8mBe4LnbQCHbRGwqRjXZiYJu+fu8h5h6lkjrkBRWYJ6BFFzXzldRovUIbCflSbw4EY5yKPexoooByzwmFwwAseM+rWCcnxgIiXF4zpiCAlMCUDXb9lDo3mkYmCiO3sAGM+n6XAY85EtWBM9KxzVjMqh6Ap+AO+Mybb4tvQVeg8dJKNB6GN0PpoF9QAOUAHcuBXLoHIEBaCIZTflN8fAkD1HbyAz+e/Ps6O/WN0rB0dwzU0Q6ooexSNcvCDAalGJ5ammlj8Orzql73Zyz3bnR3tWmApLIKG+qYi5Zba7Lr45jW9mhAh6V/4Gb403kfxq7mZ8zlIpe0ZTm8WZ0HcAhtoAanMDTXZCSQv6dGEBOd/1ybP8s9o8ZcJonK23/R1n/XR4H21ohd6vZdDG3jAZWzE/AYrLTTDmfbbcKpVEIf0N/xY/0NN6LZO6zDsrDyqtUhxAvEkqGztyHA0sztyYozdHWvDHh579q4+CHhusTU4OjSnHgVApzUr4WQP8Ftj992p9mD6PmJtHqXPgZud7UB8Xm9lxwZ4DOCvF25ydjIHJBtIv7ZbOOqDS06c4OXIT8vxxQBfN3ZPn6qN0ZtLrM3O9Ikw2lkLxIMNjnZpZ3cwutOjWPv7uRX4y8MONUwq0iNVcclxX+j4fqrNlI7q1tlsOR68fAS28/hSFm4EMflQw1SENwDamDqhXeJzT7VOp/LQESsVMarrL12/6Pqq69Muv1/inadGgViPg8HUizPfdH6oXXFgTRXOluibyMerfF7TYKXVvRsS1WRQl/m+sfVA3m3oSXhwNn0qHO1sAPR6g6Pa2DgXSB1rEsCOvmfkGZSETjYC2g29m/0T8XFvVHZSSfZaVTlRHf26lOVhSkR84MEMUqXUc53Ol36H7XgeXACQCTjoB4T4pHMeW4BWNFDGWUrAz8LSWEcqSof8fVrKeiIqKdIdSI69VylAwf1+Uy+pBa8GpCr/x9Z1XCak9dog6Q/JcHEY0F6GigAKX3huJkhRQFmAQ3M16xbVBgwCMqmZyoAjlpw2uFyvLMTSk1Ewy0krdGYIXZMkHB2t7b2CU2e1CciItUlOf0sGjaRLwVmOupqTVb8kQZIcCqQ804kE0E5wkqT/lZSu0UxAqXgvXa4ifmHUBcvCaAjKwtL4gqXIbcUTX2FZyh5WlADz8Q5cMOy4TsYagF7R2KT5lLm4ibmJubnPn3yAaGLiDJn9PdTg0xIKyWQxhSBFVBOhiX6OZZzZW3NYzHau0iyRwZ2tAcRr8qrlrclXYTFvkaOtkDJBTuCVLJ8cDpMC/hTwzzwArWCa3b04aepawuuDlEEAK7xU1KRenFhxyU4oOIW3738fpVnJC73a/ZrAqNq4XXNUBGapDpqtIux2xXSeBHLBSO15+od9LDNtjQ4Z5frEUl7NuFG5KjcOueFU+P0sU5FyWcKq5WkWXtHrU800n89CixQzgxLr0lK3u0OZu6nw0LOwl0zI8Y5JhT7WaLFPvUFN+BktWHqKUmJlw3TMEFc8BUU5VuHUplIVk+rUokUP0puazbQAWQxZYzXX4yTrbSTbbDvzEcIr8pWvfOVbCWWVTOMkcYHGjSobM5+ldMOenSxWRmTEjkPJ/twgkiAIhWRaY5hU4f+5pAgEAiEb3trqNlMT/9gCbqDcXeKCSV5eJF5cvjmSOTdgwq+sIeyNh5nA1UM9n9Gv2Fke3Wc/W8YG5CWor4zhkEGWjAP0kWtDk7BGO+D5ySdtXBfm8vGl6AhlgUUVuQ493Ofj4SIZN+piVkcO5mSnhaL8fmXcaRlrvcBhzbVgV8jMiIgHFwL5GJ/B8mqScdfHPGu8BbIu75St12qenHLLuL/7+241Ojzu3qudcQXs6VXqUXXypu+cafbjDVHR10tW1FqnsiE7fOM9h3SM7QNxvuXr9G2Ce9/7Dqwkz16a7CNxn10mydwtHyyoZA9/hXNbZUrECL8o81hePZms8ey7DdTDrTf0zcHgExo6wg4Z1pnfM1+KCfJTPuY8fgRYUPJaujLEGnMLstk/FaUom+zXKwovP66HY2kfm3HhW0Uh4tesNUbS2h8f9PWA5eV5N2oo+6HZ6cmdZEkMMDyTkAmkAiJhUlCye56BD4+K4/tBkoATrbYS4mud+33iL74snzmxltzLI5ViH3huIBt/09fKPrrEf0FyOL/zTswr4Rnjb+O+GYDoyPoMksS4a/mlCa9QXE6+CIjd8tM8a7Icjb+DCSwDsQE0OlsKKjM7T5tMowtolKpFi0Id+gUMGlReygoTZghbsPyt2mJL1Vhus3qTTtXjdsSoB8C4h84nPO6G8kRUlTLLGjZfAadvv3YlXDorAHwLYBV55LCFBVFnjBQG0/hzgCBBrIou7alkpKkADmGnZ5NSSl2NRpJeoOpz0n42bxZmCwmPGGZL0CxLnZZbzWQN+dbiss4FKWtYbIJTstZQTYJsx5HneHKdQJYTyXQShpPJcQoZTrU7DS2T3ekuqe4Gye4xaSmbZM9ISRUqSJCgY8gX3vFCdrU1q9fPnpS5ZaVxZldxTuLspHRXmdKCTVswBLAL4lDkFHVXhEQuqcPnGQJHMsIeQmncbU79+v15GxklsjGLCBfzaS+ucCmb6sgESR9cJGrFZm6mEqCQKRTgZxr5eEkjy6RVkjER+kSzEuk5eIky0+tJU3TpxrLq38YRZy1y5CbHd0RvN1Ckn9Vn0GgADQHA0nng0EQT1ZDfNiDTYc9v14Bv5FZ/vvNlqL2vlWLAnfvSEPT5+0pr9x5KU9fGDhfx674/RiTYdZyhtv84Kc+Uf+M3C/9bIpjYqJLYaerorKOzjE4ZnXmoLPN5nDzdK+BmOPq441y9qwE8fa6xqhY8yN5863nVNVXg+v+T+Cfg0gvsVj04/4IaowucecTJTLKfnddtvqixyg3WXrLcCJZf5nFXg9gVbTgPXnmCGhKdkYQFBTMyVkySerXEziF59xohW8GD1teDj9NkVtTc1yBaf+YVOzW4bJNb2mIRKYUv8K9XNpplUBhl+ZlZcXSlQNhXvlXXpLF/TGh+RVhKWOiV6QlATpdxc89hp/2ckJ3At/cQFEeHESZemqdzUm3Hxm3DBmzGem0l6TVuCzxwfdmbKsqTcv8L72dI7qmg5R7PKuyu739lxxs8r2zRtXG56NOcvyClD3Sc+gJXCj18bbz5Vh78yA6dbqrjwTt3OZywK5VMDlbR/Ndqw7om2QHTgFo1jnYCthBtQnsHsBxa8UzThNk2V3+Khk8XhFE8Wme9UMQEjtyUOfo6i8e37N2KUv+MLTfPsHIMcJwFurAhhAwFEgrjAtoIkjyA4UUGNBmz5GSrDWZA/gIAmgGgq52SSdCmaqSrFaAbaqEDFvGrC2UdqroGLrSm64kHG43N0Qu2Xvciw2z9U6+fMS+0jdHbNOIH2AXDrGZXg/ZYTwWwWAop8FhWVZ47GwoWp/0w6N5DZTYtqaTsD9OXP8wFyAEC1JMAVQADoG/BM+91kAMWx/f/9iN2oLHJRHIBU4yYmk97f4/P4qIOqRcTSBP5ZQAm+Pj0MqUJU4+9GxYDlvJtP5zPBQ8LXLjZ98X/FIDiQSrIgB4CAJ+UAAAGCe05JONCJkABvvqxrcHLG/gzOzN6zQCxyuRVOhLPkejkDv4UbP7WgX5vjxzFUX20TZwDalIByENm5S95AZhOvx79s16GAf63BmO/UQPcWwO6w5wj6tz3bdbIhCUpVm2nxDbUiM/6uif9JF6SkCxS/j5vY95YNDZhZmPQGCwmEZOBycMwMPsDbOyaYF0Yhp358SOQxBBS4+KQNOwzAFKTlM5GDIyJHk/G5L7dF8AAAIkDHD1xYA2Z/0f/AQAQ/0k7YPfY3fYTAHz8tF1rj9iN1vKi6Pn/vxzP7c+ePvsSeAEaATN8DtDz1AE9rmEmogfVT9Ob3eMdF33rP09MuuW2C350zOPGPPIB6H/ld7/53Rnv8WJhpdK46FKkyuKWzSNHrmkKBQQVKVauQlilai+47L5/3MwM1GjWok2HXn36DRgTNW7CdDMttFjMEssst8Za66y3yXPeuutvR9zrK9/7xg/eeZbp+MhCb/jLNS8Swqf+tNs1CcA/njqXUK6y05v2u84N7mfCJGaCTGHjZOeQLFOadBmSGKbIk2+qAj9LVCakRKkqfkvVqxXRqE6DJq16dOrS7RhDho1oN8Ncs8w23xy/MFhthZVW2WCRjXwWxJdkxOOP10wY99AjD3gBHBjRCdZn0EVP9eJ58gEqkqQ9GkPi578BGksmgE8CNI5k8xc0HoT6R6tldTb4La8GSDTspwL9WwDE/4B0B/U093eD5EDKCt1q4aWCGeUmQrJ8QsJd1HChif2yu5imGDkCo2eTnJZ0wzh28pio8Lnnldwlua5e4VsOSFFwTONTYDpYpDHA6XSLSU7McFpFO8BJniT4YUtM8PFHQ7CP1KkHXZB2vIpK+Ga0Gxj1mOJRZ37Ewlwl78zgyKwGCg9tr705E5/YbJTy8LvkolkccRILO524493PWZOHQr59GKYZuugHhhLPirp/zPbs0LkhC0Vb6JA/XJNFJFqzI+2aq5fDi43UeyJZ0HG8umrbrgPqf94q48tzLrmkEMmJq8VV5CTLwxSWI+k1vjsUaVtvqYuux8TPXNexozLrWsmlLGVkNfDjIPIgIpUpIxwC1GjZucRiFJs5tBzQtKTnwTiZhqQBvVDup4KU05hOIVC5dcZanyNMjBepIupZr5AD0sDPLONJmBibTElqaRHbLQkKyMjr1c7V52iogWqqknhu6fGAXb3EZ6R+watpZOXRTAkNGUwCOXzCJGwlmpoBLXpvBwkKu5q1U8WhlrVGg1aknaHSUfc+K5HSkiWNEucW+7uPwj33leSWDbcxX05czKkLenhRgRKXLdtKT5fUmSJ1Xj+7h2GX1Iriq5K8er7lYqiZYMd6yOAla0qdHRNS7xRKgCqWMjVVvVx9xLGXGEr/DrfFo2tmzQ/aPyw668KCnEfBFm3Up2dvsid1G4bFdM0YZCuOIQCZkpJVCUvMiKIQdjHxD1vtomExiMrOSjxKa2WIyTnGbzpowwiEZvt3UBio6Ip6SdGAOg/uKA/NsN2jKcFH1mgAqub4eCLD9VxWjxkcqlHJdyuJgspct9WpUG8Y/ZERZbCK6QW2wNdbyONP0GfU96QHuIaaZnYCF+SojgpnFQObbg+DITIAT1L3UkLZWJLjIu/EUIUk2QnpP9yhEwzQ7PR3bMXVziVEFLHbi7smHl8+fp4UatxOmPod3RhDBlYq4RHfGW7UJBqO0FEbRnA5B24zuHSGzwbqh+HIIJDN2Z/aTeItd7TtwG4aD39SjqJuIdIKM7JZ+B5xXjOxX58ywrSyu+V6lQuSfbiIkEoTA8hYd3SC9FxeJoxsnMGcROd8PT7rxzvPGbVsY7qry0sjoTYJsfCi84maJ/+q0iuxU/qEymf6VsQnvM1gyFj/laBjAI+KQZqL8mKSblMl+c9R4yMj8FUozEG9EepvcpKJ07EBsCYAjXIrgekVnifa8c6lapKkliPtvOg4cP1su7VP5HgSLv9NtCCJtaBPUiMb0/TT8gPe+oUHcs/tTTgcBUm/S7qB/LfUjVfFPWNAeAYB+1y/3k98GFH+ay3NFeuJukM4ACOpYovqZBxTgDZX0ULCZgxGs4RJK1Fc+EhuGJsl+p606NWz5umFGbIEBcOKH8hh7mktB/fXJkSTxg9c86VRi3hxKgWl81EQyZJtujUz+YsIxfkMoGcfHyPavkmp+SGmBymk9VPVF9ybC30POQX2sZ5oiSfkC17dD2zoFd4117HrBf3ATaB6IwdlGDNgdWfcSP4fnu/+vGaiKiWUvbqZkfXImnfWZH1xVFFvffRPSLn5N9nFBfO2KkGMOGjD/8A2M87f5dQHutO3pOlQspHSiw+7h5K89FXa4eZx7fcBNahGpVmx/2tMmRV/yJMvSmWIVSwTzDzAENeqH7jhMzFBRohBm//o1H8IfbUPvLe49kzcJYHQfUJ5R/sF8Z7ZuBBFM9StMpYwTdZIf4F0Tynbdbsehr4n+EU78V3OJblGc0X4vszM/b5GA+o+vO3ErUf/mPV4XHTXLHB9I+vCVdoe2FWU7CXMX9rzTYyYphUWdHTqPtfQrDHKqVOzU90aY/z6YeEQJvjRCUo4nLcvAikz9qvntfcQn2cip+iCKN801N4t/AJHozMw3phO9f3y659OgVWDq+K+XvVKHtutTDckyeFgIG5U5Dde7ez68PBDt7Asxgk0IqwwVkkiWUsxI46BfdcQuF/3pRvTgXkMRDBxkgqtyYommG4Je8fynbVTV8qgkpJepSxz0qiSwxNRNxZDrl0jXmfLhLLNTI6Yxnb3MY+yXcOCj7CL0BUQtyNI9X1g51vp4wb+EU8kw2T8a356r5JIY40uCmTWpd9xOc+3p9yQP4h/di0CTp2tNf6qV64ohccHmveRWlaojFW5cFm/5ocC11hXZowNkpi3QfdrpaKxoESnRNDMp1clCUp+9lC8X0uLhcEIGbu+QT7JhLs645I5xIwYqOU8tsZiShUGW13qHpIoqdKy77ZKBcs8GFqJY6WvL4XnVXWaqnOzZ2U6jx304qOwLAkacoaSagcgJsMU5kSHARIz2VimjCOjgcXmRsnMsRBLu/SFLDJaiiuvC8Py8Tbp1rpovh1plAbpxk6P9GIWcyyhTuu9zGS8TFHr8zWJl3IS/ECOvt6SpH49RZHZ9nnaeEbwloY8N+oiQRjB5GjUGCwRQxfqgqwXjq3NOdCcaoWgu8XZWcWCIQMuayYfS21M1XazzGC6h220ybR+ImbEkUYMluc0nTEyy01rNVYhl1uUmb3zrJ2dYpty0r54WvlZJ+E4lrpnuN3WKZX/QE28nuaqS7vh+njf4mgyi6eXwcK4RYh6pNXmIb2uIrTQUhSigl9DY+ZAjZNjcOJzXqErMHLXK0/3FreffnMqBNqrHqBqAdVedlWFnxaodcCyNos8myI7AHMD+DqBZcXCtQdUBzRSbildwik/pNgs5OXkuYc3g1bZMjZx8dKxTzdXLGWKW/3L6qYpXXZVVcP2/gHPNofWUeMvrfNHxG1LmECtP345vXvqlLNv91R0mVuo2Z1GU3bHd9rc1S/9Q9v1lKwmRy2X4bPyP+3ylxQ1pR60SE2fjXfS08QbGzF7tN00Qcu0suoZCodO46ndtXqoeVe9oare1/JxfGKRWgdrTDSg1rW5K3NrA2obVzYCra4NAP59UG0yB7YKFtQukM10YtmFQK2ruQV+nIVQSjW9F1oaXlGg7W0drH1y371/BH505O7q7Ifv7Bt7W/D+IzuzjsKfWL4ywfLAplED/9j8BfyxBTc1jxjMBfNbIu4mVUvD9r6+bLQg6fq0vWUcrqJdVJGBXYb02s1xJ2zjHO5Ne1/J0+WT8ON/fbBl9yQxG1bAJ/75DYuctx1nkALKwN7bx+6eOpXfidspWu3jgPKA2SZtQoVELDG3ULM6jcasjhYLuCL7lrZYrTD6drK3btFKaUymLO0WDc2B/ed+i5yOpa19+7d82KWVMNhsu6i0uzT6Y4J9uXCLmrDxDgTUOs7YlJNVkcdHrNLwc1WQ57jpkPnMQTWPml/AK1IfBCbhu3FCboox15VGQDRZTH5ZSV6etPANF+6wkmkyRklxeR2RV95IzbcXu+KxNBYun8qnkCnK/E95cLspowhhufoaQey+j9aj9TkIugI3rz+w7Zb7/iJtvcXC0hbdr761be0BMD14GwR5JvfBX+6rhmofcHyaDIKq20/A/SfOD67Laz1hg6ZlQFcGj8MDx0GY+jD8hQny7I+J2BvTAH2JR0xo0W1FxE0FQIn/P+bv7/bX1yrH4XHRtdbXddD/J4SAONFw3gl9Dx/Vkm2ei2poEn6lBWgROAWUlTpdDuwSCBliyu+wUKfUCeHfJRSSiqeYbzZLwOMIGp3Ozwnwa5C6US+tWGVd4oqk8UUFOMN1vMNK0RhzOIKKfCncpczlyxyCjGWqucM+WoFbQCnJe2ieKW9yGvj24i3wiLW0uIzEIeHEaVinhkdLT79SjMX7CjmKEhZPAxqkVCLEDBhXCJzNIxTyHfJ1OAWVKkEMjmDLACTp6Ni/qrdrb5u9rSHQaV9dyi4UcefZ7dkUFdYTrLYHu1rrQbSSX08OAb+QT0iEQ1yYzX/dOaLycPO6lUpKp53DKxIQ4uEPFOWyQzl5PE5IN9zlsxZa+P93P81Lyrf4HYfpTNHF5g0r9nQoEH6D3KisFXBFToOG3wBypWvp/lXagpUekXJ+26bBmE2+CnGtKLe0+BvL3XyNMfM7V5a3XFBOZ4krgMevRJRJaXM5rNSiyN/kayPwLXGJBsTgC3I+qYoY95kCl+RPOlsoUtHhv/mZJTVtW3o0lG4Hm1vKzfGFhbqc5vZFSwoEMo9GizTwmLwqs5lbBeQZVySs4RHyrNo2c7vLIcyR5nMk7jI6kDddShD1Aa3ElrErXVX8WB4XKDOOc8QrfzRDr8P/z4G6xlHEaaBDPZvHr3JVirGi5RCQN3Xl8CNhdiFNQsHA3tJsqlE5eJQkzaFzeu8Tinurhr1k2TS7BO48Wda1t7c3G8ua7qUKGX+e3Y4hQ6UASeALuWRR+4nbnbRsCuPQamFHwGz5nP/2Y2TSRZ64mhIYP/fB7d/KZY5dCP1cYfY+KRY2xVUDjIhcgpweXWXOyiqBhKHIvgF/U57Fy1PHF3MwtYK567wtYpcgvyTveWWEtLHGIKykDsFnVYX5ChazxWbLAhabNc9unzEPg0Nt7+Zwy0HZh+d4SgVOPqVHVwmBVJhHyD7PTWHwFCdS3/gx4p8JPTIffjwyiXyf53oqt/U4+YJgOM8ZYTD9M6Rs6iyw8iENUxBhQas5GiMFRInMmZeljXek/fMpMWs0AXP3BRP+lZ+SRiULqsp1pWoCQZphySrIJ8Bx2P9/Zc76lZdyiCyo0QN5npZb18q0sytiLTOpGCKOyk1PgH8wZuTJaJpFTS0J4oCVhmhRRBqbUZyZTS12JpYEqZHZRnoBqTSXhZTLZfFgi688WIkUQfpt/RbERJVixcshMFPs2naT80NcsebyC+avSDa4eSaBXP0f4LdpgvZsMFQtgSzaDxGODwedBa34oIMO6SGnV7S7QTB0mbInrOU7/17YvHs2aFfI5TyoYdXvYXwWAPcHdKfYs+ELMuSqSR1KHoQHk4dqUk3QvTlzhUXdg4A49n/hq6QncBqy2/JP4aOXWJiNgJPDXIZLgjCtzLgNZ2ASYkNS4RvOGbRkMi03l0TDJa0qKFgFHu2WKaxlnxwiR2VUxkodGaEjqfh96zL2AUf99IP9QpJkbfV0mvT4QTmQmfWrPzt/3uz1fatWtMqlqkRGN2zArtSWIfJPM9id38Vzf/G1AQkABSNyRm3FbgGX7aHRWCKWkKVjmTl5bjdNWtvdaNbaNos5PyjpWyNatYCuObZ0Oi9WEeXyL63QiAQ8OVXoVOmi1ba68A8EWK5+pjt3Ca6NcDSpObSapiIQ+2wvfd4MTXneFsjh6+qvLv/iNWYZ8/oFFGmmMZlKw7AxrhwOKzlbIrLxxQqtIHmodKs19cCYVgd/D6voKTSOszjPLRDTFrQwgdAg85kl80UlOA/NUXxJ3Fl4vg0q4iDWa6sb38LMSQLPTsupZvJozc1McZlAqhMhChVXIjdwCQliHhGIFWHuqBcZPqSFLfYdgGNah+fZGGwtdxZ8PFdJKSxW15J57uXVGkqu8jrMndVllzIYpoU58jKpSkalIZBK1DIalSVewOCzKBQ+k0GX5AdkgbNQEUdi+udAcCFsuZ0uywprSgUlTS2lSFkzk9YiFpvlb5XIdVxivIhDmA4o10gRpQL87Bh0nY2Nug6DsbKzoTGzDBzLoUOWLKJSLtf/dII3dV3u2rs0IecFKKiNN+to36RS42KXJeO34RCOUlUmUvKLCNmSKqnlV/g7LvjFnypLS2b5qTKo6Wn3MDhaWv5M6hee/uvwV6wSnscM06ZxS/LpBhkgLIgfoQ3Q9gnb6h/hmNKh2vXeDeJG73Xgh2ChIEWLV4XdIRC+SMVj8SlLBTJ0RDz3WVAzPH48gSVWsPnGSvArSqkzcPJzjCjXpMsOXWgdHz+0GX4smkMVSxgsnQ6h4+Pw6SR8eikuCQf06hg+oCYQjuDapE97wM+O0sovTM39F2ZvS8hWsyTi8tLcxDYVHDUjJd8oKKcTC7FxhUSCIA4rSH+BOxaDPoZLuoaOuQaWQuOtF3w2O+fcIkcXi2R0lr5SrtTpuFlko9Y16fJ7QyjFJU4jp2Hx6STwVSDWx18OxfpAoCmARWJjEWwcIzaWAeZuQEgc40HZL3PRjLg4TlxikiGBBhSBmFg0OjYGE4pGh4L2Cz7wgPpv/w9oN/qbEv+MzWhXIMfGkjExGcB5klTD+bkoK479Wj7/7r2vSc9iZuZzBJyMr6NLIi0Eiq26SOppW2RQOFocWCmJVQPm4bXUOd8eKzX1nq+gP1oeR8jJ/DKadq2qItpAL8Yn5/KeUyjP8/LHi+WNg56BM3UpzZ6ZgoWRpfPjfioiZ03jTksoKZoKn38YfGFhgqc5pe5M+9MpeOoeWJD71BikMWLOmaCmmAv6t74eUV2QRneC9Ir+kuRo/QHw+A2x1zaAmcNQ6OtF6lsb4IYXC1IjFmgajIlDo+NiMOE8azjId9S/qEEZKKC7qAN+I+wnbPDtiYPRhzuo02VxZTgs0ELGQPIetRqRbgshIDuBeugHRXb1QJYWeg+RZbQA64OyIim2BEeGnXj8ySvcK6dS8bCLhDsWz5al5LKCEpNhHQGXyBqABxJZOAKsS074OED+w/mrDk7olDjF5qo0Qz4TCXbhU09xJ/EhJ1m0qYHz5CJKuDt+txAQTpoLoC6Cpn+sKi4x2RBPQ8ATMr+4XDDX9SXbp+pGOLXQqWPwswMCgtmWVnvMA6rdoJ/RLvTmkxl4dS555Gi6s2ZN86PP6nqWX7AbTzSpMpeU8/LSpx7Br+5n5pYVpNfwa4zd8szJE3C+mEF8OztuepQxf8vJw5ub9+k0hxrrVXv3VDQJVif8DyGfrUmoReeW6ESiJMjNKlSXlX26gAwj9eRSTVSe0lw6B/42pyyXRJRVZrAMjkpOBonLJ26EG1zBj9bCqAhV4WG5sSmWKzm8A1qs18BpNQV0TY44MfSbJ/8VMrIKVbL8Lg+fkYljZVPycClpJUAxvDh048C6lhbNsjG6VpK8IBnY5ucBa/6e+FHtByuIoXzcqRQyg8cIhOl/J3Cr5FrWfGD51MqYFekh3ORhfCaNzQyBM/5KYNdoIiW/FcTFnPu4X/cql1JUHgNumbYTZv1YU7Ph+ClLW3sdPtbUxD5paWXZ+2TCPoNRuB6G3b5eJlpvNIj6FNju0hvnmS3GZr24UjZDqFb9gs/JEDOZOUgO/heVOkColYHUQVZ1cXE1iyWRclY1LpOiMJgV2/cvivFLY/qx2Ei9NdPoRyNWJut6SEGckFB1IAn0brOxbadxRelFdJxtKR8XluqusrFBUoyXNN83LBlMbciQkcmyjAwyIiMVGCGRkCxJhrSXJUk5lU44mZJykpB+CiS5tJ83uDZU/gyW3fgG+Yai7mFkWCZIVxaISkuNQEtsbCEbVNRpNInEHSUlEKJkdRXBHCNSFpVOkEZFKnU9qb9O6hbJEtJleLelZkqI6UhW9oFYapltXpadlY48DgDi4nvh+yjbdegi+4M2HZm4eOnopxs13UzRSkfUYZc73Jvqt9k01krCtsXM7wjs7extfZtPSVDQR+Tk0LHhyGxtuD7N2VnbpKjKy3J6c6u8GEyEW8grLooNQ2ZpwtRJomnwAq2Azr7JBpjBD9uh5tbn12ovw5drry187oY+7KyMOcB+wX7ep71B3PAf7zXv/9DVTJDU0Cg1oN1NpT6IlnE6ffy7V3tCkFTXKrWpb2PwOTHbHruApHe1Uq14vJkXJC3bPrTDHzpNig2HQevyklGMYCuAuOvJ9+r3b3RvyE2W91D4+G069UxDmQkYhcwYccnXRwbPiv5sFB0Dk9QktOQXMo4Z/edZNFaAB/lL0MPWVeOtkHNjKrwlFQg+MC6HMEtSwBfVzW+/T5TDv/GyiNjs53Dm7JkroWcF/Zwtq3QX+nO/XhXBN014rOXMyAiLVRliIVYTnmkZg5VgThyTsp240iAKPP1uytu928uzxyt7l/fV7bcULOfeYOPZ/+wnOVfhWxcYd/FDjx+ALBcyBa89pD5NC3TkBie8hjVvOt4LQqojapisBoX3TZ+UaU+mjWd/cNYBI/KAuQSw74VzQSN7McLzYUEWz/nkwJZ618HQ4MBOSS5Q4SmSX9UZ3yB4BOC00V0Xw0IfWqHX9174tONUMnZuvR4Ufidm9rWP1DIRwvkEbB+Et4RRf0iCuNAv7Bcc2Twqvvfpctg2JhzzfX1+PoVOfwO8FAKYQ1jqdmEaIzJFfHYA7WFJtwJiPS7HMpUaVTtfv2u1OMaUhk9pSfJRkvhIzaXEEKZxwumKx3u5bE4yVtrcBJygcpmtcu8tswOUWKFTfJpw2GYclcMT7STx8iBgK7t0qzOp2UtNIMquSeLTgi8elDQjQEux5RM6JlFdlO2TxFeCHhm8zCzxn8WN77BwoloUTtJU8SGJhiBxPnzsTWZ6Vsfz4Mx8amaydcUDJGGExvIXqBNRzpwkXh58z/oo5baK/wWA9F5h1hstAlN9Hg7WWcPMiR1rs/F7FDVYlWhf52w+DvJoHAldPm4m43hO4MTik8YXn7zcnNK+79TxgMfgNKDVqzpdnaHOVGeps9U56lx13oPne6m/1d/ZvyVFxOy8a3MZgJF0Ne/XeKHOKjhz6NS5twvmILK/uEYtRO4o8vavBf6t7ccB+SDAy8RsXiVeU6/xunqdtyreShBvq7d518M8ymE+uxHZnz3XFsWtBAWCkRDI+S+Q5Tdaw6yXX5zj5+ei6u7B7OJfTwPM/Ul8BX15BuULoOFLABzAX+Y9jfBSWle40gtSOt8XMgdVhe8TgAmO67i8T70E0po0h1CXsAWEumMEhTbixR79R2/7N/9AP3ykl1LkBeLLOp2LSO3AIxUAfEWekdZ/dVE6MVIQNQsgsJHvFC/Wsyx9KBUkvTt7mMiYSdNJT8RhJQTK2lHZguQ0Hp05IrNT2ni3BLyA0w8fKU2K4OmHzH6QCmKPs1Psw1GDeICfDfbJ0p0hJj/BWl4d4hPrh/pvbs5sBtWT6Frff7cpAQijXobRCrV9VLUR7QQ+C2qi1ZlNo3qOVw4mX7clgv3Bq97UCOolHi1Lga6CkHozejUImvN1rVW/3AL5dgQV6Fd6wR/wOvwOT+B74QRdILbEOOxXUyaYadQPdWhPfxck5HcX00YkFgpoPp7uaFk6ENLaXCi/R4vG5WjFRBKxsjo0RWiwXtX11I0j4FOOmiCRBOieCpisQ7qfNF4f3NoVNqIn1m7dDnp39WpzTOyvUU0Ez5l1VZcDr1zn9/6hq2bwPt8BAPv9PwPgkiVfoTK1Wsw36Xq3e96EN37wh/fxJafq1Ce5tLKoWh4t10bt1jnd1xf6Nf+WF1s42e0WuspLvN1X/TpRmZK6tEcUZfSpSXdGM5Zz+Sz/Dz7CJlzNan4Lu7Ebeq7XquQHv0Q/np/Mr9zP6Of0W+p3zu9Lvxd+3/r96vcv5AVNg0KhKCgFKoJE0DxoHTQCHYVOQ5eh29Ajfz//QH++f73/iP9l/y9Q01FUlAxVhWpELUR1o3pQI6gx1B3UN6hfUP9cCkDDwIINEx/asBgj2Io9OIwTOI9r+Ia/8FHQrpcatFevqWIDdpra7LbKjtk9s1DwBMl0sJ+j3MrdPMgxnuZFfuA3/qHCFC1ickr65b8p11M804vc6q0+6FeceDZ1xFnSJmuqS91pVVqfNqSd6WC6kTRk0RdHCEMd+rBHXcyLNbE3DsfxuBTf4l+k8079tbgmaGSPnRsdNmppYYQJO3zztc3F9rnBwz40rivPSM6amSdrsyeXoiaRf8BZfVXfGpEcURihiWiNWAq3wjF4Dl6Bt+A4/Aw+hi/h1/BH+JfulMMztVSwO0DhBvw3ltS2n0+T5PeucN1AYB0Q8o7+/R9oBN4nRmjZDZt0H3ubEsxGypMUuMeLLcyIFPBs7yEkX9hC5j1YPgt+HrifY1dwkHjAja4LlG4HYfBRHCeZoKRU8qWwHl2irEgDtV8ChPTGSgEHpyK4aLOjwjI4+owawyfsMO4IV9DTgeIwa+QrQ/9cF1E9UMHaoO/TLX8esKRlEM7iQtGynCfAtOYujQtlWcDLIQ/XwELiqijtpQ2EUu86U72JmcmwkobS7/m8S70glCe879RTJzyQ1KYwMlqp3F7N5Exlf0YHHT8vb5GOeoZcQnyDCCOm5tvq/NH59+ig/ScAdHSHC6SQLffHYGuy6A59+DjOgmmhLGxWe6fqhv5XfCgH+8RBXGvPaZRAaxLLVziyk8tu+UTt2FtUXJ/HHrSa9uJP8z+tw/dgSuDLBpiJRU6WEwDJ1m2kB3DIcUDMSIMrc1hmpTlApCU0KlXsVMb5pXTIcyCj9LwVN59d/YT0PrVaBNxEOjxKljCJ0Tk3A6fQaPZi8af22rMJBCif99uMPzqesn39wZvQ90H2F4ovFjX+R7rK8UewUTC/kRCH2z5boJSQu9TJ/Ps/EdqcgkFkOMkahwCLnKI0Rs7Y28Ddr6AJHNhNtjyIsd3BALE/6NPy9utEOKVgqo6GHAfPekPkTFi3DQ9WCwRqL9tRAQ3xKhv9ccDQPM+n0blA9iR0rK9ZNB/oaaC8k0Li94S9Ov5xfprK4Pf/fP/+S46NurQs+3kyfW4/BNmFmjsKT1WsgEaAQGklhvjRJV8prhzfSw9wMVx0ux3rl1v/uv2nRfDpGwJqWaR7shN09smIBhdmYZHnOTG+FgucZFpewIEBDA6zRFwKGGi1U23i+caRItzO3Lq49QZApCsCjLCyHDiDGXB4eNINyHse5apzVOTSrMkddMZPnl/YZX+wTmqKBWGBxh6YU7rr+HEIuyNKfwDrFlNOLqvthths4RUTVX7tPtugzS6xS8uEAc/73MdNRjP12diVN/UnBKA/paL2sd24cC30E+TQTbqKsuqYi3x0AElbdYbqREdTqmBGq04dTnnTaN+hViQ1s5Sm8/P9KZYmwWgFTMRyPBCZA74hsB8cgBhIcrQcoG3QRQy54Be0yNQAJOh9IvvXBqIZm0A9HAB+s7lJ4zEWaZOCm+fby9Jk+2wyMVcTXh8kDYh8y/+W9A1++O0jXd8+Fd347qrx9E7dyu3v499/64bidxZK574U5F0DHV0f3JBS/DakjEFGWrAx7jnL18ybJEVVympbrW+qmmVB/Urh5Eo5GMBqgMfqepklSXZ4GUvg4YzyVUeTabII/PPXLz/88KegK7y9+hr69bJcN/L858lELIRX8n8LNE7iTNB1LrjQlKVAUJW8oCJ8sdjji3AM2xjE4/2KPiDEBiQVDlasaCu4YOGw4PCzrp0Hei/DRDYBedTh4J/0bQ8dW7gqysKhT7XrHrd4peUfp9QgjvDpl7EiWHk2sRRkQ/GaLgWrcH0s8rf7h/ikV0YlgKRzPcEUPs6tYDBP0LoYIgJh7CPczUllXyybH+quFk1jAVQ0bUZxp5vgJtqeM/Kaww3bL1wq+4XtpI2r283LMg++N5BXBa5OSTk5AYSwgIYfaozJjk90UMlIGxwdkQMWZnQxCvdgDdJpGv1CyqMLfQUNeJOjhRgDQlpmgYmzpq6rL8J5oHdvKbN9v0TVSJaQipI2JmCsEawWf6WNU7FpkxlGWThUwztl3sU3IJBy8xZea32y2taAidCmYrEWniPGhrUtE/OE7zou8cIo6uShhzZoLg3OgCjbouP9E3rO4Z8LoRouBLfxzAOEJ7qp6zxjAoDrK7z/xTvqYLXOF66xzw5gcnRkq8juQ1EQFuxmc3Fk5r/hmp1naYdNFgreaSfrGp1CbHoMFiCOTxYMr4NopA9wyHEwdKExZGJsmqDwkqoqy1m1mQ9UpMFD44rZkPdiJjvbku/UbcarfHd6lhFRn091xufGs0oUGQFlijGOLmIKmxUOyrD0iQAhG953S1NVTVcCA6yHKHwkrmzMelK2cajHHmWD4xntxcCerqCrbzDckUVZXISzDcz2zh8Q0jEsxxiDFZHtTIkrwOCyGAdGE4yk9bG/Va6DvdNT2vAw0jNv309kqMOIliWUNEDFlyWPvlWmSoOFc5OEEFdVMrOsZE2gK4t1+30QkgYj27FAMX5wu36FF7PMhr1+VY26/XJsaGV1C8Aqx+SCMOeBsiIG8SimwjixHnzdTOte45xThe2PsxMWV3AJ+uYJY2SeIQyRkJUnv+h72gsWuSMVtOdun/xJrjd9OjGwOjyRu7fJhLMnSC7qysuj2JHG3qahPb/Uus6cRRyG6aA6Bun4wO80MSAEe+Wf+ZAdYrFc2HYdgpMsrap/v77rh2U5vrTYSxGqqSpd5sGbzott3gj3MYMaeQF2XTS9Ib9UoOmsRCIaL2bEch3k+y7kA2E/wWlnPG3AaTG5dAbkiGDlYuowJjv79ddftgiaptQRCbhYiVYIJusN4lNhFbD1c5sOK6XrmKM698vOoJfnD+lul/4qulwgG1GpPKPrWysFUOomhq9vt5v3t3enMabbl1xW3ajUbjFRieygpWBV1O5v62qiUjYgSmxU8tJo6R57LRvssjwdddI8qSqaJyaocLO2tQn/F5m4h+CJQHZ6wRk9SWOiy8tzuKf5EYXpxvOkKM60HVW+BEg3UNzTvYjuDkWbwoIgUFuelUUuquVChpLoZnzZ3ISx0HRd5sJlQalQhA2u6OTKa4RXz3u9fr/HihIXZ1nu6Y1WgmgDY8TjTFcyUvx4Mc0nV73VenUMYgSF2XrnwXoV2swNzzJPaxwtXWrK6K5WgL2AP7l7s6qagKZeUJEeD407ytcADT9C2OZrze/zBG7sKUfRIJ2SbhO2sjvLuLVy8QNEYVs9HXIcaFO5SqmbGLfuz68VLXOxSLOQv2vlrGwuQws88Ojq7AHkFSkprgX3kAYigkfJJ9k/5we9wFyStWXTPCR08wXtnquvvtg3ZmAhJLldhPTatykY/v43Naaleb69fOJtShOP7pxNFtNqAghpyMhcv1bfWa/C+KqXm5dsf9N+n05k6QNx/k9ZUpSwOhVdV3hpsfB9AOWSe5/pmhHCK/l53kOkD9PDb4IXqrhudPOFenANWOadalZsS6nxz63bkm1SYpg4VmZW8wAs7DNSxSGtbsOr6hEv6yH+jkHnMTKJV7fMg7FjuNjxGHBqXwF/fKKjAmgfwZjOenAAQ1MYlsqEBJW9eYiGSo4sMyCxUghnwA2OgRTWgeFkwACaxhI0ECwzzjzXhYGDCfSnXMuqG32a/kY6Y6ZyBPdxu8D6HYL9ZAmYF/7z5bqP9Iwf5Jz4xwNzx1ThKH+QvJHC/JO4+LMkDRVPhlH+dFbeO/9sPufpwZewUdAWLCWUc8lJc23qhJPBdRA0HKbDClMymY0v38Gn1CcY6TgKQr3ZzhWUYOggre8My6pHAy8skkQ2dNukcCmER7Skp4O2dY6JcuPsd2nLtgVfh76vomiA7Fi4dSNJtk7BSqN6zbPX8XRihiv1mtIMXBv3oDv5VUzVSKp3xa/MzWo4qsIVvNYhQCBqkjL5D+A9oUL3HQCuYi9bqS53ItiSpZa7F6c+3eajXi8M/cBEmLivJQJIKghJGGv9PFabyrgiKnprEt5r/arOsdsqybAYhWecu31w3BKU51CTVQuvFw8J+jQeDss0cWwiHkNGV9i7eWJ5qsJBbSAlndT8U9zMxKdvdVtS9i1ymM4rgRCelDdlql1lHBchN8CTh779KGZCWHWbxjWsWsWffsvXg43w2kLojRw87n8f58CVAfvBU9mduVHDsgwfm6xZ4HJ/WmCL9aXu5+NJXbJlrgA6p4VVJr6oNdPOwdEigvCkxvjCGDVThsJoEGlK10IZN7KE3yJ4+T+7yj+aASUFXSNoXCdHmOUn+fjKKwYpo3JtFV7zLE1/lgs78kENFnbFTCoXT23hFzl/KnY5oK6uK/o57R242Cm4IfVd0h3GGCfOUB00wHzsOe024Eho/xvQRYagAuvBVVfjSuvTtG44pQExiMM1cMYhQlSLcIS3mfxNue1GvHOCg7LUtPoPYxtCw5CbqvoMDYWweFwLY6FAiwSCG7RzkdjNViR0kLtWFPCcmN6uOKw6KiVHV9a3qCXJ+rOUBQcznpiZIc+8ktUu0VpnGSLU5Afg3VUU0G1TtmWImwKvV9SWwNDsAzfgHN1RApavqai3bGVFl8HKwVjr2xTLlN+iKj+VqKP6DEKhFZpiHo91XdS7DHf6oDZLDWW4h16BrSA7D+CIe9gwLcdxV8dQNWZs2MFRiSVyk/mYpJUhX4tGungOsSJKEcNyBuYWF66oOmzoa+ZgM1vzVrODoCCxvPQPtIq3pmuEDCwTJrxkN/f4XUfXteSBi2rP89oYijjAwRJngdnADDjMcR7oaadW0hq4hmwF0zgVX7C2NYlBQwDmFo9hzxhADmumN7Rsrg7Rut4D3G1eWcJCyHcgCatSMlnC8/VMkG1AcJiBs17nzHbSeWdlLaVxYgtt41IpE2mBcIPSii+4FTeR7/PFH542MD1Fitg6lOu/EFzxd+8AAabhmLoZuPA6U61Tkjh6iuIxzTGS2UNSXGxb2Nbbw5GS5Nbl62pvwEao2s3n3lHorKABdjtVFThzbT3GGzzcQi9CPnMsYJiOSWiXJ3KNvnxIcIeUUbqyvNrzpeg4cJTmtBgBQuBoshb0uPZ7FzKmCE7IlPKO6k76eySiznzF//FH86OY6Fz7IzfcoVyZys7NdLB5lJMw3KmYClgmAb+PN02FDc4dtgJY0sQdQ0CrLKUv3xFKGd8RHhqTiKJDDXfSK53usdWxORlHftZhmxsy9bxR25TC40K4GKZZEAmwpCWFLHWTrwF3YRHqnmwBS44gsFxynaqFxwQOcbr8U5cqXJwaUVWT2yXZPOSjMwIDssBDnzzXJ6Z1yqB9h4ceMcbwNHYcBAPLz5yQ+mkorfFTcZUFhKRDNo8yDClqlMRp1W2rrgk4Sf4LhT3xd0J2GLfTaTu+sOt09lAzHOuTaYB6COQ4Qdj3tEQCVh4QjS5pFOejsMOGvkUhJdZiS2ybRHoW+OFSnsD+ucryS6+MgOukSqVOo+IvjgdCw1GVCVyQfMTKwYK4qlJATnRdEk6qNelb7Q6x+jnEBiboi91c/GZzwRY1PXMgl9s0pxEPIS3IIo1orKHUtmKnNBCYdRJJAafKFehlryvcr4jD2465WrdU8S084lzHmhaGfL7AuZwjKog0lhse2BZCDelgeeZmcobSFnC4T6sCDini2I0GmHH8znEn2WWEA9FodGFhWukcNXChSi31AFcalkC6ICiqKObI5FtDr2qkLFGMekN3kWWq686z9rSDbFX4N39cuqOBM+9izPWfaUhryOGIJvBTha8S/dA55YPhf6vNrmPszsT22vkPqmjjVtDCUbJEiTwG7+4zDlKrOJr2vHh8mgZROpoGWaNaXPzukwSzg06pRqu5KX9y5JiyBMjKfvXuy/fPX+M6Lvstc/XH4/8uK85nc7MN/A5NOd3enrP+e4c+Q83dPiJZ8poFai9ACNYh+61fbf4KvAMI/Y8NbOJ49xZ1fekQZxt85wQwdEBpFjYyq3YnPZQd4/lxCJFPIaTiGYo4iAlngue8D3JRaM4qyBQEibOOewfXb8SNYhcr4MswT7S25LIaZ8Ez3iq+UyKh7P/088IFVBsteJLRUYK6sgb8vfC2h4UEEwHDuxIX/WWPJuNxEhiapojjmx3XpWlV/V6HzMxFXU3JQLjw4cYnSUmy4fqNYQ4GpHUITlWrtT+qlYu5c5BTGwZpHgSuhOVPQXaQLWdaO3D2mMbm3PvCM/W2q+c6OaODBDjy0+4Q6m7/gdV39jX+5Qb+xW7eFpZpdMagRlW6gMmeXnM+syzXZBLQvmHbP/m4EuXiN7iAnp+EoUewRBcpgeE2ySpkovoUQlIiUpqrshAODU8hpJyVQiWNiK84T7QGw4zcZIJdR1c0VYIVg2FnXbkdnMg7HTnXi5Kjh13w72um5iaoDeA9zxsOZ9XeCHUmzgKOMk+FBlt43Vkr+Ve6hEhtbqEGEbNlDsgYNLGydKwBn57cJoDXYmgcISefNbpl6hKIwpqH/vdOv9t01F4pgoa9TsTtrSGc/ZSVQTnpV+s09wdW7+5RcqJ0B/hw+h4+kWfXGB9ervF3n66WOK8qUmCEhEYZMrJFw1EjA2kkrZomNCYcEE/U3mEjoOxF6taptVhM1hz8KvmQQ4Uc7hPw49ESDun1VlYguBi++m9wiZ5W1WGw8qafyx/G/eLklL6+RDmPq70qk6J61v/8pvo9vPL+osFeY+JoGjGInsMpp2JgRDePem6Pcg34MMJptUQQaiAnlUfCvReDYMfDZ4IhHY6RFveOAbwfHp1aE+emJW2AE1pQJwQTvFj6MCeN/KTwyU96Haetlr9CQOo+Nz3kw12Ya+L0C93PQXtBzwT+2NA4fN795tOLZ88hjpzWBt1RgEUXDuQ6aeO3YGi+f+YyOZ8ViBryFm7MLUryb8O8uEU3OIjEvu7bdV0BuB0AOJ+uswDKzNgoFuq3dhb58woTxwoGIT/caszJ0NOhInT4ENda3COrhl08RsHkTJbYTnDcUUcJGqYPapaibH0cNBAiNNFX7XZqrdD9TBpwsbqcx0kS592lcWAHsZ0hBiijkdgqI2TbFYrfAFkFalT0AaUAGf4p6SD8BfBS3MrxvDAei9m6RWHv5EqD7rNFLZ4leOjx7zGgps5mDAZrztKmegnrfKXzm9lWtic/5nq1yTTzTQqAeJq/KXsiOH/XQJ/zB2kFLb5LPyg2GlzWtfi+y1zi9Wne5+zzmFARWEFIyeiOdmJRV/wB/pgCmSi8N/1jWAayDCE79Q+gE/3WCxDMzVkTLAVWSvLcNc02+fKVA9RLU9etZyULcoU10xZAWeZMEca+u42yBPgfFMzrhLJA6Xbbdvt3OFvRhklOKfX7Igr5w8rvTtdDaKxIe71Qy+wBGelkd5ZSR7lIrPfRiGqjLZfQNec+dyyZxJrDCTvC2fRyw39h63LCGTVJQBCb2ftgJv7+GD8A9st+SX351k0s1+joQM/SiX+8/5lY2jNwENcMEovbgv+aff/TJ3PSZf/4NPK76Z3+Uyh8c73dZGqH8rj2+mY8ip3J2gCHJIUI4APZyXhgaGiiUAqDbRwj7DR6JdFLImNUlwo/jN5e9uiafIuwA43ly8ACuI3z5ZIyuGp9HFiDP4xu4V6AISsImD99U1bHYwGxowRTdCVSay6qlAkycraHdO8Lk0RojhnDIZxAgWZbdqI6cgbxtVtW/Tqh4aIfLJTuuUR92ELIGh6lktoDtwVn2SoqTdbDOdsIR15vuQUAsJh5oxaTO7GYZpnMSC7jN3413ejvQ+GUKcJeZF3TWhwrbM0qQsuo2wwZ8GG3R26pNcHG9+tWiQAXWXh3EYjhhsF3/lQ4JXlcbaD9uM9TlF336verArJ+678fA3E/4r+t4X73NMmjkFtRdyZyc+Lg82L18bDkLK3MUCSrkc+Lbt/TTPWuHQ8B2L5DbS+LKoMLvrV9xM0A+PDT4n/k+d4jG/b9yv/DcasWlTE0EfyWA1P7foD7By4NqUU02y/Dyy9RCNcePkrdz0S9IeWJjTFx/GpNMoFc6RY5hoz24JmF0PQv+jNEsq3UraNIaQ4Q61om6RsAkBv2D44YkietsTz2bnzt2/Q0FYMryT3lUEVuPUlY7UbFG+pJiHU6wZb2OliPjJWwut8urI3lKPOoXmbhqUmC0bHAdK8aC00/Gd8RyFomWipKFGeoTSCfixPxHwiQR/JUp8VRHMzlRCu63/wk8viR+2myPJxtP/4KYW9luL2E6n48Hsfa2lgxd+PP5XjrakKCpTAI9RCGVmiHTqiBxvqhHKSgdhMBP+SRuUYjFcWAUDicjyWgCwogA4g1uUaBdFZlWWVbN7f3la5nfxGW1f2AR9bhZ7hdRwGig043M4kd3mp2qc2hJxYDr+a3eRIjkkdBj0hefDmpORm1V50tZQJrqCrp6b8RY7RACCL68naHBk8eBRANdHzMVzJV2CYx/sJM0QXPnPYMYvPj9zTxXpndBglVlHC7Hs9YcamfJedRDokxWa/a6KnduB1fU+EpY9Dy5kHkBEHTS+KDNi1ymJS090oHCvdjE2ASfFvzOpwId9fshzNPfN7WUkomqXkdToS7YT+cSTy0HWMmcj9SPgQ0mwkW4+TXHl1IB3P6kA8aLABerultLTHybS3T8n6tpDWDutiFcdSaZKZ/k6woxnMRQ41eJnmlSfRqlFoTHP6ulaH4udaMKnfXKgjbW2tBjc5aK0ql1tqgspJmPsC+UmqoQk81HBrKYhd2jDCBqoILB+a+zcI9qjbUl6zH2RdNo4Sas8p0mpNhNg91NwjApDY2h6gTpKr1obpaKXdwf0n6+quK1bFjxWb7ENV/gC3H7HY99rGvfjUYyKRDhAjZayTM2YvA9O5W858FAXy41RAm6ivsWwqVbntqmYd7/DwGMhVIYECaYN7HUXSxBA7d6GPTaCzzNmqmk8eQ7G83UNuw8yC88lbsJnF0h4F0jLtvZEIYOXiI8fxdGPrLshWHz5/qBnY/lbyIdPL6eHfo2wMA) format("woff2")}
:root{--grund:#eaf0f4;--flaeche:#fff;--tinte:#14304f;--leise:#526a82;--linie:#c9d6e0;--schild:#1b4a8a;--schildrand:#fff;--akzent:#1b4a8a;--aufakzent:#fff;--warn:#b3261e;--warnfl:#fde3df;--druck:#dfe8ee;color-scheme:light}
:root[data-t=dunkel]{--grund:#0f2137;--flaeche:#18304b;--tinte:#eaf2f8;--leise:#a3b8cc;--linie:#2e4a68;--schild:#235aa6;--schildrand:#fff;--akzent:#8ec5ee;--aufakzent:#0f2137;--warn:#ffb4a8;--warnfl:#4d2730;--druck:#213d5c;color-scheme:dark}
*{box-sizing:border-box;margin:0}
html{-webkit-text-size-adjust:100%;background:var(--grund)}
body{font:400 17px/1.4 FG,system-ui,sans-serif;color:var(--tinte);background:var(--grund);min-height:100dvh;-webkit-tap-highlight-color:transparent;overflow-wrap:anywhere}
button,input,select,textarea{font:inherit;color:inherit}
button{background:none;border:0;padding:0;cursor:pointer;text-align:inherit;touch-action:manipulation}
:focus-visible{outline:3px solid var(--akzent);outline-offset:2px;border-radius:4px}
h1{font-size:26px;font-weight:700;line-height:1.15;letter-spacing:-.01em}
h2{font-size:19px;font-weight:700;line-height:1.2}
h3{font-size:16px;font-weight:600}
[hidden]{display:none!important}
.leise{color:var(--leise)}
/* Rahmen */
#kopf{display:flex;align-items:center;gap:12px;padding:calc(12px + env(safe-area-inset-top)) 16px 8px;max-width:1700px;margin:auto}
#kopf h1{flex:1}
#main{padding:4px 16px calc(96px + env(safe-area-inset-bottom));max-width:1700px;margin:auto}
#stand{font-size:14px;color:var(--leise)}
.rund{width:44px;height:44px;display:grid;place-items:center;border-radius:50%;flex:none}
.rund:active,.zeile:active{background:var(--druck)}
svg.i{width:24px;height:24px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;flex:none}
#nav{position:fixed;inset:auto 0 0;display:grid;grid-template-columns:repeat(6,1fr);background:var(--flaeche);border-top:1px solid var(--linie);padding-bottom:env(safe-area-inset-bottom);z-index:5}
#nav button{display:flex;flex-direction:column;align-items:center;gap:2px;padding:8px 0 7px;font-size:12.5px;min-width:0;color:var(--leise);position:relative}
#nav button[aria-current]{color:var(--akzent);font-weight:700}
#nav button[aria-current]::before{content:"";position:absolute;top:-1px;width:44px;height:3px;background:var(--akzent)}
.zahl{position:absolute;top:4px;left:calc(50% + 8px);background:var(--akzent);color:var(--aufakzent);font-size:12px;font-weight:700;min-width:18px;padding:0 5px;border-radius:9px;text-align:center;line-height:18px}
/* Emailschild mit dem Datum */
.schild{background:var(--schild);color:#fff;border-radius:12px;box-shadow:inset 0 0 0 4px var(--schild),inset 0 0 0 7px var(--schildrand);padding:15px 22px 13px;text-align:center;position:relative;flex:none;min-width:132px}
.schild::before,.schild::after{content:"";position:absolute;top:50%;width:6px;height:6px;margin-top:-3px;border-radius:50%;background:#fff}
.schild::before{left:13px}.schild::after{right:13px}
.schild b{display:block;font-size:58px;line-height:.92;letter-spacing:-.03em;font-variant-numeric:tabular-nums}
.schild span{font-size:16px;font-weight:600}
.datum{display:flex;gap:16px;align-items:center;margin-bottom:22px}
.datum h1{font-size:30px}
.uhr{font-size:22px;font-weight:600;font-variant-numeric:tabular-nums}
/* Abschnitte und Zeilen */
section{margin-bottom:24px}
.kopfz{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:40px}
.liste{background:var(--flaeche);border-radius:10px}
.zeile{display:flex;align-items:center;gap:12px;width:100%;padding:11px 14px;min-height:52px}
.zeile+.zeile,.liste>*+.zeile{border-top:1px solid var(--linie)}
.zeile .txt{flex:1;min-width:0}
.zeile .zeit{width:50px;flex:none;font-variant-numeric:tabular-nums;font-weight:600}
.zeile .zeit small{display:block;font-weight:400;color:var(--leise);font-size:14px;line-height:1.2}
.zeile small{font-size:14.5px;color:var(--leise)}
.vorbei{opacity:.5}
.leer{padding:14px;color:var(--leise)}
.tagtitel{font-size:16px;font-weight:700;margin:18px 0 6px;display:flex;gap:8px;align-items:baseline;flex-wrap:wrap}
.tagtitel span{font-weight:400;color:var(--leise);font-size:15px}
.tagtitel.heute{color:var(--akzent)}
.marken{display:flex;flex-wrap:wrap;gap:4px;justify-content:flex-end;max-width:45%}
.marke{background:var(--f);color:#14304f;border-radius:6px;padding:1px 8px;font-size:14.5px;font-weight:600;white-space:nowrap}
/* Knöpfe */
.kn{white-space:nowrap;display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:46px;padding:8px 18px;border-radius:10px;font-weight:600;background:var(--druck)}
.kn.haupt{background:var(--akzent);color:var(--aufakzent)}
.kn.rot{color:var(--warn);background:var(--warnfl)}
.kn.klein{min-height:38px;padding:4px 13px;font-size:15.5px}
.kn:active{filter:brightness(.93)}
.knr{display:flex;gap:10px;flex-wrap:wrap}
.reiter{display:inline-flex;background:var(--druck);border-radius:10px;padding:3px}
.reiter button{padding:7px 16px;border-radius:8px;font-weight:600;color:var(--leise);min-height:38px}
.reiter button[aria-pressed=true]{background:var(--flaeche);color:var(--tinte)}
.leiste{display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin-bottom:12px}
.blatt{display:flex;align-items:center;gap:2px}
.blatt b{min-width:8.6em;text-align:center}
.wahl{display:flex;flex-wrap:wrap;gap:7px}
.wahl button{border-radius:8px;padding:7px 13px;min-height:42px;font-weight:600;box-shadow:inset 0 0 0 1.5px var(--linie);color:var(--leise)}
.wahl button[aria-pressed=true]{background:var(--f,var(--akzent));color:#14304f;box-shadow:none}
.wahl.neutral button[aria-pressed=true]{color:var(--aufakzent)}
.sieben{display:grid;grid-template-columns:repeat(7,1fr);gap:5px}.sieben button{padding:7px 0;text-align:center}
/* Fahrten */
.fahrt{padding:12px 14px}
.fahrt+.fahrt{border-top:1px solid var(--linie)}
.fahrt .oben{display:flex;gap:10px;align-items:flex-start;margin-bottom:9px}
.fahrt .oben>div:first-child{flex:1}
.fahrer{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.fahrer button{border-radius:8px;padding:6px 11px;min-height:50px;background:var(--f);color:#14304f;font-weight:700;line-height:1.2}
.fahrer button small{display:block;font-weight:400;font-size:14px}
.fahrer button.offen{background:var(--warnfl);color:var(--warn)}
/* Haken */
.haken{width:30px;height:30px;border-radius:50%;box-shadow:inset 0 0 0 2px var(--leise);flex:none;display:grid;place-items:center}
.haken svg{width:18px;height:18px;stroke-width:3;opacity:0}
.an .haken{background:var(--akzent);box-shadow:none;color:var(--aufakzent)}.an .haken svg{opacity:1}
.an .txt{text-decoration:line-through;color:var(--leise)}
.spaet{color:var(--warn)!important}
/* Planer: eine Spalte pro Person */
/* Kalender: Farbe je Person als Kante und Punkt, --k kräftig, --b blass */
.pkte{display:inline-flex;align-items:center;gap:3px;flex:none;font-size:13px;line-height:1}
.pkte i,.legende i{width:11px;height:11px;border-radius:50%;background:var(--f);flex:none}
.karte{position:relative}.karte::before,.kachel::before,.blk::before,.mt .me::before{content:"";position:absolute;left:0;top:0;bottom:0;width:5px;background:var(--k)}
.karte .txt svg.i,.kachel svg.i{width:15px;height:15px;margin-left:6px;vertical-align:-2px;color:var(--leise);stroke-width:2.2}
.liste:not(.karten)>.karte:first-child::before{border-top-left-radius:10px}.liste:not(.karten)>.karte:last-child::before{border-bottom-left-radius:10px}
.karten{background:none;display:grid;gap:6px}.karten>.zeile{background:var(--flaeche);border-radius:10px;border:0!important;overflow:hidden}
.marke.alle{background:var(--druck);color:var(--tinte)}
.filter{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:14px}
.filter button{display:flex;align-items:center;gap:7px;min-height:38px;padding:4px 14px 4px 11px;border-radius:19px;font-weight:600;font-size:15.5px;background:var(--flaeche);box-shadow:inset 0 0 0 1.5px var(--k)}
.filter i{width:10px;height:10px;border-radius:50%;background:var(--k)}
.filter button[aria-pressed=true]{background:var(--b);box-shadow:inset 0 0 0 2.5px var(--k)}
.wahl .wa[aria-pressed=true]{background:var(--tinte);color:var(--grund)}
.kl{flex-wrap:nowrap}.kl .reiter button{white-space:nowrap}@media(max-width:899px){.kl .reiter button{padding:7px 13px}}.kt{display:flex;align-items:center;gap:8px;flex:1;min-width:0}.kt h1{white-space:nowrap;min-width:9.500em}.pf{display:flex;flex:none}
.kl>.kn{margin-left:auto}
.schweb{position:fixed;right:16px;bottom:calc(80px + env(safe-area-inset-bottom));width:58px;height:58px;border-radius:50%;background:var(--akzent);color:var(--aufakzent);display:grid;place-items:center;box-shadow:0 3px 12px rgb(12 39 72/.32);z-index:4}
.schweb svg.i{width:28px;height:28px}body:has(.schweb) #main{padding-bottom:calc(156px + env(safe-area-inset-bottom))}
/* Die nächsten sieben Tage */
.woche{background:var(--flaeche);border-radius:12px;padding:4px 16px}
.wz{display:grid;grid-template-columns:64px minmax(0,1fr);border-bottom:1px solid var(--linie);min-height:62px}
.wt2{padding:11px 0;display:flex;gap:6px;align-items:baseline;align-self:start;font-size:17px;line-height:30px}.wt2 span{font-variant-numeric:tabular-nums}
.wz.we .wt2{color:var(--akzent)}.wz.heute .wt2 span{background:var(--schild);color:#fff;border-radius:8px;min-width:30px;text-align:center;font-weight:700}
.wk{display:grid;grid-template-columns:repeat(auto-fill,minmax(215px,1fr));gap:6px;padding:9px 0;align-content:start;cursor:pointer}
.frei2{grid-column:1/-1;color:var(--leise);font-size:15px}
.kachel{position:relative;display:flex;align-items:center;gap:8px;min-height:38px;padding:5px 10px 5px 14px;border-radius:8px;overflow:hidden;background:var(--b);color:var(--tinte);font-size:16px;line-height:1.2;text-align:left;cursor:default}
button.kachel{cursor:pointer}.kachel>span:not(.pkte),.kachel .txt{flex:1;min-width:0;hyphens:auto}.kachel b{font-variant-numeric:tabular-nums}
.kachel.auf{background:none;box-shadow:inset 0 0 0 1.5px var(--linie)}.kachel .haken{width:22px;height:22px;position:relative}.kachel .haken::after{content:"";position:absolute;inset:-9px}.kachel .haken svg{width:14px;height:14px}
.legende{display:flex;flex-wrap:wrap;gap:4px 16px;padding:11px 0 9px;font-size:15px;color:var(--leise)}.legende span{display:flex;align-items:center;gap:6px}
.wz:nth-last-child(2){border-bottom-color:var(--linie)}
/* Woche als Zeitraster */
.raster{background:var(--flaeche);border-radius:12px;overflow:hidden}
.rb,.rs{display:grid;grid-template-columns:42px repeat(7,minmax(0,1fr))}
.rb{border-bottom:1px solid var(--linie);row-gap:3px;padding-bottom:4px}
.rk2{padding:9px 4px 7px 8px;display:flex;flex-wrap:wrap;gap:0 7px;align-items:baseline;align-content:flex-start;font-size:16px;grid-row:1}.rl{grid-row:1}
.rk2 b{font-size:20px;min-width:32px;text-align:center;border-radius:8px;line-height:30px;font-variant-numeric:tabular-nums}.rk2 span{color:var(--leise)}.rk2 small{width:100%;font-size:13px;color:var(--leise);line-height:1.2}
.rk2.we b{color:var(--akzent)}.rk2.heute b{background:var(--schild);color:#fff}
.rb .kachel{margin:0 2px;min-height:28px;padding:3px 6px 3px 11px;font-size:14px;border-radius:6px;gap:5px}.rb .kachel svg.i{width:13px;height:13px;margin-left:4px}.rb .pkte i,.blk .pkte i,.mt .pkte i{width:8px;height:8px}.rb .pkte{gap:2px}
.ferien2{margin:0 2px;padding:2px 10px;border-radius:6px;background:var(--druck);color:var(--leise);font-size:14px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.rs{height:max(calc(var(--n)*41px),calc(100dvh - 330px))}
.rstd{display:grid;grid-template-rows:repeat(var(--n),1fr);font-size:13px;color:var(--leise);text-align:right;font-variant-numeric:tabular-nums}.rstd div{padding:2px 7px 0 0;line-height:1}
.rt{position:relative;border-left:1px solid var(--linie);display:grid;grid-template-rows:repeat(var(--n),1fr);cursor:pointer;min-width:0}
.rt>[data-v]+[data-v]{border-top:1px solid var(--linie)}.rt.heute{background:color-mix(in oklab,var(--schild) 5%,transparent)}
.blk{position:absolute;margin-left:2px;border-radius:7px;background:var(--b);color:var(--tinte);padding:3px 6px 2px 11px;font-size:14.5px;line-height:1.18;overflow:hidden;display:flex;flex-direction:column;align-items:stretch;justify-content:flex-start;text-align:left;hyphens:auto;box-shadow:0 0 0 1px var(--flaeche);z-index:1}
.blk b{display:block;font-weight:700}.blk small{display:block;font-size:13px}.blk.eng{padding:3px 3px 2px 8px;font-size:13.5px}.blk.eng small{font-size:12.5px}.blk.eng::before{width:4px}
.blk .pkte{margin-top:3px;gap:2px}.blk.kurz{flex-direction:row;flex-wrap:wrap;gap:0 6px;align-content:flex-start;justify-content:flex-start}.blk.kurz .pkte{margin:0 0 0 auto;align-self:center}.blk.vorbei,.kachel.vorbei{opacity:.6}
.blk.mehr2{justify-content:center;background:var(--druck);font-weight:700;padding:0;text-align:center}.blk.mehr2::before{display:none}
.jetzt{position:absolute;left:0;right:0;height:2px;background:var(--warn);z-index:2;pointer-events:none}.jetzt::before{content:"";position:absolute;left:-4px;top:-4px;width:10px;height:10px;border-radius:50%;background:var(--warn)}
/* Monat */
.mt .pkt{display:flex;gap:4px 5px;justify-content:center;flex-wrap:wrap}.mt .pkte{gap:1px;font-size:10px;font-weight:700}.mt .pkt em{line-height:6px;color:var(--leise)}
.mt .me{display:none;position:relative;background:var(--b);border-radius:4px;padding:2px 4px 2px 9px;font-size:13.5px;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600}.mt .me::before{width:4px}.mt .me small{font-weight:400;font-size:12.5px}
.mt .me.auf{background:none;box-shadow:inset 0 0 0 1px var(--linie)}.mt .me.weg{text-decoration:line-through;color:var(--leise)}.mt .me.rest{background:none;color:var(--leise);padding-left:4px}.mt .me.rest::before{display:none}
.monat{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));background:var(--flaeche);border-radius:10px;overflow:hidden}
.monat .wt{padding:7px 0;text-align:center;font-size:14px;color:var(--leise);font-weight:600}
.mt{min-height:56px;padding:4px;border-top:1px solid var(--linie);display:flex;flex-direction:column;gap:3px;align-items:stretch}
.mt>i{font-style:normal;font-weight:600;font-size:15.5px;width:28px;height:28px;line-height:28px;text-align:center;border-radius:7px;align-self:center}
.mt.frei>i{color:var(--akzent)}.mt.aus{opacity:.38}
.mt.heute>i{background:var(--schild);color:#fff}
.mt[aria-pressed=true]{background:var(--druck)}
.serie{display:grid;grid-template-columns:1fr auto auto;gap:8px 10px;align-items:center;width:100%}.serie span{font-weight:600}
.marken.links{justify-content:flex-start;max-width:none;margin-top:4px}
.neben{margin:-6px -8px -6px -6px;color:var(--leise)}
/* Aufgaben im Planer: Umriss statt Fläche */
.tage{display:grid;grid-template-columns:repeat(7,1fr);gap:5px;text-align:center}.tage span{font-size:14px}
.tage button{min-height:48px;border-radius:8px;text-align:center;font-weight:600;line-height:1.1;box-shadow:inset 0 0 0 1.5px var(--linie);padding:5px 0 2px}
.tage button small{display:block;height:12px;line-height:12px;font-size:13px;letter-spacing:-1px;color:var(--leise)}
.tage button.h{color:var(--akzent);box-shadow:inset 0 0 0 2px var(--akzent)}
.tage button:disabled{opacity:.3;box-shadow:none;cursor:default}
.tage button[aria-pressed=true]{background:var(--akzent);color:var(--aufakzent);box-shadow:none}.tage button[aria-pressed=true] small{color:inherit}
.di .reiter{display:flex}.di .reiter button{flex:1;padding:7px 4px;text-align:center;font-size:15.5px}
.ptag .tagtitel{margin-top:0}.ptag{border-radius:10px}.ptag.ziel{outline:3px dashed var(--akzent);outline-offset:4px}
[data-zieh]{cursor:grab}
ol li,ul li{margin-bottom:4px}
/* Packliste */
.kat button{min-height:50px;padding:9px 17px}.rand{box-shadow:inset 0 0 0 1.5px var(--linie);margin-bottom:16px}
.balken{display:block;height:6px;border-radius:3px;background:var(--linie);margin-top:7px;overflow:hidden}.balken i{display:block;height:100%;background:var(--akzent)}
.rk{display:flex;align-items:center;gap:8px;margin:0 0 10px -10px}.rk>div{flex:1;min-width:0}.rk h2{font-size:22px}
.rst{display:flex;align-items:center;gap:12px;margin-bottom:14px;max-width:820px}.rst .balken{flex:1;margin:0;height:10px;border-radius:5px}.rst b{font-variant-numeric:tabular-nums}
.pack .pt2{display:block;width:100%;padding:4px 0}.pack .txt{text-decoration:none!important}.pack.an .pt2{text-decoration:line-through}
.pms{display:flex;flex-wrap:wrap;gap:5px;margin-top:3px}
.pms button{min-width:42px;min-height:36px;padding:3px 7px;border-radius:7px;font-size:14.5px;font-weight:600;text-align:center;color:var(--leise);box-shadow:inset 0 0 0 2px var(--f)}
.pms button[aria-pressed=true]{background:var(--f);color:#14304f}
/* Eingaben */
.neu{display:flex;gap:8px;margin-bottom:14px}
.neu input{flex:1;min-width:0}
.feld,.neu input{width:100%;min-height:48px;padding:9px 13px;border-radius:10px;border:1.5px solid var(--linie);background:var(--flaeche)}
textarea.feld{min-height:92px;resize:vertical;display:block}
select.feld{appearance:none;background-image:linear-gradient(45deg,transparent 50%,var(--leise) 50%),linear-gradient(135deg,var(--leise) 50%,transparent 50%);background-size:6px 6px;background-position:calc(100% - 19px) 21px,calc(100% - 13px) 21px;background-repeat:no-repeat;padding-right:34px}
.feld::placeholder,.neu input::placeholder{color:var(--leise)}
label.f,.f{display:block;margin-bottom:14px}
.f>span{display:block;font-weight:600;font-size:15.5px;margin-bottom:5px}
.zwei{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.schalter{display:flex;align-items:center;gap:12px;min-height:46px;cursor:pointer;margin-bottom:6px}
.schalter span{flex:1}.schalter span small{display:block;color:var(--leise);font-size:14.5px;line-height:1.25}
.schalter input{appearance:none;width:48px;height:28px;border-radius:14px;background:var(--linie);position:relative;flex:none;cursor:pointer;transition:background .15s}
.schalter input::after{content:"";position:absolute;width:22px;height:22px;left:3px;top:3px;border-radius:50%;background:#fff;transition:left .15s}
.schalter input:checked{background:var(--akzent)}.schalter input:checked::after{left:23px}
:root[data-t=dunkel] .schalter input:checked::after{background:#0f2137}
.farben{display:flex;flex-wrap:wrap;gap:9px}
.farben button{width:40px;height:40px;border-radius:9px;background:var(--f)}
.farben button[aria-pressed=true]{box-shadow:0 0 0 3px var(--flaeche),0 0 0 6px var(--tinte)}
/* Fenster */
dialog{border:0;padding:0;margin:auto auto 0;width:100%;max-width:100%;max-height:92dvh;background:var(--flaeche);color:var(--tinte);border-radius:16px 16px 0 0;overflow:auto;overscroll-behavior:contain}
dialog::backdrop{background:rgb(10 26 45/.55)}
.dk{position:sticky;top:0;background:var(--flaeche);display:flex;align-items:center;gap:8px;padding:12px 10px 8px 18px;z-index:2}
.dk h2{flex:1}
.di{padding:6px 18px 18px}
.df{position:sticky;bottom:0;background:var(--flaeche);border-top:1px solid var(--linie);padding:12px 18px calc(12px + env(safe-area-inset-bottom));display:flex;gap:10px;flex-wrap:wrap}
.df .haupt{flex:1}
.fehler{background:var(--warnfl);color:var(--warn);padding:10px 13px;border-radius:8px;margin-bottom:14px}
#toast{position:fixed;left:50%;transform:translateX(-50%);bottom:calc(84px + env(safe-area-inset-bottom));background:var(--tinte);color:var(--grund);padding:7px 8px 7px 18px;border-radius:10px;display:flex;gap:12px;align-items:center;z-index:9;width:max-content;max-width:calc(100% - 32px);min-height:46px}
#toast button{font-weight:700;padding:6px 12px;text-decoration:underline;text-underline-offset:3px}
/* Anmeldung */
.tuer{max-width:400px;margin:0 auto;padding:9vh 22px 30px}
.tuer .schild{width:210px;margin:0 auto 28px;padding:24px 30px 21px}.tuer .schild b{font-size:34px;letter-spacing:-.01em;line-height:1.1}
.tuer h1{margin-bottom:8px}.tuer p{margin-bottom:18px;color:var(--leise)}.tuer .kn{width:100%}
.mehr{max-width:720px}.mehr section>p{margin:4px 0 12px;color:var(--leise)}
.mehr section .liste{margin-bottom:12px}
.adr{display:flex;gap:8px;margin-bottom:10px}
@media(max-width:699px){.leiste .blatt{order:3;width:100%;justify-content:space-between}}
@media(min-width:700px){
 dialog{margin:auto;width:560px;border-radius:14px}
 .df{padding-bottom:12px}
 .mt{min-height:104px}.mt .me{display:block}.mt .pkt{display:none}.mt>i{align-self:flex-end}
 .spalten{columns:2;column-gap:20px}.spalten section{break-inside:avoid}.spalten.eng section{margin-bottom:18px}
}
@media(min-width:900px){
 #nav{position:static;display:flex;border:0;background:none;padding:0;gap:4px}
 #nav button{flex-direction:row;gap:8px;font-size:17px;padding:9px 15px;border-radius:9px;min-height:46px}
 #nav button[aria-current]{background:var(--flaeche)}
 #nav button[aria-current]::before{display:none}
 .zahl{position:static}
 #kopf{padding-top:12px}#kopf h1{display:none}#stand{margin-left:auto}
 #main{padding-bottom:28px}
 #toast{bottom:24px}
 .tafel{display:grid;grid-template-columns:minmax(300px,350px) minmax(0,1fr);gap:24px;align-items:start}
 .schmal{max-width:820px}
 .mon2{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:20px;align-items:start}.mon2 .tagtitel{margin-top:4px}.mon2 .mt{min-height:max(104px,calc((100dvh - 230px)/6))}
}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}

/* Mengen auf der Einkaufsliste */
.menge{flex:none;min-height:38px;margin:-4px -4px -4px 0;padding:4px 12px;border-radius:19px;background:var(--druck);font-weight:600;font-size:15.5px;max-width:45%;font-variant-numeric:tabular-nums}
.menge.leer2{background:none;box-shadow:inset 0 0 0 1.5px var(--linie);color:var(--leise);font-weight:400;display:flex;align-items:center;gap:4px;padding-left:8px}.menge.leer2 svg.i{width:16px;height:16px}
.stufe{display:grid;grid-template-columns:56px minmax(0,1fr) 56px;gap:8px;margin-bottom:10px}.stufe .kn{font-size:25px;padding:0;justify-content:center;min-height:52px}.stufe .feld{text-align:center;font-size:20px;font-weight:600}.stufe .kn:disabled{opacity:.4}

/* Müllabfuhr, Countdown, Geschäfte */
svg.tn{width:22px;height:22px;flex:none;fill:currentColor}
.muell{display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:var(--flaeche);border-radius:12px;padding:12px 14px;margin-bottom:14px;box-shadow:inset 0 0 0 2px var(--akzent)}
.muell .ts{display:flex}.muell svg.tn{width:36px;height:36px}.muell .ts svg+svg{margin-left:-6px}.mt1{flex:1;min-width:120px}.mt1 b{display:block;font-size:18px}.mt1 span{color:var(--leise)}
.cds{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;margin-bottom:20px}
.cd{display:flex;align-items:center;gap:11px;background:var(--flaeche);border-radius:12px;padding:9px 14px;text-align:left;font-size:15.5px;line-height:1.25;min-height:58px}
.cd b{font-size:30px;line-height:1;letter-spacing:-.02em;color:var(--akzent);font-variant-numeric:tabular-nums}.cd:has(br) b{min-width:1.2em}.cd:not(:has(br)) b{font-size:19px}.cd span{min-width:0;overflow-wrap:anywhere}
.kachel.mk{background:none;box-shadow:inset 0 0 0 1.5px var(--linie);padding-left:10px;gap:5px;color:var(--leise)}.kachel.mk::before{display:none}.kachel.mk svg.tn{width:18px;height:18px}.rb .kachel.mk{padding-left:5px;gap:3px}.rb .kachel.mk svg.tn{width:15px;height:15px}
.mt{position:relative}.tns{position:absolute;left:5px;top:6px;display:flex}.tns svg.tn{width:16px;height:16px}.tns svg+svg{margin-left:-4px}
@media(max-width:899px){.tns{position:static;justify-content:center;margin-top:-2px}.tns svg.tn{width:12px;height:12px}.tns svg+svg{margin-left:-2px}}
.tf svg.tn{width:26px;height:26px}.tf{padding:5px 9px!important}.wahl .tf[aria-pressed=true]{background:var(--flaeche);box-shadow:inset 0 0 0 3px var(--akzent)}.mv{width:auto;max-width:165px;min-height:40px;padding:4px 8px}
.filter.laden button{--k:var(--linie);--b:var(--tinte);padding:4px 14px}.filter.laden button[aria-pressed=true]{color:var(--grund);box-shadow:none}.filter.laden small{opacity:.7;font-weight:400}
a.kn{color:inherit;text-decoration:none}.angeb{display:grid;grid-template-columns:1fr 1fr;gap:8px}dialog .kn.klein[href]{white-space:normal;text-align:center}
.prs{display:flex;flex-wrap:wrap;gap:2px 12px;margin-top:3px;font-size:14.5px;color:var(--leise);font-variant-numeric:tabular-nums}.prs .best{color:var(--tinte);font-weight:600}.prs .akt{color:var(--warn)}
.preisl{display:grid;grid-template-columns:minmax(0,1fr) 84px 148px;gap:8px;align-items:center}.preisl b{font-weight:400;overflow-wrap:anywhere;line-height:1.2}.preisl small{color:var(--leise);font-size:14px;display:block}.preisl .feld{min-width:0;width:100%;padding-left:9px;padding-right:9px;font-variant-numeric:tabular-nums}
.pq{font-size:14.5px;max-width:640px;margin-bottom:16px}.pq .kn{margin:6px 0 0;display:block}.rahmen{border:1px solid var(--linie)}.rahmen .txt b{font-weight:600}
details.f summary{cursor:pointer;min-height:44px;display:flex;align-items:center;color:var(--akzent);font-weight:600;list-style:none}details.f summary::-webkit-details-marker{display:none}details.f summary::after{content:'+';margin-left:8px;font-size:20px}details.f[open] summary::after{content:'−'}
.nw{white-space:nowrap}.pq a{color:inherit}
.akopf{display:flex;align-items:center;justify-content:space-between;gap:10px;max-width:640px;margin:4px 0 12px;text-align:center}.akopf>div{flex:1}.akopf h2{font-size:18px}.asum{font-size:38px;font-weight:700;line-height:1.15;margin:2px 0}.akopf .rund:disabled{opacity:.3}
.amon{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));max-width:640px;margin-bottom:22px}.amon button{padding:0;min-width:0;text-align:center}.amon i{margin:0 1px}.amon span{display:flex;flex-direction:column;justify-content:flex-end;align-items:center;height:128px;padding-top:18px;border-bottom:1px solid var(--linie)}.amon i{display:block;width:100%;max-width:24px;border-radius:4px 4px 0 0;background:var(--akzent);opacity:.38}.amon em{font-style:normal;font-size:13px;color:var(--leise);visibility:hidden;white-space:nowrap}.amon small{display:block;font-size:13px;color:var(--leise);padding-top:5px}.amon button[aria-pressed=true] i,.amon button:hover i{opacity:1}.amon button[aria-pressed=true] em,.amon button:hover em{visibility:visible}.amon button[aria-pressed=true] em,.amon button[aria-pressed=true] small{color:var(--tinte);font-weight:600}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:22px 32px;margin-bottom:26px}.stat h3{margin-bottom:8px}.stat dl{margin:0}.stat dl>div{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:0 10px;margin-bottom:12px}.stat dt{overflow-wrap:anywhere}.stat dd{margin:0;text-align:right;font-variant-numeric:tabular-nums}.stat dd b{font-weight:600}.stat dd small{display:inline-block;width:48px;color:var(--leise);font-size:14.5px}.stat i{grid-column:1/-1;display:block;height:8px;border-radius:0 4px 4px 0;background:var(--akzent);margin-top:4px}
.betrag{font-weight:600;font-variant-numeric:tabular-nums}.bonk{display:grid;gap:10px}.bonk label{cursor:pointer}.bonk[hidden]{display:none}#bonst progress{width:100%;height:10px;accent-color:var(--akzent)}#bonst p{margin-bottom:8px}
.pos{display:grid;grid-template-columns:minmax(0,1fr) 92px 40px;gap:6px 8px;align-items:center;padding:10px 0;border-top:1px solid var(--linie)}.pos .feld{min-width:0;padding-left:10px;padding-right:10px}.pos [data-b]{text-align:right;font-variant-numeric:tabular-nums}.pos label{grid-column:1/-1;display:flex;align-items:center;gap:8px;min-height:34px;color:var(--leise)}.pos small{font-size:14.5px;white-space:nowrap}.pos select{flex:1;min-width:0;min-height:34px;border:0;background:none;color:var(--akzent);font:inherit;font-size:15.5px;font-weight:600}.pos select option{color:#14304f;background:#fff}.pos.neu [data-b]{box-shadow:0 0 0 2px var(--warn)}.pos.ab label{display:none}.pos.ab [data-b]{color:var(--akzent)}.f small#bondt{display:block;margin-top:5px;font-size:14px;color:var(--leise)}
#bonpr{font-size:15px;margin-bottom:8px}#bonpr.falsch{color:var(--warn);font-weight:600}#bonpr.gut{color:var(--leise)}#posl+.kn{margin-top:6px}
.stats section{margin:0}
.tbseite{max-width:1400px}.tbseite section{margin-bottom:24px}.tbseite h2{margin-bottom:10px}.tbs{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:8px}
.tb{display:flex;align-items:center;gap:14px;width:100%;min-height:76px;padding:10px 16px 10px 12px;border-radius:12px;background:var(--flaeche);border-left:5px solid var(--k,transparent);text-align:left}.tbn{flex:none;width:76px;text-align:center}.tbn b{display:block;font-size:34px;line-height:1;letter-spacing:-.02em;color:var(--akzent);font-variant-numeric:tabular-nums}.tbn b.w{font-size:21px;letter-spacing:0}.tbn small,.tbt small{color:var(--leise);font-size:14.5px;line-height:1.3}.tbt{min-width:0;overflow-wrap:anywhere}.tbt b{display:block;font-weight:600;line-height:1.25}.tbt small{display:block;margin-top:2px}
.tb.gross{min-height:112px;background:var(--akzent);color:var(--aufakzent);border-left:0;padding-left:16px}.tb.gross .tbn{width:112px}.tb.gross .tbn b{font-size:60px}.tb.gross .tbn b.w{font-size:32px}.tb.gross b,.tb.gross small{color:inherit}.tb.gross .tbt b{font-size:22px}
.tbl{margin:-8px 0 20px}
@media(max-width:899px){.kl .reiter{flex:1;min-width:0}.kl .reiter button{flex:1;padding:7px 4px;font-size:15.5px;text-align:center}}
.cd b,.tbn b{white-space:nowrap;overflow-wrap:normal}.cd b{flex:none}.cds:has(.cd:nth-child(2)) .cd:has(br) b{min-width:50px;text-align:center}
@media(max-width:899px){.cd{padding:9px 10px;gap:9px}.cd:has(br) b{font-size:28px}}
</style></head><body><noscript>Bitte JavaScript einschalten.</noscript><script>'use strict';
const V='3.1';
const $=(s,e=document)=>e.querySelector(s),$$=(s,e=document)=>[...e.querySelectorAll(s)];
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const LS={g(k){try{return JSON.parse(localStorage.getItem('fz-'+k))}catch{return null}},s(k,v){try{localStorage.setItem('fz-'+k,JSON.stringify(v))}catch{}},d(k){try{localStorage.removeItem('fz-'+k)}catch{}}};
const TAFEL=(location.hash.match(/tafel=([0-9a-f]{20,})/)||[])[1]||'';
let tok=TAFEL||LS.g('tok')||'';
if(location.protocol==='http:'&&/\.[a-z]{2,}$/.test(location.hostname))location.replace('https:'+location.href.slice(5));
const ORT=location.origin+location.pathname.replace(/index\.php$/,'');

/* ---------- Datum ---------- */
const TAGE=['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'],KT=['So','Mo','Di','Mi','Do','Fr','Sa'];
const MON=['Jänner','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
const zz=n=>String(n).padStart(2,'0');
const dt=s=>new Date(s+'T12:00:00Z'),iso=d=>d.toISOString().slice(0,10);
const plus=(s,n)=>{const d=dt(s);d.setUTCDate(d.getUTCDate()+n);return iso(d)};
const diff=(a,b)=>Math.round((dt(b)-dt(a))/864e5);
const wtag=s=>dt(s).getUTCDay();
const montag=s=>plus(s,-((wtag(s)+6)%7));
const jetzt=()=>{const d=new Date();return zz(d.getHours())+':'+zz(d.getMinutes())};
const heute=()=>{const d=new Date();return d.getFullYear()+'-'+zz(d.getMonth()+1)+'-'+zz(d.getDate())};
const tnr=s=>+s.slice(8),mnr=s=>+s.slice(5,7)-1;
const kurzD=s=>tnr(s)+'. '+MON[mnr(s)]+(s.slice(0,4)!==heute().slice(0,4)&&Math.abs(diff(heute(),s))>300?' '+s.slice(0,4):'');
const langD=s=>TAGE[wtag(s)]+', '+kurzD(s);
const naheD=s=>({0:'Heute',1:'Morgen'})[diff(heute(),s)]||TAGE[wtag(s)];
const monatstage=s=>new Date(Date.UTC(+s.slice(0,4),+s.slice(5,7),0)).getUTCDate();
const FT={};
function feiertage(j){
  if(FT[j])return FT[j];
  const a=j%19,b=j/100|0,k=j%100,h=(19*a+b-(b>>2)-((b-((b+8)/25|0)+1)/3|0)+15)%30,l=(32+2*(b%4)+2*(k>>2)-h-k%4)%7,m=(a+11*h+22*l)/451|0,s=h+l-7*m+114;
  const o=j+'-'+zz(s/31|0)+'-'+zz(s%31+1);
  return FT[j]={[j+'-01-01']:'Neujahr',[j+'-01-06']:'Heilige Drei Könige',[plus(o,1)]:'Ostermontag',[j+'-05-01']:'Staatsfeiertag',[plus(o,39)]:'Christi Himmelfahrt',[plus(o,50)]:'Pfingstmontag',[plus(o,60)]:'Fronleichnam',[j+'-08-15']:'Mariä Himmelfahrt',[j+'-10-26']:'Nationalfeiertag',[j+'-11-01']:'Allerheiligen',[j+'-12-08']:'Mariä Empfängnis',[j+'-12-25']:'Christtag',[j+'-12-26']:'Stefanitag'};
}
const feiertag=s=>feiertage(+s.slice(0,4))[s]||'';

/* ---------- Daten und Abgleich ---------- */
const SAMML=['pers','term','eink','essen','aufg','reise','pack','vorl','muell','ausg','opt'];
const norm=d=>{for(const c of SAMML)if(!d[c]||Array.isArray(d[c]))d[c]={};return d};
let srv=norm(LS.g('d')||{}),q=LS.g('q')||[],D=norm({}),geladen=!!srv.rev,offline=false,laeuft=false,nochmal=false,memo={};
function anwenden(d,o){
  if(o.del){delete d[o.c][o.id];return}
  if(!d[o.c][o.id]&&!o.neu)return;
  const x=d[o.c][o.id]=d[o.c][o.id]||{};
  for(const[k,v]of Object.entries(o.set||{})){
    const[a,b]=k.split('.');
    if(b){if(!x[a]||Array.isArray(x[a])||typeof x[a]!=='object')x[a]={};if(v===null)delete x[a][b];else x[a][b]=v;if(!Object.keys(x[a]).length)delete x[a]}
    else if(v===null)delete x[k];else x[k]=v;
  }
}
function bauen(){D=JSON.parse(JSON.stringify(srv));for(const o of q)anwenden(D,o);memo={}}
function tu(...ops){
  ops=ops.flat();if(!ops.length)return;
  q.push(...JSON.parse(JSON.stringify(ops)));LS.s('q',q);bauen();zeig();sync();
}
const neuId=c=>c[0]+Date.now().toString(36)+Math.random().toString(36).slice(2,7);
async function api(was,daten={},lang=15){
  const st=new AbortController(),t=setTimeout(()=>st.abort(),lang*1000);
  let r;
  try{r=await fetch('./?api='+was,{method:'POST',cache:'no-store',credentials:'omit',headers:{'Content-Type':'application/json','X-Familie':tok},body:JSON.stringify(daten),signal:st.signal})}
  catch(e){throw Object.assign(new Error('Keine Verbindung zum Server.'),{netz:1})}
  finally{clearTimeout(t)}
  let j;try{j=await r.json()}catch{throw Object.assign(new Error('Der Server antwortet nicht richtig (Code '+r.status+'). Läuft PHP in diesem Ordner?'),{netz:r.ok||r.status>=500})}
  if(!r.ok)throw Object.assign(new Error(j.fehler||'Fehler '+r.status),{code:r.status});
  return j;
}
async function sync(){
  if(!tok)return;
  if(laeuft){nochmal=true;return}
  laeuft=true;const n=Math.min(q.length,400);
  try{
    const r=await api('sync',{rev:srv.rev||0,ops:q.slice(0,n)});
    if(n){if(q.slice(0,n).some(o=>o.c==='term'||o.c==='pers'))externBald();q.splice(0,n);LS.s('q',q)}
    const war=offline;offline=false;
    if(r.d){srv=norm(r.d);LS.s('d',srv);}
    if(r.d||n||!geladen){geladen=true;bauen();zeig()}else if(war)stand();
    if(r.erst&&r.v===V&&!q.length)ersterSkitag();
    if(r.v&&r.v!==V&&!$('dialog[open]')&&!q.length&&Date.now()-(+LS.g('neu')||0)>6e5){LS.s('neu',Date.now());location.reload();return}
    if(q.length)nochmal=true;
  }catch(e){
    if(e.code===401){laeuft=false;if(TAFEL)return tuerTafel();tok='';LS.d('tok');return tuer()}
    offline=true;stand();if(!e.netz&&e.code)toast(e.message);
  }
  laeuft=false;if(nochmal){nochmal=false;if(!offline)sync()}
}
function stand(){const s=$('#stand');if(s)s.textContent=offline?(q.length?'Offline, wird später gespeichert':'Offline'):''}

/* ---------- Personen ---------- */
const FARBEN=['#f4897b','#f9b26e','#f7c948','#b9d968','#8fd3b6','#5fbfc4','#8ec5ee','#c3a6e8','#f5a9cb','#b9c6d2'];
const alleP=()=>Object.entries(D.pers).map(([id,p])=>({id,...p})).sort((a,b)=>(a.o||0)-(b.o||0));
const leute=()=>alleP().filter(p=>!p.weg);
const pname=x=>D.pers[x]?.n??x,pfarbe=x=>D.pers[x]?.f||'#b9c6d2';
const marke=x=>`<span class="marke" style="--f:${esc(pfarbe(x))}">${esc(pname(x))}</span>`;
/* Wer: leer heißt alle. Sind alle einzeln ausgewählt, ist das dasselbe. */
const wer=p=>{const L=(p||[]).filter(x=>D.pers[x]);return !L.length||L.length>1&&leute().every(x=>L.includes(x.id))?[]:L};
/* Aus der gewählten Farbe eine kräftige für Kante und Punkt und eine blasse für die Fläche */
const stark=c=>{
  if(!/^#[0-9a-f]{6}$/i.test(c||''))return'var(--tinte)';
  const[r,g,b]=[1,3,5].map(i=>parseInt(c.slice(i,i+2),16)/255),x=Math.max(r,g,b),n=Math.min(r,g,b),d=x-n,l=(x+n)/2;
  const h=!d?0:x===r?((g-b)/d+6)%6:x===g?(b-r)/d+2:(r-g)/d+4,t=d?d/(1-Math.abs(2*l-1)):0;
  return`hsl(${Math.round(h*60)},${Math.round(t<.3?t*100:Math.min(1,t*1.12)*100)}%,${Math.round(Math.max(.38,l-.16)*100)}%)`};
const blass=c=>/^#[0-9a-f]{6}$/i.test(c||'')?`linear-gradient(${c}70,${c}70),var(--flaeche)`:'var(--druck)';
const farbe=p=>{let L=wer(p);if(filter&&L.includes(filter))L=[filter,...L.filter(x=>x!==filter)];const F=L.map(x=>stark(pfarbe(x))),n=F.length;
  return`--k:${n<2?F[0]||stark(''):`linear-gradient(${F.map((c,i)=>`${c} ${i*100/n}% ${(i+1)*100/n}%`).join(',')})`};--b:${blass(L[0]?pfarbe(L[0]):'')}`};
const punkte=(p,max=9)=>{const L=wer(p),n=L.length?L.map(pname).join(', '):'Alle';return`<span class="pkte" role="img" aria-label="${esc(n)}" title="${esc(n)}">${(L.length?L.slice(0,max):['']).map(x=>`<i style="--f:${stark(x?pfarbe(x):'')}"></i>`).join('')}${L.length>max?'+':''}</span>`};
const marken=p=>p?.length?`<span class="marken">${p.map(marke).join('')}</span>`:'';

/* ---------- Kalenderlogik (gleich wie am Server) ---------- */
const ferienL=()=>memo.ferien||(memo.ferien=Object.values(D.term).filter(e=>e.art==='ferien'));
const frei=s=>!!feiertag(s)||ferienL().some(f=>s>=f.d&&s<=(f.bis||f.d));
function beginnt(e,s){
  if(!e.d||s<e.d)return false;
  if(!e.w)return s===e.d;
  if(e.wbis&&s>e.wbis||e.ex?.[s])return false;
  if(e.w==='woche'||e.w==='woche2'){
    if(!(e.wt?.length?e.wt:[wtag(e.d)]).includes(wtag(s)))return false;
    if(e.w==='woche2'&&diff(montag(e.d),montag(s))/7%2)return false;
  }else if(e.w==='monat'||e.w==='jahr'){
    if(e.w==='jahr'&&s.slice(5,7)!==e.d.slice(5,7))return false;
    if(tnr(s)!==Math.min(tnr(e.d),monatstage(s)))return false;
  }else if(e.w!=='tag')return false;
  return !(e.ff&&frei(s));
}
/* Termine aus Google Kalender: kommen vom Server. ext.w: Es wird auch nach Google geschrieben */
let ext=LS.g('ext')||{e:{}},extAm=0;
let extT=0,extN=0;
function extNimm(r){
  if(r.e||!!r.w!==!!ext.w){ext=r.e?r:{...ext,w:r.w};LS.s('ext',ext);memo={};zeig()}
  if(r.d)sync();
  if(r.warte&&extN++<8){clearTimeout(extT);extT=setTimeout(()=>extern(1),3000)}else if(!r.warte)extN=0;
}
async function extern(sofort){
  if(!tok||!geladen||offline)return;extAm=Date.now();
  try{extNimm(await api('extern',{rev:ext.rev||'',...(sofort?{jetzt:1}:{})},90))}catch{}
}
/* Nach eigenen Änderungen gleich mit Google abgleichen, mehrere auf einmal */
const externBald=()=>{if(ext.w){clearTimeout(extT);extN=0;extT=setTimeout(()=>extern(1),1200)}};
function extTage(){
  if(memo.ext)return memo.ext;const m={};
  for(const[id,e]of Object.entries(ext.e||{})){const l=e.bis?Math.min(diff(e.d,e.bis),400):0;for(let k=0;k<=l;k++){const t=plus(e.d,k);(m[t]=m[t]||[]).push({id,e,s:e.d,t,k,l})}}
  return memo.ext=m;
}
function tag(s){
  const k='t'+s;if(memo[k])return memo[k];
  const r=[...(extTage()[s]||[])];
  for(const[id,e]of Object.entries(D.term)){
    const l=e.bis?Math.max(0,diff(e.d,e.bis)):0;
    if(!e.w){if(s>=e.d&&s<=plus(e.d,l))r.push({id,e,s:e.d,t:s,k:diff(e.d,s),l})}
    else for(let i=0;i<=Math.min(l,60);i++)if(beginnt(e,plus(s,-i))){r.push({id,e,s:plus(s,-i),t:s,k:i,l});break}
  }
  const z=o=>o.e.art==='ferien'?'0':o.e.art==='geb'?'1':!o.e.von||o.k?'2':'3'+o.e.von;
  return memo[k]=r.sort((a,b)=>z(a)<z(b)?-1:z(a)>z(b)?1:(a.e.t||'').localeCompare(b.e.t||'','de'));
}
const titel=o=>o.e.art==='geb'?(o.e.t||'')+(o.e.gj?' wird '+(+o.s.slice(0,4)-o.e.gj):' hat Geburtstag'):o.e.t||'Termin';
const zeit=o=>!o.e.von?'':o.l&&o.k?(o.k===o.l&&o.e.ende?'bis '+o.e.ende:''):o.e.von;
const vorbei=o=>o.t===heute()&&o.e.von&&(!o.l||o.k===o.l)&&(o.e.ende&&(o.l||o.e.ende>o.e.von)?o.e.ende:plusStd(o.e.von))<jetzt();
const plusStd=t=>+t.slice(0,2)>22?'23:59':zz(+t.slice(0,2)+1)+t.slice(2);
const fahrer=(o,k)=>o.e.f?.[o.s]?.[k]??o.e[k]??'';
const passt=p=>!filter||!p?.length||p.includes(filter);

/* Müllabfuhr: iv = alle so viele Wochen ab d, x = zusätzliche Tage, ex = ausgefallene, raus = steht schon draußen */
const MART=[['Restmüll','#6b7683'],['Altpapier','#e0604f'],['Gelber Sack','#f2c02e'],['Biomüll','#9a6a3c'],['Altglas','#4f9d6b'],['Metall','#5b8fc4']];
const mFarbe=t=>(MART.find((_,i)=>[/rest|haus/i,/papier|karton/i,/gelb|plastik|leicht|lvp/i,/bio|grün|garten/i,/glas/i,/metall|dosen|alt(eisen|metall)/i][i].test(t))||MART[0])[1];
const holt=(m,s)=>!!m.x?.[s]||!!m.iv&&!!m.d&&s>=m.d&&diff(m.d,s)%(7*m.iv)===0&&!m.ex?.[s];
const muellAm=s=>{const k='m'+s;return memo[k]||(memo[k]=Object.entries(D.muell).filter(([,m])=>holt(m,s)).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de')))};
const mTage=(m,n,ab=heute())=>{const r=[];for(let i=0;i<400&&r.length<n;i++){const s=plus(ab,i);if(holt(m,s))r.push(s)}return r};
const mNamen=L=>L.map(([,m])=>m.t).join(', ');
/* Countdown: Urlaube und Termine mit Haken, der nächste zuerst */
function countdown(){
  const h=heute(),r=reisen().filter(([,x])=>x.d&&x.d>=h&&diff(h,x.d)<=150).map(([id,x])=>({n:diff(h,x.d),t:rTitel(x),a:'reise',id,s:''}));
  for(const[id,e]of Object.entries(D.term)){if(!e.cd)continue;for(let i=0;i<=400;i++){const s=plus(h,i);if(beginnt(e,s)){r.push({n:i,t:titel({e,s}),a:'term',id,s});break}if(!e.w&&s>e.d)break}}
  return r.sort((a,b)=>a.n-b.n).slice(0,4);
}

/* ---------- Bausteine ---------- */
const tonne=f=>`<svg class="tn" viewBox="0 0 24 24" aria-hidden="true" style="color:${esc(f)}"><path d="M5.200 8.500h13.600l-1.300 12a1.500 1.500 0 0 1-1.500 1.300H8a1.500 1.500 0 0 1-1.500-1.300zM3.500 4.800h17v2.400h-17zM9 2.500h6v1.500H9z"/></svg>`;
const mKachel=s=>{const L=muellAm(s);return L.length?`<button class="kachel mk" data-a="muell" data-id="${L[0][0]}" aria-label="Müllabfuhr: ${esc(mNamen(L))}">${L.map(([,m])=>tonne(m.f)).join('')}<span>${esc(mNamen(L))}</span></button>`:''};
/* Am Vortag ab Mittag und am Abholtag bis Mittag, bis jemand „Ist draußen“ tippt */
const mDran=()=>{const s=jetzt()>='12:00'?plus(heute(),1):heute();return{s,L:muellAm(s).filter(([,m])=>!m.raus?.[s])}};
const mHinweis=()=>{const{s,L}=mDran();return!L.length?'':`<div class="muell"><div class="ts">${L.map(([,m])=>tonne(m.f)).join('')}</div><div class="mt1"><b>${s===heute()?'Heute wird abgeholt':'Heute rausstellen'}</b><span>${esc(mNamen(L))}</span></div><button class="kn" data-a="raus" data-s="${s}">Ist draußen</button></div>`};
const zCount=()=>{const C=countdown();return C.length?`<div class="cds">${C.map(c=>`<button class="cd" data-a="${c.a}" data-id="${c.id}" data-s="${c.s}">${c.n>1?`<b>${c.n}</b><span>Tage<br>`:`<b>${c.n?'Morgen':'Heute'}</b><span>`}${esc(c.t).replace(/ wird (\d+)$/,' wird&nbsp;$1')}</span></button>`).join('')}</div>`:''};
const I={bon:'<path d="M6 3.500h12v17l-2.400-1.600L13.200 20.500 12 19.700l-1.200.8-2.400-1.600L6 20.500z"/><path d="M9 8h6M9 11.500h6M9 15h3.500"/>',reise:'<rect x="3.5" y="8" width="17" height="12" rx="2"/><path d="M9 8V5.500A1.500 1.500 0 0 1 10.500 4h3A1.500 1.500 0 0 1 15 5.500V8M8 8v12M16 8v12"/>',heute:'<path d="M4 11 12 4l8 7v9h-5.5v-6h-5v6H4z"/>',kal:'<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 2.8v4M16 2.8v4"/>',eink:'<path d="M3 9h18l-2 11H5zM8 9l3.5-6M16 9l-3.500-6"/>',essen:'<path d="M3 11h18a9 9 0 0 1-18 0zM8 7c0-2 1.500-2 1.500-4M13 7c0-2 1.500-2 1.500-4"/>',aufg:'<path d="m4 6 1.500 1.500L8.500 4.500M4 13l1.500 1.500 3-3M4 20l1.500 1.500 3-3M12 6.500h8M12 13.500h8M12 20.500h8"/>',
 mehr:'<path d="M4 7h9M19 7h1M4 17h1M11 17h9"/><circle cx="16" cy="7" r="2.600"/><circle cx="8" cy="17" r="2.600"/>',plus:'<path d="M12 5v14M5 12h14"/>',zu:'<path d="m6 6 12 12M18 6 6 18"/>',ok:'<path d="m5 12.500 4.500 4.500L19 7.500"/>',vor:'<path d="m9 5 7 7-7 7"/>',rueck:'<path d="m15 5-7 7 7 7"/>',wdh:'<path d="M19.500 12a7.500 7.500 0 1 1-2.300-5.400M19.500 3.500v4h-4"/>',torte:'<path d="M4 20h16v-7a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2zM4 15.500c2 1.600 3.300 1.600 5.300 0 2 1.600 3.400 1.600 5.400 0 2 1.600 3.300 1.600 5.300 0M12 11V7.500M12 4.500v.01"/>',punkte:'<path d="M5 12h.01M12 12h.01M19 12h.01" stroke-width="3.500"/>'};
const ic=n=>`<svg class="i" viewBox="0 0 24 24" aria-hidden="true">${I[n]}</svg>`;
const zeichen=o=>o.e.art==='geb'?ic('torte'):o.e.w?ic('wdh'):'';
const zTermin=o=>`<button class="zeile karte${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)}" data-a="term" data-id="${o.id}" data-s="${o.s}"><span class="zeit">${esc(zeit(o))||'<small>ganzer Tag</small>'}${o.e.ende&&o.e.von&&!o.l?`<small>${esc(o.e.ende)}</small>`:''}</span><span class="txt">${esc(titel(o))}${zeichen(o)}${o.e.ort?`<br><small>${esc(o.e.ort)}</small>`:''}</span>${sicht==='kal'?punkte(o.e.p):o.e.art==='geb'?'':wer(o.e.p).length?marken(wer(o.e.p)):'<span class="marken"><span class="marke alle">Alle</span></span>'}</button>`;
const tagInfo=s=>[...new Set([feiertag(s),...tag(s).filter(o=>o.e.art==='ferien').map(o=>o.e.t)])].filter(Boolean).join(', ');
const termine=s=>tag(s).filter(o=>o.e.art!=='ferien'&&passt(o.e.p));
const fahrten=s=>tag(s).filter(o=>o.e.fahrt&&!o.k&&passt(o.e.p));
function zFahrt(o){
  const b=(k,w)=>{const x=fahrer(o,k);return`<button data-a="fahrer" data-id="${o.id}" data-s="${o.s}" data-k="${k}" class="${x?'':'offen'}" style="--f:${esc(D.pers[x]?pfarbe(x):'#b9c6d2')}"><small>${w}</small>${x?esc(pname(x)):'Noch offen'}</button>`};
  return`<div class="fahrt"><div class="oben"><div><b>${esc(o.e.t)}</b><br><small class="leise">${esc([o.e.von&&(o.e.ende?o.e.von+' bis '+o.e.ende:o.e.von),o.e.ort].filter(Boolean).join(', '))}</small></div>${marken(o.e.p)}</div><div class="fahrer">${b('b','Bringt')}${b('h','Holt ab')}</div></div>`;
}
const erledigt=(a,s)=>a.w?!!a.e?.[s]:!!a.fertig;
const aufgSort=(a,b)=>(erledigt(a[1],a[2])-erledigt(b[1],b[2]))||((a[1].von||'99')<(b[1].von||'99')?-1:(a[1].von||'99')>(b[1].von||'99')?1:(a[1].t||'').localeCompare(b[1].t||'','de'));
// Was an einem Tag zu tun ist. Liegengebliebenes rutscht auf heute.
const aufgAm=s=>{const h=heute();return Object.entries(D.aufg).filter(([,a])=>a.w?beginnt(a,s):a.d&&(a.fertig?(s===h?a.fertig===h&&a.d<=h||a.d===h:a.d===s&&a.d!==h):a.d===s&&s>=h||s===h&&a.d<h)).map(([id,a])=>[id,a,s]).sort(aufgSort)};
const aufgF=s=>aufgAm(s).filter(([,a])=>passt(a.p));
const ohneTag=()=>Object.entries(D.aufg).filter(([,a])=>!a.w&&!a.d&&passt(a.p)&&(!a.fertig||a.fertig===heute())).map(([id,a])=>[id,a,heute()]).sort(aufgSort);
function zAufg(id,a,s){
  const an=erledigt(a,s),sp=!a.w&&!an&&a.d&&a.d<heute(),plan=!a.w&&!a.d&&!an;
  const u=[a.von&&!sp?a.von+' Uhr':'',a.w?wieOft(a):sp?'war geplant: '+kurzD(a.d):a.d&&a.d!==s&&!an?langD(a.d):'',a.notiz].filter(Boolean).join(', ');
  return`<div class="zeile karte auf ${an?'an':''}" style="${farbe(a.p)}" ${a.w||an?'':`draggable="true" data-zieh="${id}"`}><button class="haken" data-a="haken" data-id="${id}" data-s="${s}" aria-pressed="${an}" aria-label="${esc(a.t)} erledigt">${ic('ok')}</button><button class="txt" data-a="aufg" data-id="${id}">${esc(a.t)}${u?`<br><small class="${sp?'spaet':''}">${esc(u)}</small>`:''}${plan&&a.p?.length?`<span class="marken links">${a.p.map(marke).join('')}</span>`:''}</button>${plan?`<button class="kn klein" data-a="planen" data-id="${id}">Einplanen</button>`:(sicht==='kal'?punkte(a.p):marken(wer(a.p)))+(sp?`<button class="rund neben" data-a="planen" data-id="${id}" aria-label="${esc(a.t)} neu einplanen">${ic('kal')}</button>`:'')}</div>`;
}
const wieOft=e=>{const t=(e.wt?.length?e.wt:[wtag(e.d)]).slice().sort((a,b)=>(a+6)%7-(b+6)%7),n=t.length===1?TAGE[t[0]]:t.map(x=>KT[x]).join(', ');
  return({tag:'jeden Tag',woche:t.length===7?'jeden Tag':t.length===5&&!t.includes(0)&&!t.includes(6)?'Montag bis Freitag':t.length===1?'jeden '+n:'jede Woche '+n,woche2:'alle zwei Wochen, '+n,monat:'jeden Monat am '+tnr(e.d)+'.',jahr:'jedes Jahr'})[e.w]||''};
const slot=(s,k)=>D.essen[s.replace(/^/,'e')+'-'+k];
const zEssen=(s,k,w)=>{const m=slot(s,k);return`<button class="zeile" data-a="essen" data-s="${s}" data-k="${k}"><span class="leise" style="width:58px;flex:none">${w}</span><span class="txt${m?'':' leise'}">${m?esc(m.t):'Noch nichts geplant'}</span></button>`};

/* ---------- Ansichten ---------- */
let sicht='heute',filter='',kalArt=LS.g('kalArt')||'planer',ab=heute(),mAb=heute().slice(0,7)+'-01',mTag=heute(),eAb=heute(),breit=innerWidth>=900;
const NAV=[['heute','Heute','heute'],['kal','Kalender','kal'],['eink','Einkauf','eink'],['essen','Essen','essen'],['aufg','Aufgaben','aufg'],['reise','Urlaub','reise']];
const filterL=()=>`<div class="filter" role="group" aria-label="Wessen Termine zeigen">${[{id:'',n:'Alle'},...leute()].map(p=>`<button data-a="filter" data-id="${p.id}" aria-pressed="${filter===p.id}" style="--k:${stark(p.f)};--b:${blass(p.f)}"><i></i>${esc(p.n)}</button>`).join('')}</div>`;
const S={};
S.heute=()=>{
  const h=heute(),m=plus(h,1),t=termine(h),tm=termine(m),f=fahrten(h).filter(o=>!vorbei(o)),fm=fahrten(m);
  const a=aufgAm(h),am=aufgAm(m);
  const neuT=`<button class="kn klein" data-a="neuT" data-s="${h}">${ic('plus')}Termin</button>`;
  const links=`<div class="datum"><div class="schild"><b>${tnr(h)}</b><span>${MON[mnr(h)]}</span></div><div><h1>${TAGE[wtag(h)]}</h1><div class="leise">${esc(tagInfo(h))}</div><div class="uhr" id="uhr">${jetzt()}</div></div></div>
  ${mHinweis()}${zCount()}<button class="kn klein tbl" data-a="tageAuf">Alle Tage bis … ansehen</button>
  <section><div class="kopfz"><h2>Heute</h2>${neuT}</div><div class="liste">${t.map(zTermin).join('')||'<div class="leer">Heute steht nichts im Kalender.</div>'}</div></section>
  ${f.length?`<section><div class="kopfz"><h2>Bringen und holen</h2></div><div class="liste">${f.map(zFahrt).join('')}</div></section>`:''}
  ${baldReisen().length?`<section><div class="kopfz"><h2>Urlaub</h2></div><div class="liste">${baldReisen().map(zReise).join('')}</div></section>`:''}
  <section><div class="kopfz"><h2>Essen</h2></div><div class="liste">${zEssen(h,'m','Mittag')}${zEssen(h,'a','Abend')}</div></section>
  <section><div class="kopfz"><h2>Aufgaben</h2><button class="kn klein" data-a="aufg" data-s="${h}">${ic('plus')}Aufgabe</button></div><div class="liste">${a.map(x=>zAufg(...x)).join('')||'<div class="leer">Für heute ist nichts eingeplant.</div>'}</div></section>
  ${fm.length?`<section><div class="kopfz"><h2>Morgen bringen und holen</h2></div><div class="liste">${fm.map(zFahrt).join('')}</div></section>`:''}`;
  if(breit)return`<div class="tafel"><div>${links}</div>${wochenliste(h)}</div>`;
  return links+`<section><div class="kopfz"><h2>Morgen</h2></div><div class="liste">${tm.map(zTermin).join('')+am.map(x=>zAufg(...x)).join('')||'<div class="leer">Morgen ist noch frei.</div>'}</div></section>`;
};
/* Die nächsten sieben Tage als Liste: jeder Termin steht einmal da, die Farbe zeigt, für wen */
const kachel=o=>`<button class="kachel${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)}" data-a="term" data-id="${o.id}" data-s="${o.s}">${zeit(o)?`<b>${esc(zeit(o))}</b>`:''}<span>${esc(titel(o))}${zeichen(o)}</span>${punkte(o.e.p)}</button>`;
const kachelA=([id,a,s])=>{const an=erledigt(a,s);return`<div class="kachel auf${an?' an':''}" style="${farbe(a.p)}"><button class="haken" data-a="haken" data-id="${id}" data-s="${s}" aria-pressed="${an}" aria-label="${esc(a.t)} erledigt">${ic('ok')}</button><button class="txt" data-a="aufg" data-id="${id}">${a.von?`<b>${esc(a.von)}</b> `:''}${esc(a.t)}</button>${punkte(a.p)}</div>`};
function wochenliste(s0){
  let r='';
  for(let i=0;i<7;i++){
    const s=plus(s0,i),w=wtag(s),ft=feiertag(s),K=termine(s).map(kachel).join('')+aufgF(s).map(kachelA).join(''),fe=tag(s).filter(o=>o.e.art==='ferien'&&(!i||o.s===s)).map(o=>o.e.t+(o.e.bis?' bis '+kurzD(o.e.bis):''));
    r+=`<div class="wz${s===heute()?' heute':''}${!w||w===6||ft?' we':''}"><button class="wt2" data-a="neuT" data-s="${s}" aria-label="Termin am ${langD(s)} eintragen"><b>${KT[w]}</b><span>${tnr(s)}</span></button><div class="wk" data-a="neuT" data-s="${s}">${ft||fe.length?`<div class="frei2">${esc([ft,...fe].filter(Boolean).join(', '))}</div>`:''}${K}${filter?'':mKachel(s)}</div></div>`;
  }
  return`<div class="woche">${r}<div class="legende">${leute().map(p=>`<span><i style="--f:${stark(p.f)}"></i>${esc(p.n)}</span>`).join('')}<span><i style="--f:${stark('')}"></i>Alle</span></div></div>`;
}
/* Woche als Zeitraster: Tage nebeneinander, oben Ganztägiges und Aufgaben, darunter die Stunden */
const min=t=>+t.slice(0,2)*60+ +t.slice(3,5);
function raster(s0){
  const B={},T=[],Z=[];let h0=8,h1=19;
  for(let i=0;i<7;i++){
    const s=plus(s0,i);T[i]=[];
    for(const o of tag(s).filter(o=>passt(o.e.p))){
      if(o.e.von&&!o.l&&o.e.art!=='ferien'&&o.e.art!=='geb'){
        const v=min(o.e.von),e=o.e.ende?min(o.e.ende):0,b=e>v?e:o.e.ende?1440:Math.min(1440,v+60);
        T[i].push({o,v,b:Math.max(b,Math.min(1440,v+30))});h0=Math.min(h0,Math.floor(v/60));h1=Math.max(h1,Math.ceil(b/60));
      }else{const k=o.id+o.s;if(B[k])B[k].n++;else Z.push(B[k]={o,i,n:1})}
    }
    for(const a of aufgF(s))Z.push({a,i,n:1});
    if(!filter&&muellAm(s).length)Z.push({m:mKachel(s),i,n:1});
  }
  // Ganztägiges in möglichst wenige Zeilen legen, Langes zuerst
  const voll=[];Z.sort((x,y)=>(x.o?.e.art==='ferien'?0:x.m?3:x.a?2:1)-(y.o?.e.art==='ferien'?0:y.m?3:y.a?2:1)||x.i-y.i||y.n-x.n);
  const band=Z.map(z=>{let r=0;while(voll[r]?.slice(z.i,z.i+z.n).some(Boolean))r++;voll[r]=voll[r]||Array(7).fill(0);voll[r].fill(1,z.i,z.i+z.n);
    const w=`grid-column:${z.i+2}/span ${z.n};grid-row:${r+2}`;
    return z.m?z.m.replace('class=',`style="${w}" class=`):z.a?kachelA(z.a).replace('style="',`style="${w};`):z.o.e.art==='ferien'?`<button class="ferien2" style="${w}" data-a="term" data-id="${z.o.id}" data-s="${z.o.s}">${esc(z.o.e.t)}</button>`:kachel(z.o).replace('style="',`style="${w};`)}).join('');
  const N=h1-h0,pz=x=>((x-h0*60)/(N*60)*100).toFixed(3)+'%';
  const tage=T.map((L,i)=>{
    const s=plus(s0,i);L.sort((a,b)=>a.v-b.v||b.b-a.b);
    // Gleichzeitiges nebeneinander, höchstens drei Spalten
    let G=[],ende=-1,r='';const fertig=()=>{if(!G.length)return;const n=Math.max(...G.map(x=>x.sp))+1,m=Math.min(n,3);
      const zu=n>3?G.filter(x=>x.sp>1):[];
      for(const x of G){if(zu.includes(x))continue;const o=x.o;r+=`<button class="blk${m>1?' eng':''}${x.b-x.v<50?' kurz':''}${vorbei(o)?' vorbei':''}" style="${farbe(o.e.p)};top:${pz(x.v)};height:calc(${((x.b-x.v)/(N*60)*100).toFixed(3)}% - 2px);left:${x.sp*100/m}%;width:calc(${100/m}% - 3px)" data-a="term" data-id="${o.id}" data-s="${o.s}"><b>${esc(titel(o))}</b><small>${esc(o.e.von+(o.e.ende&&m<2&&x.b-x.v>=50?' bis '+o.e.ende:''))}</small>${o.e.fahrt&&m<2&&x.b-x.v>=100?`<small>Bringt: ${esc(pname(fahrer(o,'b'))||'offen')}</small><small>Holt: ${esc(pname(fahrer(o,'h'))||'offen')}</small>`:''}${wer(o.e.p).length===1?'':punkte(o.e.p)}</button>`}
      if(zu.length)r+=`<button class="blk mehr2" style="top:${pz(zu[0].v)};height:34px;left:66.7%;width:calc(33.300% - 3px)" data-a="tagAuf" data-s="${s}" aria-label="${zu.length} weitere Termine am ${langD(s)}">+${zu.length}</button>`;G=[]};
    for(const x of L){if(x.v>=ende){fertig();ende=-1}const bel=new Set(G.filter(y=>y.b>x.v).map(y=>y.sp));x.sp=0;while(bel.has(x.sp))x.sp++;G.push(x);ende=Math.max(ende,x.b)}fertig();
    let st='';for(let h=h0;h<h1;h++)st+=`<div data-a="neuT" data-s="${s}" data-v="${zz(h)}:00"></div>`;
    return`<div class="rt${s===heute()?' heute':''}">${st}${r}${s===heute()?`<div class="jetzt" data-h0="${h0}" data-n="${N}"></div>`:''}</div>`}).join('');
  let kopf='<div class="rl"></div>',std='';
  for(let i=0;i<7;i++){const s=plus(s0,i),w=wtag(s),ft=feiertag(s);kopf+=`<button class="rk2${s===heute()?' heute':''}${!w||w===6||ft?' we':''}" data-a="neuT" data-s="${s}" aria-label="Termin am ${langD(s)} eintragen"><span>${KT[w]}</span><b>${tnr(s)}</b>${ft?`<small>${esc(ft)}</small>`:''}</button>`}
  for(let h=h0;h<h1;h++)std+=`<div>${h}</div>`;
  return`<div class="raster" style="--n:${N}"><div class="rb">${kopf}${band}</div><div class="rs"><div class="rstd" aria-hidden="true">${std}</div>${tage}</div></div>`;
}
/* Solange die Einkaufsliste offen ist, bleibt das Display an. Der Browser gibt die Sperre selbst frei, wenn die App in den Hintergrund geht. */
let wachS=null,wachL=0;
async function wach(){
  const soll=sicht==='eink'&&eTeil==='liste'&&!!tok&&!document.hidden;
  if(!soll){const w=wachS;wachS=null;w?.release().catch(()=>{});return}
  if(wachS&&!wachS.released||wachL||!navigator.wakeLock)return;
  wachL=1;try{wachS=await navigator.wakeLock.request('screen')}catch{}wachL=0;
  if(sicht!=='eink'||document.hidden)wach();
}
document.addEventListener('visibilitychange',wach);document.addEventListener('click',()=>{if(sicht==='eink')wach()});
const jetztLinie=()=>{const j=$('.jetzt');if(!j)return;const p=(min(jetzt())/60-j.dataset.h0)/j.dataset.n*100;j.hidden=p<0||p>100;j.style.top=p+'%'};
const kalTitel=()=>kalArt==='monat'?MON[mnr(mAb)]+' '+mAb.slice(0,4):kalArt==='fahrt'?'Bringen und holen':kalArt==='tage'?'Tage bis …':tnr(ab)+'. '+(mnr(ab)!==mnr(plus(ab,6))?MON[mnr(ab)].slice(0,3)+'. ':'')+'bis '+tnr(plus(ab,6))+'. '+MON[mnr(plus(ab,6))];
const kalWeg=()=>kalArt==='monat'?mAb.slice(0,7)!==heute().slice(0,7):kalArt==='planer'&&ab!==heute();
S.kal=()=>{
  const reiter=`<div class="reiter">${[['planer','Woche'],['monat','Monat'],['fahrt','Fahrten'],['tage','Tage bis']].map(([k,t])=>`<button data-a="kalArt" data-k="${k}" aria-pressed="${kalArt===k}">${t}</button>`).join('')}</div>`;
  const dat=kalArt==='monat'?mTag:heute(),neu=breit?`<button class="kn haupt" data-a="neuT" data-s="${dat}">${ic('plus')}Termin</button>`:'',schweb=breit||kalArt==='tage'?'':`<button class="schweb" data-a="neuT" data-s="${dat}" aria-label="Neuer Termin">${ic('plus')}</button>`;
  const pf=kalArt==='fahrt'||kalArt==='tage'?'':`<span class="pf"><button class="rund" data-a="blatt" data-n="-1" aria-label="Zurück">${ic('rueck')}</button><button class="rund" data-a="blatt" data-n="1" aria-label="Weiter">${ic('vor')}</button></span>`;
  const leiste=`<div class="leiste kl">${breit?`<div class="kt"><h1>${kalTitel()}</h1>${pf}${kalWeg()?'<button class="kn klein" data-a="blatt" data-n="0">Heute</button>':''}</div>`:''}${reiter}${breit?neu:pf}</div>${kalArt==='tage'?'':filterL()}${schweb}`;
  if(kalArt==='tage')return leiste+tageAnsicht();
  if(kalArt==='fahrt'){
    let r='',n=0;
    for(let i=0;i<14;i++){const s=plus(heute(),i),f=fahrten(s);if(f.length){n++;r+=`<div class="tagtitel${i?'':' heute'}">${naheD(s)}<span>${kurzD(s)}</span></div><div class="liste">${f.map(zFahrt).join('')}</div>`}}
    return`${leiste}<div class="schmal">${r||`<div class="liste"><div class="leer">In den nächsten zwei Wochen muss niemand gebracht oder geholt werden. Schalte bei einem Termin „Bringen und holen“ ein, dann erscheint er hier.</div></div>`}</div>`;
  }
  if(kalArt==='monat'){
    const st=montag(mAb),z=diff(st,mAb)+monatstage(mAb)>35?42:35;let r=[1,2,3,4,5,6,0].map(x=>`<div class="wt">${KT[x]}</div>`).join('');
    for(let i=0;i<z;i++){
      const s=plus(st,i),T=[...termine(s),...aufgF(s).map(([,a])=>({e:{...a,art:''},auf:1,an:erledigt(a,s)}))];
      r+=`<button class="mt${s===heute()?' heute':''}${s.slice(0,7)!==mAb.slice(0,7)?' aus':''}${!wtag(s)||frei(s)?' frei':''}" data-a="mTag" data-s="${s}" aria-pressed="${s===mTag}" aria-label="${langD(s)}, ${T.length} ${T.length===1?'Eintrag':'Einträge'}${!filter&&muellAm(s).length?', Müllabfuhr '+esc(mNamen(muellAm(s))):''}"><i>${tnr(s)}</i>${filter||!muellAm(s).length?'':`<span class="tns">${muellAm(s).slice(0,3).map(([,m])=>tonne(m.f)).join('')}</span>`}<span class="pkt">${T.slice(0,4).map(o=>punkte(o.e.p,2)).join('')}${T.length>4?'<em>…</em>':''}</span>${T.slice(0,T.length>4?3:4).map(o=>`<span class="me${o.auf?' auf':''}${o.an?' weg':''}" style="${farbe(o.e.p)}">${(x=>x?`<small>${esc(x)}</small> `:'')(o.auf?o.e.von:zeit(o))}${esc(titel(o))}</span>`).join('')}${T.length>4?`<span class="me rest">+${T.length-3}</span>`:''}</button>`;
    }
    const T=termine(mTag).map(zTermin).join('')+aufgF(mTag).map(x=>zAufg(...x)).join('')+(filter?'':mKachel(mTag));
    return`${leiste}<div class="mon2"><div class="monat">${r}</div><div><div class="tagtitel">${langD(mTag)}<span>${esc(tagInfo(mTag))}</span></div><div class="liste karten">${T||`<button class="zeile leise" data-a="neuT" data-s="${mTag}">${ic('plus')}Noch frei</button>`}</div></div></div>`;
  }
  if(breit)return leiste+raster(ab);
  let r='';
  for(let i=0;i<7;i++){const s=plus(ab,i),T=termine(s).map(zTermin).join('')+aufgF(s).map(x=>zAufg(...x)).join('')+(filter?'':mKachel(s));r+=`<div class="tagtitel${s===heute()?' heute':''}">${naheD(s)}<span>${kurzD(s)}${tagInfo(s)?', '+esc(tagInfo(s)):''}</span></div><div class="liste karten">${T||`<button class="zeile leise" data-a="neuT" data-s="${s}">${ic('plus')}Noch frei</button>`}</div>`}
  return leiste+r;
};
const ABT=[['Obst und Gemüse',/apfel|äpfel|birne|banane|orange|mandarin|zitron|limette|traube|beere|kiwi|mango|ananas|melone|marille|pfirsich|zwetschke|kirsche|avocado|erdäpfel|erdapfel|kartoffel|karotte|möhre|zwiebel|knoblauch|paprika|paradeiser|tomate|gurke|salat|vogerl|rucola|spinat|zucchini|melanzani|aubergine|brokkoli|broccoli|karfiol|kraut|kohl|fisole|bohnschote|kürbis|lauch|porree|sellerie|radieschen|rote rübe|ingwer|champignon|schwammerl|pilz|petersil|schnittlauch|basilikum|kren|obst|gemüse|mais/],
 ['Brot und Gebäck',/brot|semmel|weckerl|kipferl|kornspitz|striezel|croissant|gebäck|toast|baguette|laugen|wrap|tortilla/],
 ['Fleisch und Wurst',/fleisch|faschiert|schnitzel|hendl|huhn|hühner|pute|schwein|rind|wurst|schinken|speck|salami|würstel|frankfurter|leberkäs|extra\b|lachs|fisch|forelle|thunfisch frisch|tofu/],
 ['Kühlregal',/milch(?!schoko|reis)|joghurt|topfen|butter(?!keks)|schlagobers|obers|rahm|käse|mozzarella|parmesan|feta|gouda|frischkäse|\beier?\b|kefir|germ\b|blätterteig|mascarpone|skyr|pudding|margarine|hummus/],
 ['Tiefkühl',/tiefkühl|\btk\b|eis\b|pommes|fischstäbchen|tiefgekühlt|pizza/],
 ['Vorrat',/nudel|spaghetti|penne|\bpasta|reis|mehl|zucker|salz|pfeffer|öl\b|essig|senf|ketchup|mayo|sauce|soße|sugo|dose|linsen|bohnen|kichererbsen|haferflocken|müsli|cornflakes|honig|marmelade|nutella|gewürz|suppe|brösel|grieß|polenta|backpulver|vanille|kakao|tee\b|kaffee|espresso|thunfisch|erdnuss/],
 ['Süßes und Knabberzeug',/schoko|keks|gummi|chips|soletti|popcorn|nüsse|zuckerl|manner|schnitten|riegel|kuchen/],
 ['Getränke',/wasser|saft|bier|wein|cola|limo|almdudler|sprudel|mineral|sirup|sekt|prosecco|eistee/],
 ['Drogerie und Haushalt',/papier|küchenrolle|taschentücher|zahn|shampoo|dusch|seife|windel|waschmittel|weichspül|spülmittel|tabs|müllsack|müllsäcke|schwamm|putz|reiniger|folie|deo|creme|pflaster|batterie|kerze|feuchttücher|rasier/],
 ['Haustier',/hunde|katzen|futter|leckerli|streu/],['Sonstiges',/$^/]];
const abtVon=t=>(ABT.find(([,r])=>r.test(' '+t.toLowerCase()+' '))||ABT.at(-1))[0];
/* Geschäfte ergeben sich aus den Artikeln. Was keines hat, gibt es überall. */
let eLaden='';
const LAEDEN=['Billa','Hofer','Spar','Lidl','dm'];
const laeden=()=>{const z={};for(const e of Object.values(D.eink))if(e.laden)z[e.laden]=(z[e.laden]||0)+(e.offen?1:0);return Object.entries(z).sort((a,b)=>a[0].localeCompare(b[0],'de'))};
/* Angebote: nur Links auf die Aktionsseiten der Geschäfte, gelesen wird dort nichts */
const HAENDLER={billa:'https://www.billa.at/unsere-aktionen/aktionen','billa-plus':'https://www.billa.at/unsere-aktionen/aktionen',bipa:'https://www.bipa.at/cp/aktionen',dm:'https://www.dm.at/dm-journal-447278',hofer:'https://www.hofer.at/flugblatt/tiefpreis-aktionen',lidl:'https://www.lidl.at/c/flugblatt/s10012330',penny:'https://www.penny.at/angebote',spar:'https://www.spar.at/aktionen'},HNAME={billa:'Billa','billa-plus':'Billa Plus',bipa:'Bipa',dm:'dm',hofer:'Hofer',lidl:'Lidl',penny:'Penny',spar:'Spar'};
const haendler=l=>{const k=slug(l||'').replace(/^dm-drogerie-?markt$/,'dm').replace(/^(billa-plus|billa|bipa|dm|hofer|lidl|penny|spar)-(markt|supermarkt|filiale)$/,'$1');return Object.hasOwn(HAENDLER,k)?k:''};
const wgwSuche=t=>'https://www.wogibtswas.at/ta/'+encodeURIComponent(t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').normalize('NFD').replace(/[^a-z0-9]+/g,' ').trim().replace(/ /g,'-'));
const link=(u,t,k='')=>`<a class="kn ${k}" href="${esc(u)}" target="_blank" rel="noopener noreferrer">${t}</a>`;
function angebote(){
  const eigene=laeden().map(x=>haendler(x[0])).filter(Boolean),L=[...new Set([...eigene,...Object.keys(HAENDLER)])].filter((k,i,A)=>A.findIndex(x=>HAENDLER[x]===HAENDLER[k])===i);
  fenster('Angebote',`<p class="leise" style="margin-bottom:14px">Öffnet die Aktionsseite des Geschäfts.</p><div class="angeb">${L.map(k=>link(HAENDLER[k],HNAME[k])).join('')}</div>`,'<button class="kn haupt">Fertig</button>',(a,f,b,d)=>d.close());
}
/* Automatische Preise für Billa und Spar: der Server holt sie einmal am Tag von heisse-preise.io und sucht passende Packungen */
const AUTO={billa:'Billa',spar:'Spar'};
let PR=LS.g('pr')||{e:{},stand:{}},prSig='',prT=0,prL=0;
function preisHolen(){
  if(sicht!=='eink'||eTeil!=='liste'||!tok||!geladen||offline)return;
  const bio=D.opt.bio?.aus?0:1,L=Object.entries(D.eink).filter(([,e])=>e.offen).slice(0,150).map(([id,e])=>[id,e.t,e.abt||'',e.prod||{}]),s=heute()+bio+JSON.stringify(L);
  if(!L.length||s===prSig)return;
  prSig=s;clearTimeout(prT);prT=setTimeout(async()=>{
    try{
      const x=await api('preise',{q:L,bio},30);PR=x;LS.s('pr',x);if(sicht==='eink')zeig();
      const h=$('#prh');if(h)h.innerHTML=prodZeilen(h.dataset.id);
      if(x.holen)preisNeu();
    }catch{setTimeout(()=>{prSig=''},60000)}
  },300);
}
async function preisNeu(jetzt){
  if(prL)return;prL=1;if(sicht==='eink')zeig();
  try{await api('preisholen',jetzt?{jetzt:1}:{},150)}catch{}
  prL=0;prSig='';if(sicht==='eink')zeig();
}
const zahl2=n=>String(+n.toFixed(2)).replace('.',','),groesse=x=>x.e==='g'?x.q>=1000?zahl2(x.q/1000)+' kg':zahl2(x.q)+' g':x.e==='ml'?x.q>=1000?zahl2(x.q/1000)+' l':zahl2(x.q)+' ml':x.e==='wg'?Math.round(x.q)+' Waschgänge':x.e==='cm'?zahl2(x.q/100)+' m':Math.round(x.q)+' Stk.';
const prodZeilen=id=>{const e=D.eink[id];return e?Object.entries(AUTO).filter(([k])=>PR.stand?.[k]).map(([k,n])=>{const x=PR.e?.[id]?.[k];return`<button type="button" class="zeile" data-d="prod" data-v="${k}"><span class="txt">${n}${x?` <b>${euro(x.p)}</b>${x.v?' statt '+euro(x.v):''} (${groesse(x)})`:''}<br><small>${x?(x.nb?'Kein Bio gefunden: ':'')+esc(x.n):e.prod?.[k]==='-'?'Hier wird kein Preis gezeigt':'Nichts Passendes gefunden, selbst suchen'}</small></span>${ic('vor')}</button>`}).join(''):''};
function prodWahl(id,k){
  const e=D.eink[id];if(!e)return;let nr=0,t;
  const d=fenster(e.t+' bei '+AUTO[k],`<input class="feld" name="q" value="${esc(e.t)}" maxlength="80" autocomplete="off" enterkeyhint="search" aria-label="Produkt suchen" style="margin-bottom:12px"><div class="liste"><button type="button" class="zeile" data-d="nimm" data-v=""><span class="txt">Automatisch<br><small>${D.opt.bio?.aus?'Die günstigste passende Packung':'Die günstigste passende Packung in Bio'}</small></span></button><button type="button" class="zeile" data-d="nimm" data-v="-"><span class="txt">Keinen Preis von ${AUTO[k]} zeigen</span></button></div><div class="liste" id="prl" style="margin-top:12px"></div>`,'',(a,f,b,d)=>{
    if(a==='ok')return such();
    if(a==='nimm'){d.close();tu({c:'eink',id,set:{['prod.'+k]:b.dataset.v||null}})}},'dlg2');
  const f=$('form',d),such=async()=>{
    const n=++nr,q=f.elements.q.value.trim(),z=$('#prl',d);if(!q)return z.innerHTML='';
    try{const x=await api('preissuche',{l:k,q,a:e.abt||'',bio:D.opt.bio?.aus?0:1},30);if(n!==nr||!z.isConnected)return;
      z.innerHTML=x.e.map(y=>`<button type="button" class="zeile" data-d="nimm" data-v="${esc(y.id)}"><span class="txt">${esc(y.n)}<br><small>${groesse(y)}${y.b?', bio':''}</small></span><b>${euro(y.p)}</b></button>`).join('')||'<div class="leer">Nichts gefunden. Probier ein anderes Wort.</div>';
    }catch(y){if(n===nr&&z.isConnected)z.innerHTML=`<div class="leer">${esc(y.message)}</div>`}
  };
  f.elements.q.oninput=()=>{clearTimeout(t);t=setTimeout(such,350)};such();
}
const prodStand=()=>{
  const S=Object.values(PR.stand||{}).sort(),q='<a href="https://heisse-preise.io/" target="_blank" rel="noopener noreferrer">heisse-preise.io</a>';
  if(prL)return`<p class="leise pq">Die Preise von Billa und Spar werden geholt …</p>`;
  if(S.length){const s=S[0].replace(/^(\d{4})(\d\d)(\d\d)$/,'$1-$2-$3');return`<p class="leise pq">Preise von Billa und Spar automatisch von ${q}, Stand ${kurzD(s)}. ${D.opt.bio?.aus?'Gezeigt wird die günstigste passende Packung':'Bio geht vor, gezeigt wird die günstigste passende Packung'}. Ein anderes Produkt wählst du beim Artikel über die Menge. <button class="kn klein" data-a="bio">${D.opt.bio?.aus?'Bio zuerst vorschlagen':'Nicht nur Bio vorschlagen'}</button></p>`}
  return PR.fehler?`<p class="leise pq">Automatische Preise gibt es gerade nicht: ${esc(PR.fehler)} <button class="kn klein" data-a="preisNeu">Nochmal versuchen</button></p>`:'';
};
/* Preise je Geschäft: selbst eingetragen, sie bleiben am Artikel. Ein Aktionspreis gilt bis zum letzten Tag, danach wieder der normale. */
const pk=l=>haendler(l)||slug(l),euro=n=>n.toFixed(2).replace('.',',')+' €',eTag=s=>zz(tnr(s)).replace(/^0/,'')+'.'+(+s.slice(5,7))+'.';
const pZahl=t=>{const m=String(t).replace(/€|eur|\s/gi,'').match(/^(\d{0,4})(?:[.,](\d{1,2}|-|–))?$/i);if(!m||!(m[1]||m[2]))return NaN;return+((m[1]||'0')+'.'+(/\d/.test(m[2]||'')?m[2]:'0'))};
const preise=(e,id)=>{const z={};if(id)for(const[k,x]of Object.entries(PR.e?.[id]||{}))if(PR.stand?.[k]&&e.prod?.[k]!=='-')z[k]={k,n:AUTO[k],p:x.p,q:x.q,e:x.e,v:x.v,b:x.b,nb:x.nb};if(id)for(const[k,x]of Object.entries(bonPreise(e,id)))if(!z[k]||x.d>=plus(heute(),-30))z[k]={k,n:x.n,p:x.p,q:x.q,e:x.e,rd:x.d};for(const[k,x]of Object.entries(e.preis||{}))if(x?.p>0&&!(z[k]?.rd>x.am))z[k]={k,n:x.n,p:x.p,am:x.am};for(const[k,x]of Object.entries(e.akt||{}))if(x?.p>0&&x.bis>=heute())z[k]={k,n:x.n,p:x.p,bis:x.bis};const L=Object.values(z),je=L.every(x=>x.q>0&&x.e===L[0].e);for(const x of L)x.w=je?x.p/x.q:x.p;return L.sort((a,b)=>(a.nb||0)-(b.nb||0)||a.w-b.w||a.n.localeCompare(b.n,'de'))};
const pZeile=(e,id)=>{
  const P=preise(e,id);if(!P.length)return'';
  const hier=eLaden&&P.find(x=>x.k===pk(eLaden)),L=hier?(P[0]!==hier&&P[0].w<hier.w?[hier,P[0]]:[hier]):P;
  return`<span class="prs">${L.map(x=>`<span class="${P.length>1&&x.w===P[0].w&&!x.nb===!P[0].nb?'best':''}${x.bis||x.v?' akt':''}">${esc(x.n)} ${euro(x.p)}${x.v?' statt '+euro(x.v):''}${(y=>y.length?` <span class="nw">(${y.join(', ')})</span>`:'')([x.q?groesse(x):'',x.b?'bio':x.nb?'nicht bio':'',x.rd?'am '+eTag(x.rd):''].filter(Boolean))}${x.bis?`, Aktion bis ${x.bis===heute()?'heute':eTag(x.bis)}`:''}</span>`).join('')}</span>`;
};
const pLaeden=e=>{const z={};for(const n of[...(e.laden?[e.laden]:[]),...laeden().map(x=>x[0]),...Object.values(e.preis||{}).map(x=>x.n),...Object.values(e.akt||{}).map(x=>x.n),...LAEDEN])z[pk(n)]??=n;return Object.entries(z)};
const pFelder=e=>{const P=preise(e);return`<details class="f"${P.length?' open':''}><summary>Preise selbst eintragen</summary><div class="preisl"><i></i><small>Preis</small><small>Aktion bis</small>${pLaeden(e).map(([k,n])=>{const x=P.find(y=>y.k===k);return`<b>${esc(n)}${x?.am?`<small>vom ${eTag(x.am)}</small>`:''}</b><input class="feld" data-p="${k}" data-n="${esc(n)}" inputmode="decimal" autocomplete="off" maxlength="9" placeholder="€" aria-label="Preis bei ${esc(n)}" value="${x?euro(x.p).slice(0,-2):''}"><input class="feld" type="date" data-b="${k}" min="${heute()}" aria-label="Aktion bei ${esc(n)} bis" value="${x?.bis||''}">`}).join('')}</div></details>`};
function pLesen(f,e){
  const s={},alt=preise(e);
  for(const i of $$('[data-p]',f)){
    const k=i.dataset.p,n=i.dataset.n,b=$(`[data-b="${k}"]`,f),x=alt.find(y=>y.k===k),t=i.value.trim(),p=t?pZahl(t):0,bis=b.value;
    i.setCustomValidity('');b.setCustomValidity('');
    if(t&&!(p>0)){i.setCustomValidity('Bitte einen Preis wie 2,99 eintragen.');i.reportValidity();return null}
    if(!p&&bis&&!x?.bis){i.setCustomValidity('Hier fehlt noch der Aktionspreis.');i.reportValidity();return null}
    if(p===(x?.p||0)&&bis===(x?.bis||''))continue;
    if(bis&&p&&bis<heute()){b.setCustomValidity('Dieser Tag ist schon vorbei.');b.reportValidity();return null}
    if(!p){s['akt.'+k]=null;if(!x?.bis)s['preis.'+k]=null}
    else if(bis)s['akt.'+k]={p,n,bis};
    else{s['akt.'+k]=null;if(!(x?.bis&&p===x.p&&e.preis?.[k]))s['preis.'+k]={p,n,am:heute()}}
  }
  return s;
}
/* Reihenfolge der Abteilungen, je Geschäft oder allgemein */
const abtId=l=>'abt'+(l?'-'+slug(l):'');
const abtFolge=l=>{const N=ABT.map(a=>a[0]),L=(D.opt[abtId(l)]?.l||D.opt[abtId('')]?.l||'').split('|').filter(x=>N.includes(x));return[...L,...N.filter(x=>!L.includes(x))]};
let eTeil='liste';
const eReiter=()=>`<div class="leiste"><div class="reiter">${[['liste','Liste'],['ausg','Ausgaben']].map(([k,t])=>`<button data-a="eTeil" data-k="${k}" aria-pressed="${eTeil===k}">${t}</button>`).join('')}</div></div>`;
S.eink=()=>{
  if(eTeil==='ausg')return eReiter()+ausgAnsicht();
  const E=Object.entries(D.eink),alle=E.filter(([,e])=>e.offen),offen=alle.filter(([,e])=>!eLaden||!e.laden||e.laden===eLaden),zu=E.filter(([,e])=>!e.offen).sort((a,b)=>(b[1].am||'')<(a[1].am||'')?-1:1).slice(0,30),G=laeden().filter(([l,n])=>n||l===eLaden);
  const g=abtFolge(eLaden).map(n=>[n,offen.filter(([,e])=>(e.abt||'Sonstiges')===n).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de'))]).filter(x=>x[1].length);
  return eReiter()+`<div class="schmal"><form class="neu" data-f="eink"><input id="einkNeu" autocomplete="off" enterkeyhint="done" placeholder="${eLaden?'Was brauchst du bei '+esc(eLaden)+'?':'z. B. 2 l Milch, Semmeln'}" aria-label="Auf die Einkaufsliste schreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form></div>
  ${G.length?`<div class="filter laden" role="group" aria-label="Geschäft">${[['',alle.length],...G].map(([l,n])=>`<button data-a="laden2" data-v="${esc(l)}" aria-pressed="${eLaden===l}">${esc(l||'Alles')}<small>${n}</small></button>`).join('')}</div>`:''}
  ${!eLaden?'<button class="kn klein" data-a="angebote" style="margin:0 6px 16px 0">Angebote der Geschäfte</button><button class="kn klein" data-a="bonScan" style="margin-bottom:16px">Rechnung scannen</button>':haendler(eLaden)?`<div style="margin-bottom:16px">${link(HAENDLER[haendler(eLaden)],'Angebote bei '+esc(eLaden),'klein')}</div>`:''}
  ${g.length?`<div class="spalten">${g.map(([n,l])=>`<section><h3 class="leise" style="margin-bottom:5px">${n}</h3><div class="liste">${l.map(([id,e])=>{const P=preise(e,id),u=[eLaden||e.laden&&P.length===1&&P[0].k===pk(e.laden)?'':e.laden,e.notiz].filter(Boolean).join(', ');return`<div class="zeile"><button class="haken" data-a="kauf" data-id="${id}" aria-label="${esc(e.t)} gekauft">${ic('ok')}</button><button class="txt" data-a="kauf" data-id="${id}">${esc(e.t)}${u?`<br><small>${esc(u)}</small>`:''}${pZeile(e,id)}</button><button class="menge${e.menge?'':' leer2'}" data-a="einkEdit" data-id="${id}" aria-label="${esc(e.t)}: ${e.menge?esc(mText(e.menge))+', ändern':'Menge eintragen'}">${e.menge?esc(mText(e.menge)):ic('plus')+'Menge'}</button></div>`}).join('')}</div></section>`).join('')}</div>${prodStand()}${g.length>1?`<button class="kn klein" data-a="abtFolge" style="margin-bottom:24px">Reihenfolge der Abteilungen${eLaden?' bei '+esc(eLaden):''}</button>`:''}`:`<div class="liste schmal" style="margin-bottom:24px"><div class="leer">${eLaden?'Bei '+esc(eLaden)+' ist nichts mehr zu holen.':'Die Einkaufsliste ist leer.'}</div></div>`}
  ${zu.length?`<section><h2 style="margin-bottom:9px">Wieder auf die Liste</h2><div class="wahl">${zu.map(([id,e])=>`<button data-a="wieder" data-id="${id}">${esc(e.t)}</button>`).join('')}</div></section>`:''}`;
};
S.essen=()=>{
  let r='';
  for(let i=0;i<7;i++){const s=plus(eAb,i);r+=`<section style="margin-bottom:14px"><div class="tagtitel${s===heute()?' heute':''}" style="margin-top:0">${naheD(s)}<span>${kurzD(s)}</span></div><div class="liste">${zEssen(s,'m','Mittag')}${zEssen(s,'a','Abend')}</div></section>`}
  return`<div class="leiste"><div class="blatt"><button class="rund" data-a="eBl" data-n="-7" aria-label="Eine Woche zurück">${ic('rueck')}</button><b>${tnr(eAb)}. bis ${kurzD(plus(eAb,6))}</b><button class="rund" data-a="eBl" data-n="7" aria-label="Eine Woche weiter">${ic('vor')}</button>${eAb!==heute()?'<button class="kn klein" data-a="eBl" data-n="0">Heute</button>':''}</div><button class="kn" data-a="zutaten">Zutaten der Woche einkaufen</button></div><div class="spalten">${r}</div>`;
};
let aufgArt=LS.g('aufgArt')||'liste',wAb=heute();
S.aufg=()=>{
  const h=heute(),off=ohneTag(),L=l=>l.map(x=>zAufg(...x)).join('');
  const kopf=`<div class="leiste"><div class="reiter">${[['liste','Liste'],['plan','Woche planen']].map(([k,t])=>`<button data-a="aufgArt" data-k="${k}" aria-pressed="${aufgArt===k}">${t}</button>`).join('')}</div>${aufgArt==='plan'?`<div class="blatt"><button class="rund" data-a="wBl" data-n="-7" aria-label="Eine Woche zurück">${ic('rueck')}</button><b>${tnr(wAb)}. ${mnr(wAb)!==mnr(plus(wAb,6))?MON[mnr(wAb)].slice(0,3)+' ':''}bis ${kurzD(plus(wAb,6))}</b><button class="rund" data-a="wBl" data-n="7" aria-label="Eine Woche weiter">${ic('vor')}</button>${wAb!==h?'<button class="kn klein" data-a="wBl" data-n="0">Heute</button>':''}</div>`:''}<button class="kn haupt" data-a="aufg" aria-label="Neue Aufgabe">${ic('plus')}<span class="gr">Aufgabe</span></button></div>${filterL()}`;
  const neu=`<form class="neu" data-f="aufg"><input id="aufgNeu" autocomplete="off" enterkeyhint="done" maxlength="120" placeholder="Was ist zu tun?" aria-label="Neue Aufgabe aufschreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form>`;
  if(aufgArt==='plan'){
    let r='';
    for(let i=0;i<7;i++){const s=plus(wAb,i),l=aufgF(s),t=termine(s).length;r+=`<section class="ptag" data-tag="${s}"><div class="tagtitel${s===h?' heute':''}">${naheD(s)}<span>${kurzD(s)}${t?', '+t+(t===1?' Termin':' Termine'):''}</span></div><div class="liste">${L(l)}<button class="zeile leise" data-a="aufg" data-s="${s}">${ic('plus')}Aufgabe</button></div></section>`}
    return kopf+`<div class="tafel"><div><h2 style="margin-bottom:9px">Noch nicht eingeplant</h2>${neu}<div class="liste ptag" data-tag="" style="margin-bottom:24px">${L(off)||'<div class="leer">Alles hat einen Tag.</div>'}</div></div><div class="spalten eng">${r}</div></div>`;
  }
  const spaeter=Object.entries(D.aufg).filter(([,a])=>!a.w&&a.d>h&&!a.fertig&&passt(a.p)).map(([id,a])=>[id,a,h]).sort((a,b)=>a[1].d<b[1].d?-1:a[1].d>b[1].d?1:aufgSort(a,b));
  const reg=Object.entries(D.aufg).filter(([,a])=>a.w&&!beginnt(a,h)&&passt(a.p)),G=[['Heute',aufgF(h)],['Noch nicht eingeplant',off],['Später',spaeter]];
  return kopf+`<div class="schmal">${neu}${G.filter(g=>g[1].length).map(([n,l])=>`<section><h2 style="margin-bottom:7px">${n}</h2><div class="liste">${L(l)}</div></section>`).join('')||'<div class="liste" style="margin-bottom:24px"><div class="leer">Alles erledigt. Schreib oben auf, was zu tun ist, und plan es danach ein.</div></div>'}
  ${reg.length?`<section><h2 style="margin-bottom:7px">Regelmäßig, heute nicht</h2><div class="liste">${reg.map(([id,a])=>`<button class="zeile" data-a="aufg" data-id="${id}"><span class="txt">${esc(a.t)}<br><small>${esc(wieOft(a)+(a.von?', '+a.von+' Uhr':''))}</small></span>${marken(a.p)}</button>`).join('')}</div></section>`:''}</div>`;
};
/* ---------- Urlaub und Packliste ---------- */
/* Kategorien: Kürzel, Name, Jahreszeit */
const RKAT={ski:['S','Ski','w'],rodeln:['R','Rodeln','w'],eis:['E','Eislaufen','w'],therme:['T','Therme','w'],baden:['B','Baden','s'],schwimmen:['W','Schwimmen','s'],see:['L','See','s'],meer:['M','Meer','s'],boot:['C','Bootfahren','s']};
const RZEIT=[['std','Ein paar Stunden'],[1,'1 Tag'],[2,'2 Tage'],[3,'3 Tage'],[4,'4 Tage'],[7,'1 Woche'],[14,'2 Wochen']];
const RGR=['Vorher erledigen','Papiere und Geld','Skiausrüstung','Ausrüstung','Skigewand','Warmes Gewand','Gewand','Zum Umziehen','Badesachen','Strand und Wasser','Rucksack','Bad und Apotheke','Für die Kinder','Technik','Selbst kochen','Auto','Handgepäck','Außerdem'];
/* Vorschläge: Kategorien (* = alle), Gruppe, Kennzeichen, Namen, nicht bei.
   p = jede Person, k = mit Kindern, a = Auto, f = Flug, z = Zug, b = selbst kochen, n = mit Übernachtung, t = ohne Übernachtung, h = ab einem ganzen Tag, 1/2/3 = Menge nach Tagen */
const RVOR=[
 ['S',0,'','Schneebericht und Wetter anschauen'],['RBLMC',0,'','Wetter anschauen','S'],['S',0,'','Skipässe online kaufen'],['S',0,'','Skischuhe und Helme anprobieren'],['S',0,'','Bindungen und Kanten prüfen lassen'],['S',0,'nk','Skikurs buchen'],
 ['R',0,'','Nachschauen, ob die Rodelbahn offen ist'],['E',0,'','Öffnungszeiten vom Eislaufplatz anschauen'],['E',0,'','Eislaufschuhe anprobieren'],['T',0,'','Eintritt für die Therme reservieren'],['W',0,'','Öffnungszeiten vom Bad anschauen'],['C',0,'','Boot reservieren'],['C',0,'','Wind- und Gewitterwarnung prüfen'],
 ['*',0,'n','Ausweise prüfen, ob sie noch gültig sind'],['*',0,'n','Unterkunft bestätigen und Adresse speichern'],['*',0,'n','Reiseversicherung prüfen','SRET'],['*',0,'f','Online einchecken'],['*',0,'f','Gepäckgrößen der Fluglinie nachschauen'],['*',0,'n','Blumen und Post versorgen lassen'],['*',0,'n','Müll raus und Kühlschrank leeren'],['*',0,'n','Heizung und Wasser zurückdrehen'],['*',0,'ah','Volltanken oder laden'],
 ['S',1,'p','Skipass oder KeyCard'],['*',1,'ph','e-card'],['*',1,'np','Reisepass oder Personalausweis'],['*',1,'a','Führerschein und Zulassungsschein'],['C',1,'','Bootsführerschein'],['*',1,'','Bargeld und Bankkarten'],['*',1,'n','Buchungsbestätigungen'],['*',1,'fz','Tickets und Bordkarten'],
 ['S',2,'p','Ski oder Snowboard'],['S',2,'p','Skistöcke'],['S',2,'p','Skischuhe'],['S',2,'p','Skihelm'],['S',2,'p','Skibrille'],['S',2,'n','Rodel oder Bob','R'],
 ['R',3,'','Rodel oder Bob'],['R',3,'p','Helm zum Rodeln','S'],['R',3,'','Stirnlampen'],['E',3,'p','Eislaufschuhe'],['E',3,'','Kufenschoner'],['E',3,'k','Helme und Knieschützer für die Kinder'],['C',3,'p','Schwimmweste'],['C',3,'','Wasserdichter Beutel für Handys und Geld'],['C',3,'','Leinen und Fender'],
 ['S',4,'p','Skijacke'],['S',4,'p','Skihose'],['S',4,'p3','Skiunterwäsche'],['S',4,'p3','Skisocken'],['S',4,'p','Fleece oder dünner Pullover'],['S',4,'p','Skihandschuhe'],['S',4,'p','Schlauchschal'],['S',4,'','Ersatzhandschuhe'],
 ['RE',5,'p','Winterjacke','S'],['R',5,'p','Schneehose','S'],['RE',5,'p','Warme Unterwäsche','S'],['RE',5,'p','Dicke Socken','S'],['RE',5,'p','Warme Handschuhe','S'],['RE',5,'p','Haube','S'],['RE',5,'p','Schal oder Schlauchschal','S'],['R',5,'p','Feste Winterschuhe','S'],
 ['*',6,'np1','Unterwäsche'],['*',6,'np1','Socken'],['BWLMC',6,'np2','T-Shirts'],['SRET',6,'np3','T-Shirts'],['SRET',6,'np3','Pullover'],['BWLMC',6,'np','Pullover oder Weste'],['*',6,'np','Lange Hose'],['BWLMC',6,'np3','Kurze Hosen oder Kleider'],['*',6,'np','Pyjama'],['SRET',6,'np','Haube und Handschuhe für abends'],['SRET',6,'np','Winterschuhe'],['SRET',6,'np','Hausschuhe'],['SRE',6,'np','Badesachen fürs Hallenbad','T'],['BWLMC',6,'np','Regenjacke'],['BWLMC',6,'np','Bequeme Schuhe'],['BWLMC',6,'np','Sandalen'],['C',6,'p','Windjacke'],['C',6,'p','Schuhe mit heller Sohle'],['*',6,'n','Sack für Schmutzwäsche'],
 ['S',7,'tp','Winterschuhe'],['SR',7,'tp','Trockene Socken'],['S',7,'tp','Haube'],['*',7,'tk','Wechselgewand für die Kinder'],['*',7,'t','Sackerl für nasse Sachen'],
 ['TW',8,'p3','Badeanzug oder Badehose'],['TW',8,'p','Badeschlapfen'],['TW',8,'p','Badetuch'],['T',8,'p','Bademantel'],['W',8,'p','Schwimmbrille'],['W',8,'p','Badehaube'],['TW',8,'','Duschgel und Shampoo'],['TW',8,'','Haarbürste und Haargummis'],['TW',8,'','Münze fürs Kästchen'],['TW',8,'k','Schwimmflügerl oder Schwimmhilfe'],
 ['BLMC',9,'p3','Badeanzug oder Badehose'],['BLMC',9,'p','Sonnenhut oder Kapperl'],['BLMC',9,'p','Sonnenbrille'],['BLM',9,'p','Badeschlapfen'],['BLMC',9,'p','Strandtuch'],['BLM',9,'','Strandtasche'],['BLMC',9,'k','Schwimmflügerl oder Schwimmhilfe'],['BLM',9,'k','Sandspielzeug'],['BLMC',9,'k','UV-Shirts für die Kinder'],['BLM',9,'','Taucherbrillen'],['LM',9,'p','Badeschuhe für steinige Ufer'],['BLM',9,'','Luftmatratze oder Schwimmreifen'],['BLM',9,'','Sonnenschirm oder Strandmuschel'],['BL',9,'','Picknickdecke'],
 ['SRBLMC',10,'','Sonnencreme mit hohem Schutzfaktor'],['SRE',10,'','Lippenpflege mit Sonnenschutz'],['*',10,'','Taschentücher'],['SE',10,'','Blasenpflaster'],['SRE',10,'','Thermoskanne mit Tee'],['TBWLMC',10,'','Trinkflaschen'],['S',10,'','Wasserflaschen'],['*',10,'t','Jause'],['SRE',10,'','Müsliriegel oder Traubenzucker'],['SRE',10,'','Handwärmer'],['SR',10,'k','Zettel mit eurer Handynummer für jede Kinderjacke'],
 ['*',11,'np','Zahnbürste'],['*',11,'n','Zahnpasta'],['*',11,'n','Duschgel und Shampoo'],['*',11,'n','Haarbürste und Haargummis'],['*',11,'n','Deo und Rasierer'],['*',11,'n','Nagelschere und Pinzette'],['*',11,'n','Eigene Medikamente'],['*',11,'n','Fieberthermometer und Schmerzmittel'],['*',11,'n','Pflaster und Wunddesinfektion'],['BLMC',11,'n','After-Sun-Lotion'],['BLMC',11,'h','Gelsenspray und Gel für Stiche'],
 ['*',12,'nk','Kuscheltiere'],['*',12,'nk','Spiele, Bücher und Stifte'],['*',12,'nk','Nachtlicht'],['*',12,'hk','Hörspiele für die Fahrt'],['*',12,'k','Feuchttücher'],
 ['*',13,'th','Handys voll laden'],['*',13,'n','Ladegeräte und Kabel'],['*',13,'h','Powerbank'],['*',13,'n','Kopfhörer'],['BWLMC',13,'n','Steckdosenadapter'],
 ['*',14,'nb','Kaffee und Tee'],['*',14,'nb','Salz, Öl und Gewürze'],['*',14,'nb','Nudeln und Sugo für den ersten Abend'],['*',14,'nb','Frühstück für den ersten Morgen'],['*',14,'nb','Geschirrtücher und Schwamm'],['*',14,'nb','Klopapier und Müllsäcke'],
 ['*',15,'ah','Vignette und Mautstrecken prüfen'],['SRET',15,'ah','Schneeketten'],['SRET',15,'a','Eiskratzer und Schneebesen'],['SRET',15,'ah','Frostschutz für die Scheiben'],['S',15,'a','Dachbox, Skiträger oder Skisack'],['SRET',15,'ah','Decke'],['*',15,'ah','Warnwesten, Pannendreieck und Verbandszeug'],['*',15,'ak','Kindersitze'],['BWLMC',15,'ah','Sonnenschutz für die Autofenster'],['BLMC',15,'a','Kühltasche mit Jause'],
 ['*',16,'f','Flüssigkeiten im durchsichtigen Beutel'],['*',16,'f','Kaugummi oder Zuckerl für Start und Landung'],['*',16,'fz','Jause für unterwegs'],['*',16,'f','Ein Wechselgewand im Handgepäck']];
/* Weitere Ideen, die man antippen kann: Kategorien, Gruppe, Kennzeichen (p, k, a), Namen */
const RIDEE=[
 ['SREBWLMC',13,'','GoPro oder Helmkamera'],['SR',13,'','Helmhalterung und Brustgurt'],['SREBWLMC',13,'','Ersatzakkus und Speicherkarte'],['SRELM',13,'','Selfie-Stick'],['S',13,'p','Helmlautsprecher oder Kopfhörer'],['SRC',13,'','Funkgeräte'],['S',13,'','App vom Skigebiet laden'],['SRE',13,'p','Handyhülle mit Band'],['SM',13,'','Ortungsanhänger für Rucksack und Gepäck'],['TBWLMC',13,'','Wasserdichte Handyhülle'],['RBLMC',13,'','Bluetooth-Lautsprecher'],
 ['S',2,'p','Rückenprotektor'],['S',2,'','Ersatzglas oder Brille für schlechte Sicht'],['S',2,'','Handgelenkschoner fürs Snowboard'],['S',2,'','Skischloss'],['S',2,'','Klettbänder für die Ski'],['S',2,'','Skiwachs'],['S',2,'','Kleines Multitool'],['S',2,'','Putztuch und Antibeschlagspray'],['S',2,'','LVS-Gerät, Schaufel und Sonde fürs Gelände'],
 ['SRE',4,'p','Sturmhaube'],['SRE',4,'p','Dünne Unterziehhandschuhe'],['SRE',4,'p','Stirnband'],['S',4,'','Beheizbare Handschuhe oder Socken'],['S',4,'','Zehenwärmer'],
 ['SR',10,'','Kleine Erste-Hilfe-Tasche'],['SR',10,'','Rettungsdecke'],['S',10,'','Pistenplan'],['SRE',10,'','Sitzkissen'],['SRE',10,'','Schokolade'],['SRE',10,'','Suppe in der Thermoskanne'],['SR',10,'','Pfeiferl für den Notfall'],['S',10,'','Kleingeld für Hütte und Skidepot'],['SRE',10,'p','Sonnenbrille'],
 ['S',12,'k','Skigurt oder Leine für die Kinder'],['SR',12,'k','Leuchtwesten für die Kinder'],['S',12,'k','Name und Telefonnummer in Helm und Ski'],['S',12,'k','Rutscherl für die Pause'],['SRE',12,'k','Gummibärli zur Motivation'],['E',12,'k','Eislaufhilfe für die Kinder'],
 ['S',7,'p','Skischuhtasche'],['S',7,'','Schuhtrockner'],['SRE',7,'p','Schlapfen fürs Auto'],['S',7,'','Altes Handtuch zum Abtrocknen der Ski'],['S',7,'','Schuhlöffel'],
 ['SRET',15,'a','Starthilfekabel'],['SRET',15,'a','Schneeschaufel'],['SRET',15,'a','Unterlage für nasse Schuhe'],['*',15,'a','Kleingeld fürs Parken'],
 ['R',3,'','Zugseil für die Rodel'],['R',3,'p','Alte Schuhe zum Bremsen'],['T',8,'','Buch oder Zeitschrift'],['T',8,'','Ohrstöpsel'],['T',8,'','Körpercreme'],['W',8,'','Tauchringe'],
 ['BLMC',9,'','Schnorchel und Flossen'],['BLM',9,'','Stand-up-Paddle mit Pumpe'],['BLM',9,'','Federball oder Beachball'],['BLM',9,'','Hängematte'],['BLM',9,'','Heringe und Sandsäcke für den Schirm'],['BLMC',9,'','Fernglas'],['LC',9,'','Angelzeug und Fischerkarte'],['BLMC',9,'','Spielkarten']];
/* Ältere Listen kannten nur Skitag, Skiurlaub und Sommerurlaub */
const rK=r=>r.k?.length?r.k.filter(x=>RKAT[x]):r.art==='sommer'?['meer']:['ski'];
const rTage=r=>r.z==='std'?0:+r.z||(r.art==='tag'?1:r.d&&r.bis?diff(r.d,r.bis)+1:r.art?7:1);
const rZeitT=r=>{const t=rTage(r);return RZEIT.find(x=>x[0]===(t||'std'))?.[1]||t+' Tage'};
const rKatT=r=>{const n=rK(r).map(x=>RKAT[x][1]);return n.length>1?n.slice(0,-1).join(', ')+' und '+n.at(-1):n[0]};
const rSaison=r=>RKAT[rK(r)[0]][2];
const rAltK=r=>rK(r).includes('ski')?['tag']:rK(r).some(x=>'baden,see,meer'.includes(x))?['sommer']:[];
const rName=r=>{const k=rK(r);return k.length===1&&k[0]==='ski'?rTage(r)>1?'Skiurlaub':'Skitag':rKatT(r)};
const slug=t=>{const s=t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'').slice(0,24).replace(/-+$/,'');return/^[a-z]/.test(s)?s:('x'+s).slice(0,24)};
const vorl=k=>D.vorl['v'+k]||{};
function vorschlag(r,alles){
  const K=rK(r),L=K.map(x=>RKAT[x][0]),T=rTage(r),an=r.an||'auto',V={},M=[...K,...rAltK(r)].map(vorl);
  const hat={k:r.kind,a:an==='auto',f:an==='flug',z:an==='zug',b:r.koch,n:T>1,t:T<2,h:T>0};
  RVOR.forEach(([kat,g,f,t,ohne],i)=>{
    if(kat!=='*'&&!L.some(x=>kat.includes(x))||ohne&&L.some(x=>ohne.includes(x)))return;
    const an2=[...f].filter(x=>'afz'.includes(x));if(an2.length&&!an2.some(x=>hat[x]))return;
    if([...f].some(x=>'kbnth'.includes(x)&&!hat[x]))return;
    const s=slug(t);if(V[s]||M.some(m=>m.weg?.[s])&&!alles)return;
    const m=T<2?0:f.includes('1')?Math.min(T+1,8):f.includes('2')?Math.min(T,8):f.includes('3')?Math.min(Math.ceil(T/3)+1,4):0;
    V[s]={t,g:RGR[g],o:i,v:1,...(f.includes('p')?{je:1}:{}),...(m?{m:m+' Stück'}:{})};
  });
  for(const m of M)for(const[s,x]of Object.entries(m.dazu||{}))V[s]={t:x.t,g:x.g||'Außerdem',o:900,v:1,eigen:1,...(x.je?{je:1}:{})};
  return V;
}
/* Merken, was bei diesen Kategorien künftig vorgeschlagen wird */
const merken=(r,s,dazu,weg)=>[...rK(r).map(k=>({c:'vorl',id:'v'+k,neu:1,set:{['dazu.'+s]:dazu,['weg.'+s]:weg}})),...rAltK(r).filter(k=>D.vorl['v'+k]).map(k=>({c:'vorl',id:'v'+k,set:{['dazu.'+s]:null,['weg.'+s]:null}}))];
const sachen=rid=>Object.entries(D.pack).filter(([,x])=>x.r===rid).sort((a,b)=>(a[1].o||0)-(b[1].o||0)||(a[1].t||'').localeCompare(b[1].t||'','de'));
/* Packliste an geänderte Tage, Anreise usw. anpassen, ohne Abgehaktes oder Eigenes zu verlieren */
function packOps(rid,r){
  const neu=vorschlag(r),alle=vorschlag(r,1),ops=[],da=Object.fromEntries(sachen(rid));
  for(const[s,x]of Object.entries(neu)){
    const id=rid+'-'+s,e=da[id];
    if(!e)ops.push({c:'pack',id,neu:1,set:{r:rid,...x}});
    else if(!e.mm&&(e.m||'')!==(x.m||''))ops.push({c:'pack',id,set:{m:x.m||null}});
  }
  for(const[id,e]of Object.entries(da))if(e.v&&!e.eigen&&!e.ok&&!e.nein&&!alle[id.slice(rid.length+1)])ops.push({c:'pack',id,del:1});
  return ops;
}
const mit=r=>{const L=leute().map(p=>p.id);return r.p?.length?L.filter(x=>r.p.includes(x)):L};
const fuer=(x,r)=>x.je?(x.p?.length?mit(r).filter(p=>x.p.includes(p)):mit(r)):['alle'];
const drin=(x,k)=>!!x.ok?.[k];
function packStand(rid,nur){
  const r=D.reise[rid];let n=0,v=0;
  for(const[,x]of sachen(rid))if(!x.nein)for(const k of fuer(x,r))if(!nur||k===nur){n++;if(drin(x,k))v++}
  return{n,v};
}
const rTitel=r=>r.t||rName(r);
const rEnde=r=>r.bis||r.d;
const rVorbei=r=>!!r.d&&rEnde(r)<heute();
function rWann(r){
  if(!r.d)return'Noch kein Datum';
  const n=diff(heute(),r.d),a=r.bis?kurzD(r.d)+' bis '+kurzD(r.bis):langD(r.d);
  return a+(r.von?', '+r.von+(r.ende?' bis '+r.ende:'')+' Uhr':'')+(rVorbei(r)?'':n>1?', in '+n+' Tagen':n===1?', morgen':n===0?', heute':', ihr seid unterwegs');
}
const balken=s=>`<span class="balken" role="img" aria-label="${s.v} von ${s.n} eingepackt"><i style="width:${s.n?Math.round(s.v/s.n*100):0}%"></i></span>`;
const zReise=([id,r])=>{const s=packStand(id);return`<button class="zeile" data-a="reise" data-id="${id}"><span class="txt">${esc(rTitel(r))}<br><small>${esc(rWann(r))}</small>${rVorbei(r)?'':balken(s)}</span><small>${rVorbei(r)?'':s.v===s.n&&s.n?'Alles dabei':s.v+' von '+s.n}</small>${ic('vor')}</button>`};
const reisen=()=>Object.entries(D.reise).sort((a,b)=>(a[1].d||'0')<(b[1].d||'0')?-1:1);
const baldReisen=()=>reisen().filter(([,r])=>!rVorbei(r)&&(!r.d||diff(heute(),r.d)<=14));
let rOffen='',packF='',packAus=false;
const kurzN=x=>{const n=pname(x).slice(0,3);return leute().filter(p=>p.n.slice(0,3)===n).length>1?pname(x):n};
function zPack(id,x,r){
  const F=fuer(x,r),nur=packF&&packF!=='alle'?packF:'',an=nur?drin(x,nur):F.length&&F.every(k=>drin(x,k));
  return`<div class="zeile pack ${an?'an':''}"><button class="haken" data-a="pack" data-id="${id}" data-k="${nur||(x.je?'jede':'alle')}" aria-pressed="${!!an}" aria-label="${esc(x.t)} ${x.je&&!nur?'für alle ':''}eingepackt">${ic('ok')}</button><div class="txt"><button class="pt2" data-a="pack" data-id="${id}" data-k="${nur||(x.je?'jede':'alle')}">${esc(x.t)}${x.m?` <span class="leise">${esc(x.m)}</span>`:''}</button>${x.je&&!nur?`<div class="pms">${F.map(p=>`<button data-a="pack" data-id="${id}" data-k="${p}" aria-pressed="${drin(x,p)}" aria-label="${esc(x.t)} für ${esc(pname(p))}" style="--f:${esc(pfarbe(p))}">${esc(kurzN(p))}</button>`).join('')}</div>`:''}</div><button class="rund leise neben" data-a="packEdit" data-id="${id}" aria-label="${esc(x.t)} bearbeiten">${ic('punkte')}</button></div>`;
}
S.reise=()=>{
  const r=D.reise[rOffen];
  if(!r){
    rOffen='';const A=reisen();
    const alt=A.filter(([,x])=>rVorbei(x)).reverse();
    const jz=+heute().slice(5,7),J=[['w','Winter'],['s','Sommer']];if(jz>3&&jz<10)J.reverse();
    return`<div class="schmal"><div class="leiste"><span></span><button class="kn haupt" data-a="reiseNeu">${ic('plus')}Packliste</button></div>${J.map(([j,n])=>{const l=A.filter(([,x])=>rSaison(x)===j&&!rVorbei(x));return`<section><h2 style="margin-bottom:9px">${n}</h2><div class="liste">${l.map(zReise).join('')||'<div class="leer">Nichts geplant.</div>'}</div></section>`}).join('')}
    ${alt.length?`<section><h2 style="margin-bottom:9px">Vorbei</h2><div class="liste">${alt.map(zReise).join('')}</div></section>`:''}</div>`;
  }
  const alle=sachen(rOffen),L=alle.filter(([,x])=>!x.nein&&(!packF||fuer(x,r).includes(packF))),aus=alle.filter(([,x])=>x.nein),M=mit(r);
  if(packF&&packF!=='alle'&&!M.includes(packF))packF='';
  const s=packStand(rOffen,packF),fertig=([,x])=>packF?drin(x,packF):fuer(x,r).every(k=>drin(x,k));
  const zeigL=packAus?L.filter(x=>!fertig(x)):L,G=[...new Set([...RGR,...L.map(([,x])=>x.g)])].map(g=>[g,zeigL.filter(([,x])=>x.g===g)]).filter(g=>g[1].length);
  const ch=(k,n,f)=>`<button data-a="packF" data-k="${k}" aria-pressed="${packF===k}" ${f?`style="--f:${esc(f)}"`:'style="--f:#b9c6d2"'}>${esc(n)}</button>`;
  return`<div class="rk"><button class="rund" data-a="reise" data-id="" aria-label="Zurück zu allen Urlauben">${ic('rueck')}</button><div><h2>${esc(rTitel(r))}</h2><div class="leise">${esc(rWann(r))}</div></div><button class="kn klein" data-a="reiseEdit" data-id="${rOffen}">${r.d?'Ändern':'Datum wählen'}</button></div>
  <div class="rst">${balken(s)}<b>${s.v===s.n&&s.n?'Alles dabei':s.v+' von '+s.n}</b></div>
  <div class="wahl filter" role="group" aria-label="Packliste von">${M.length>1?M.map(p=>ch(p,pname(p),pfarbe(p))).join(''):''}${ch('alle','Gemeinsames')}</div>
  <div class="schmal"><form class="neu" data-f="pack"><input id="packNeu" autocomplete="off" enterkeyhint="done" maxlength="80" placeholder="${packF&&packF!=='alle'?'Was braucht '+esc(pname(packF))+' noch?':'Was fehlt noch?'}" aria-label="Auf die Packliste schreiben"><button class="kn haupt" aria-label="Eintragen">${ic('plus')}</button></form></div>
  ${!rVorbei(r)&&ideen(r,rOffen).length?`<button class="kn" data-a="ideen" style="margin-bottom:10px">${ic('plus')}Weitere Vorschläge</button>`:''}
  <label class="schalter schmal"><span>Eingepacktes ausblenden</span><input type="checkbox" data-c="packAus" ${packAus?'checked':''}></label>
  <div class="spalten">${G.map(([n,l])=>`<section><h3 class="leise" style="margin-bottom:5px">${esc(n)}</h3><div class="liste">${l.map(([id,x])=>zPack(id,x,r)).join('')}</div></section>`).join('')||`<div class="liste"><div class="leer">${L.length?'Alles eingepackt. Gute Fahrt!':'Hier steht noch nichts.'}</div></div>`}</div>
  ${aus.length?`<section style="margin-top:8px"><h2 style="margin-bottom:9px">Diesmal ausgelassen</h2><div class="wahl">${aus.map(([id,x])=>`<button data-a="packZurueck" data-id="${id}">${esc(x.t)}</button>`).join('')}</div></section>`:''}
  ${rVorbei(r)?`<button class="kn" data-a="reiseNochmal" data-id="${rOffen}">Noch einmal so planen</button>`:''}`;
};
/* Urlaub anlegen oder ändern */
function reiseSichern(id,n){
  const da=D.reise[id],r={...da,...n},alle=leute().every(p=>mit(r).includes(p.id)),tid='t'+id,ops=[{c:'reise',id,...(da?{}:{neu:1}),set:setzen(da,n)},...packOps(id,r)];
  if(r.d)ops.push({c:'term',id:tid,neu:1,set:setzen(D.term[tid],{art:'reise',r:id,t:rTitel(r),d:r.d,bis:r.bis||'',von:r.von||'',ende:r.ende||'',p:alle?'':mit(r),ort:r.ort||''})});
  else if(D.term[tid])ops.push({c:'term',id:tid,del:1});
  tu(ops);
}
/* Urlaub anlegen oder ändern: 1. was, 2. wie lange, 3. wann, wohin, wer */
function reiseForm(id,vor){
  const da=id&&D.reise[id];if(id&&!da)return;
  const e={an:'auto',kind:1,...da,...vor};if(da||vor?.k){e.k=rK(e);e.z=rTage(e)||'std'}else{e.k=[];e.z=''}
  e.p=mit(e);const kopf=id?rTitel(da)+' ändern':'Neue Packliste';
  const was=()=>fenster(id?kopf:'Was habt ihr vor?',`${[['w','Winter'],['s','Sommer']].map(([j,n])=>`<div class="f"><span>${n}</span><div class="wahl neutral kat">${Object.entries(RKAT).filter(([,x])=>x[2]===j).map(([k,x])=>`<button type="button" data-d="kat" data-v="${k}" aria-pressed="${e.k.includes(k)}">${x[1]}</button>`).join('')}</div></div>`).join('')}<p class="leise">Du kannst auch mehrere wählen, zum Beispiel See und Bootfahren.</p>`,'<button class="kn haupt">Weiter</button>',(a,f,b)=>{
    if(a==='kat'){const k=b.dataset.v;e.k=e.k.includes(k)?e.k.filter(x=>x!==k):[...e.k.filter(x=>RKAT[x][2]===RKAT[k][2]),k];$$('[data-d=kat]',f).forEach(x=>x.setAttribute('aria-pressed',e.k.includes(x.dataset.v)))}
    if(a==='ok')e.k.length?id?wann():lang():fehl(f,'Bitte wähl mindestens eine Kategorie.');
  });
  const lang=()=>fenster('Wie lange?',`<div class="wahl neutral kat">${RZEIT.map(([z,t])=>`<button type="button" data-d="zeit" data-v="${z}" aria-pressed="${e.z===z}">${t}</button>`).join('')}</div><label class="f" style="margin-top:18px"><span>Andere Anzahl Tage</span><input class="feld" type="number" inputmode="numeric" name="n" min="1" max="60" value="${e.z&&!RZEIT.some(x=>x[0]===e.z)?e.z:''}"></label>`,`<button type="button" class="kn" data-d="was">Zurück</button><button class="kn haupt">Weiter</button>`,(a,f,b)=>{
    if(a==='was')was();
    if(a==='zeit'){e.z=b.dataset.v==='std'?'std':+b.dataset.v;wann()}
    if(a==='ok'){const n=+f.elements.n.value;if(n>0&&n<=60)e.z=Math.round(n);if(!e.z||n<0||n>60)return fehl(f,'Bitte wähl aus, wie lange ihr weg seid.');wann()}
  });
  const wann=()=>{
    const T=rTage(e),sch=(n,t,k)=>`<label class="schalter"><span>${t}${k?`<small>${k}</small>`:''}</span><input type="checkbox" name="${n}" ${e[n]?'checked':''}></label>`;
    const zeile=(d,n,t)=>`<button type="button" class="zeile" data-d="${d}"><span class="leise" style="width:82px;flex:none">${n}</span><span class="txt">${esc(t)}</span>${ic('vor')}</button>`;
    const d=fenster(kopf,`<div class="liste rand">${zeile('was','Was',rKatT(e))}${zeile('lang','Wie lange',rZeitT(e))}</div>
    <div class="zwei"><label class="f"><span>${T>1?'Erster Tag':'Datum'}</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f"><span>Wohin</span><input class="feld" name="ort" maxlength="60" autocomplete="off" value="${esc(e.ort)}"></label></div>
    ${T>1?'<p class="leise" id="bisT" style="margin:-6px 0 14px"></p>':''}${T?'':`<div class="zwei"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(e.ende)}"></label></div>`}
    <div class="f"><span>Wer fährt mit</span>${personenWahl(e.p)}</div>
    <label class="f"><span>Anreise</span><select class="feld" name="an">${opt([['auto','Mit dem Auto'],['zug','Mit dem Zug'],['flug','Mit dem Flugzeug'],['fuss','Zu Fuß oder mit dem Rad']],e.an)}</select></label>
    ${sch('kind','Kinder fahren mit','')}${T>1?sch('koch','Wir kochen selbst','z. B. in einer Ferienwohnung'):''}
    <p class="leise">${id?'Die Packliste passt sich an. Was abgehakt oder selbst eingetragen ist, bleibt.':'Die Packliste füllt sich danach von selbst mit Vorschlägen.'}</p>`,
    `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">${id?'Speichern':'Packliste anlegen'}</button>`,(a,f,b,dlg)=>{
      const v=n=>f.elements[n]?.value.trim()||'',merk=()=>Object.assign(e,{d:v('d'),ort:v('ort'),an:v('an'),p:gewaehlt(f,'p'),kind:f.elements.kind.checked?1:'',...(T>1?{koch:f.elements.koch.checked?1:''}:{}),...(T?{}:{von:v('von'),ende:v('ende')})});
      if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
      if(a==='was'){merk();was()}
      if(a==='lang'){merk();lang()}
      if(a==='weg'){dlg.close();const x=D.reise[id],Z=D.term['t'+id],P=sachen(id);rOffen='';tu({c:'reise',id,del:1},{c:'term',id:'t'+id,del:1},P.map(([i])=>({c:'pack',id:i,del:1})));
        toast(rTitel(x)+' gelöscht',()=>tu({c:'reise',id,neu:1,set:x},Z?[{c:'term',id:'t'+id,neu:1,set:Z}]:[],P.map(([i,s])=>({c:'pack',id:i,neu:1,set:s}))))}
      if(a==='ok'){
        merk();if(!e.p.length)return fehl(f,'Bitte wähl aus, wer mitfährt.');
        if(!T&&e.ende&&!e.von)return fehl(f,'Bitte trag auch ein, wann es losgeht.');
        const n={art:'',k:e.k,z:e.z,t:rName(e)+(e.ort?' '+e.ort:''),ort:e.ort,d:e.d,bis:T>1&&e.d?plus(e.d,T-1):'',von:T?'':e.von,ende:T?'':e.ende,p:e.p.length===leute().length?'':e.p,an:e.an,kind:e.kind,koch:T>1?e.koch:''};
        dlg.close();const i=id||neuId('r');sicht='reise';rOffen=i;if(!id){packF='';packAus=false}
        reiseSichern(i,n);scrollTo(0,0);if(!id)toast('Packliste mit '+sachen(i).length+' Vorschlägen angelegt');
      }
    });
    if(T>1){const f=$('form',d),z=()=>{const x=f.elements.d.value;$('#bisT').textContent=x?'Bis '+langD(plus(x,T-1)):''};f.addEventListener('change',z);z()}
  };
  id||vor?.k?wann():was();
}
const ideen=(r,rid)=>{const L=rK(r).map(x=>RKAT[x][0]),da=new Set(sachen(rid).filter(([,x])=>!x.nein).map(([i])=>i.slice(rid.length+1)));
  return RIDEE.filter(([k,,f])=>(k==='*'||L.some(x=>k.includes(x)))&&(!f.includes('k')||r.kind)&&(!f.includes('a')||(r.an||'auto')==='auto')).map(([,g,f,t])=>({t,g:RGR[g],je:f.includes('p'),s:slug(t)})).filter(x=>!da.has(x.s))};
/* Fenster zum Antippen: einmal tippen nimmt es auf die Liste, noch einmal wieder herunter */
function ideenForm(){
  const rid=rOffen,r=D.reise[rid];if(!r)return;const I=ideen(r,rid);
  fenster('Weitere Vorschläge',`<p class="leise" style="margin-bottom:14px">Tipp an, was mit soll. Es wird auch beim nächsten Mal bei ${esc(rKatT(r))} vorgeschlagen.</p>${[...new Set(I.map(x=>x.g))].map(g=>`<div class="f"><span>${esc(g)}</span><div class="wahl neutral">${I.map((x,i)=>x.g===g?`<button type="button" data-d="idee" data-v="${i}" aria-pressed="false">${esc(x.t)}</button>`:'').join('')}</div></div>`).join('')||'<p>Ihr habt schon alles auf der Liste.</p>'}`,'<button class="kn haupt">Fertig</button>',(a,f,b,d)=>{
    if(a==='ok')return d.close();
    if(a!=='idee')return;const x=I[b.dataset.v],id=rid+'-'+x.s,an=b.getAttribute('aria-pressed')!=='true';b.setAttribute('aria-pressed',an);
    if(an)tu({c:'pack',id,neu:1,set:{r:rid,t:x.t,g:x.g,o:900,v:1,eigen:1,nein:null,...(x.je?{je:1}:{})}},merken(r,x.s,{t:x.t,g:x.g,...(x.je?{je:1}:{})},null));
    else tu({c:'pack',id,del:1},merken(r,x.s,null,null));
  });
}
function packDazu(text){
  const r=D.reise[rOffen];if(!r)return;const t=text[0].toUpperCase()+text.slice(1),s=slug(t),id=rOffen+'-'+s,x=D.pack[id],P=packF&&packF!=='alle'?packF:'';
  if(x&&!x.nein&&(!P||!x.je||!x.p||x.p.includes(P)))return toast(x.t+' steht schon auf der Liste');
  if(x)return tu({c:'pack',id,set:{nein:null,...(P&&x.p?{p:[...x.p,P]}:{})}});
  tu({c:'pack',id,neu:1,set:{r:rOffen,t,g:'Außerdem',o:900,v:1,eigen:1,...(P?{je:1,p:[P]}:{})}},merken(r,s,{t,g:'Außerdem',...(P?{je:1}:{})},null));
}
function packEdit(id){
  const x=D.pack[id],r=D.reise[x?.r];if(!r)return;const s=id.slice(x.r.length+1),M=mit(r);
  fenster(x.t,`<div class="zwei"><label class="f"><span>Was</span><input class="feld" name="t" maxlength="80" autocomplete="off" value="${esc(x.t)}"></label><label class="f"><span>Menge</span><input class="feld" name="m" maxlength="30" autocomplete="off" value="${esc(x.m)}"></label></div><label class="f"><span>Bereich</span><select class="feld" name="g">${opt([...new Set([...RGR,x.g])].map(g=>[esc(g),esc(g)]),esc(x.g))}</select></label>
  <label class="schalter"><span>Jede Person braucht ihr eigenes</span><input type="checkbox" name="je" ${x.je?'checked':''}></label><div class="f" data-y="je"><span>Wer</span><div class="wahl" data-w="p">${M.map(p=>`<button type="button" data-d="wahl" data-v="${p}" aria-pressed="${!x.je||fuer(x,r).includes(p)}" style="--f:${esc(pfarbe(p))}">${esc(pname(p))}</button>`).join('')}</div></div>
  <div class="knr"><button type="button" class="kn klein" data-d="eink">Auf die Einkaufsliste</button><button type="button" class="kn klein" data-d="nein">Diesmal nicht</button><button type="button" class="kn klein rot" data-d="nie">Nie mehr vorschlagen</button></div>`,'<button class="kn haupt">Speichern</button>',(a,f,b,d)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='eink'){d.close();einkaufen(x.t.replace(/,/g,' '));toast(x.t+' steht auf der Einkaufsliste')}
    if(a==='nein'){d.close();tu({c:'pack',id,set:{nein:1}});toast(x.t+' bleibt diesmal daheim',()=>tu({c:'pack',id,set:{nein:null}}))}
    if(a==='nie'){d.close();const alt=[...rK(r),...rAltK(r)].map(k=>vorl(k).dazu?.[s]).find(Boolean)||null;tu({c:'pack',id,set:{nein:1}},merken(r,s,null,1));toast(x.t+' wird bei '+rKatT(r)+' nicht mehr vorgeschlagen',()=>tu({c:'pack',id,set:{nein:null}},merken(r,s,alt,null)))}
    if(a==='ok'){const t=f.elements.t.value.trim(),je=f.elements.je.checked,p=gewaehlt(f,'p'),m=f.elements.m.value.trim();if(!t)return fehl(f,'Bitte gib der Sache einen Namen.');if(je&&!p.length)return fehl(f,'Bitte wähl aus, wer das braucht.');
      d.close();const n={t,g:f.elements.g.value,m,je:je?1:'',p:je&&p.length<M.length?p:''},set=setzen(x,n);if('m'in set)set.mm=1;if('je'in set)set.ok=null;
      tu({c:'pack',id,set},x.eigen?merken(r,s,{t,g:n.g,...(je?{je:1}:{})},null):[])}
  });
  const f=$('#dlg form'),lage=()=>{$('[data-y=je]',f).hidden=!f.elements.je.checked};f.addEventListener('change',lage);lage();
}
const reiseKlicks={ideen:()=>ideenForm(),
  reise:b=>{sicht='reise';rOffen=b.id;packF='';packAus=false;zeig();scrollTo(0,0)},
  reiseNeu:()=>reiseForm(),reiseEdit:b=>reiseForm(b.id),reiseNochmal:b=>{const x=D.reise[b.id];reiseForm(null,{k:rK(x),z:rTage(x)||'std',an:x.an,kind:x.kind,koch:x.koch,p:x.p,ort:x.ort})},
  packF:b=>{packF=packF===b.k?'':b.k;zeig()},packEdit:b=>packEdit(b.id),packZurueck:b=>tu({c:'pack',id:b.id,set:{nein:null}}),
  pack:b=>{const x=D.pack[b.id],r=D.reise[x?.r];if(!r)return;const F=b.k==='jede'?fuer(x,r):[b.k],an=!F.every(k=>drin(x,k));tu({c:'pack',id:b.id,set:Object.fromEntries(F.map(k=>['ok.'+k,an?1:null]))})}
};
/* Beim ersten Start dieser Version liegt der Skitag schon bereit */
function ersterSkitag(){if(!D.reise.rskitag)reiseSichern('rskitag',{k:['ski'],z:1,t:'Skitag',an:'auto',kind:1})}

let links=null;
S.mehr=()=>{
  const th=LS.g('thema')||'auto',adr=(id,u)=>`<div class="adr"><input class="feld" id="${id}" readonly value="${esc(u)}" aria-label="Adresse"><button class="kn haupt" data-a="kopie" data-id="${id}">Kopieren</button></div>`;
  return`<div class="mehr"><section><h2>Familie</h2><p>Wer selbst fährt, wird beim Bringen und Holen vorgeschlagen.</p><div class="liste">${leute().map(p=>`<button class="zeile" data-a="pers" data-id="${p.id}">${marke(p.id)}<span class="txt"></span><small>${p.fahr?'fährt':''}</small>${ic('vor')}</button>`).join('')}</div><button class="kn" data-a="pers">${ic('plus')}Person</button></section>
  <section><h2>Müllabfuhr</h2><p>Am Vortag ab Mittag steht auf der Startseite, was hinausgehört.</p>${Object.keys(D.muell).length?`<div class="liste">${Object.entries(D.muell).sort((a,b)=>a[1].t.localeCompare(b[1].t,'de')).map(([id,m])=>{const n=mTage(m,1)[0];return`<button class="zeile" data-a="muell" data-id="${id}">${tonne(m.f)}<span class="txt">${esc(m.t)}<br><small class="${n?'':'spaet'}">${n?'nächste Abholung '+(diff(heute(),n)<2?naheD(n).toLowerCase():langD(n)):'keine weiteren Abholtage eingetragen'}</small></span>${ic('vor')}</button>`}).join('')}</div>`:''}<div class="knr"><button class="kn" data-a="muell">${ic('plus')}Tonne</button><button class="kn" data-a="muellDatei">Kalenderdatei einlesen</button></div><input type="file" id="mdatei" accept=".ics,text/calendar" hidden></section>
  <section><h2 style="margin-bottom:9px">Aussehen</h2><div class="reiter">${[['auto','Automatisch'],['hell','Hell'],['dunkel','Dunkel']].map(([k,t])=>`<button data-a="thema" data-k="${k}" aria-pressed="${th===k}">${t}</button>`).join('')}</div></section>
  ${TAFEL?'<section><p>Passwort, Links und Sicherung findest du, wenn du die Familienzentrale direkt im Browser öffnest.</p></section>':`<section><h2>Home Assistant</h2><p>Diese Adresse als Dashboard vom Typ „Webseite“ eintragen. Sie braucht kein Passwort, also bitte nicht weitergeben.</p>${links?adr('lt',ORT+'#tafel='+links.tafel):'<p>Wird geladen …</p>'}<button class="kn klein" data-a="linkneu" data-k="tafel">Neue Adresse erzeugen</button></section>
  <section><h2>Google Kalender</h2><p>${gListe?.some(g=>g.w)?'Termine laufen in beide Richtungen. Was du hier einträgst, steht gleich in Google. Was du in Google änderst, ist nach etwa zehn bis zwanzig Sekunden hier.':'Verbinde die Kalender der Familie. Termine können in beide Richtungen laufen oder nur aus Google gelesen werden.'}</p>${gListe?.length?`<div class="liste">${gListe.map(g=>`<div class="zeile">${g.p?marke(g.p):'<span class="marke alle">Alle</span>'}<span class="txt">${esc(g.n||'Google Kalender')}<br><small class="${g.fehler?'spaet':''}">${esc(g.fehler||(g.w?'liest und schreibt':'nur lesen')+', '+(g.anz+(g.eigen||0))+' Termine')}</small></span>${g.w?'':`<button class="kn klein" data-a="gNeu" data-p="${esc(g.p)}" data-v="${esc(g.c)}">Auch schreiben</button>`}<button class="rund leise" data-a="gWeg" data-id="${esc(g.id)}" aria-label="Verbindung trennen" style="margin:-6px -8px -6px 0">${ic('zu')}</button></div>`).join('')}</div>`:''}<div class="knr"><button class="kn" data-a="gNeu">${ic('plus')}Google Kalender verbinden</button>${gKonto?'<button class="kn" data-a="gKonto">Schlüssel ersetzen</button>':''}</div></section>
  <section><h2>Kalender-Abo</h2><p>Damit erscheinen eure Termine auch in Home Assistant oder im Handykalender. Das Abo kann nur lesen.</p><label class="f"><span>Termine von</span><select class="feld" data-c="icalWer"><option value="">allen</option>${leute().map(p=>`<option value="${p.id}" ${icalWer===p.id?'selected':''}>${esc(p.n)}</option>`).join('')}</select></label>${links?adr('li',ORT+'?ical='+links.ical+(icalWer?'&wer='+icalWer:'')):''}<button class="kn klein" data-a="linkneu" data-k="ical">Neue Adresse erzeugen</button></section>
  <section><h2>Sicherung</h2><p>Der Server hebt die Stände der letzten 14 Tage auf, an denen sich etwas geändert hat. Zusätzlich kannst du alles als Datei speichern.</p><div class="knr"><button class="kn" data-a="sichern">Als Datei speichern</button><button class="kn" data-a="laden">Aus Datei wiederherstellen</button></div><input type="file" id="datei" accept=".json,application/json" hidden></section>
  <section><h2>Update</h2>${!upd?'<p>Wird geprüft …</p>':upd.fehler?`<p>${esc(upd.fehler)}</p>`:upd.da?`<p>Version ${esc(upd.version)} ist da. Eure Einträge bleiben erhalten.</p>${upd.neu.length?`<ul style="padding-left:20px;margin:0 0 14px">${upd.neu.map(x=>`<li>${esc(x)}</li>`).join('')}</ul>`:''}`:`<p>Ihr habt die neueste Version (${V}).</p>`}<div class="knr">${upd?.da?'<button class="kn haupt" data-a="updHolen">Update holen</button>':'<button class="kn" data-a="updSehen">Nach Updates sehen</button>'}${upd?.vorige?`<button class="kn" data-a="updZurueck">Zurück zu Version ${esc(upd.vorige)}</button>`:''}${links?`<button class="kn" data-a="ghNeu">${links.gh?'GitHub-Schlüssel ändern':'GitHub-Schlüssel eintragen'}</button>`:''}</div></section>
  <section><h2>Zugang</h2><p>${links?(links.geraete===1?'Ein Gerät ist':links.geraete+' Geräte sind')+' angemeldet.':''} Ein neues Passwort meldet alle anderen Geräte ab.</p><div class="knr"><button class="kn" data-a="pwneu">Passwort ändern</button><button class="kn rot" data-a="abmelden">Dieses Gerät abmelden</button></div></section>`}<p class="leise">Version ${V}</p></div>`;
};
let icalWer='',gListe=null,gKonto='',upd=null;
const updSehen=()=>api('update',{}).then(r=>upd=r).catch(e=>upd={fehler:e.message}).then(()=>{if(sicht==='mehr')zeig()});
async function updTun(was,b){
  b.disabled=true;b.textContent='Einen Moment …';
  try{await api('update',{was});LS.s('neu',Date.now());toast(was==='holen'?'Update ist eingespielt':'Vorige Version ist wieder da');setTimeout(()=>location.reload(),1200)}catch(e){toast(e.message);zeig()}
}
function zeig(){
  if(!geladen&&!srv.rev)return;
  document.body.classList.add('da');
  if(!$('#main'))document.body.insertAdjacentHTML('afterbegin','<header id="kopf"></header><main id="main"></main>');
  const m=$('#main'),k=$('#kopf'),akt=document.activeElement,fid=akt&&m.contains(akt)&&akt.id,val=fid&&'value'in akt?akt.value:null,sel=fid&&akt.selectionStart,y=scrollY;
  const zahl={eink:Object.values(D.eink).filter(e=>e.offen).length,aufg:aufgAm(heute()).filter(x=>!erledigt(x[1],x[2])).length};
  const nav=`<nav id="nav" aria-label="Bereiche">${NAV.map(([s,t,i])=>`<button data-a="geh" data-k="${s}" ${sicht===s?'aria-current="page"':''}>${ic(i)}<span>${t}</span>${zahl[s]?`<span class="zahl">${zahl[s]}</span>`:''}</button>`).join('')}</nav>`;
  k.innerHTML=`<h1>${sicht==='kal'&&!breit?kalTitel():sicht==='mehr'?'Einstellungen':NAV.find(n=>n[0]===sicht)[1]}</h1>${breit?nav:''}<span id="stand" role="status"></span>${sicht==='kal'&&!breit&&kalWeg()?'<button class="kn klein" data-a="blatt" data-n="0">Heute</button>':''}<button class="rund" data-a="geh" data-k="mehr" aria-label="Einstellungen">${ic('mehr')}</button>`;
  $('body>#nav')?.remove();if(!breit)document.body.insertAdjacentHTML('beforeend',nav);
  m.innerHTML=S[sicht]();stand();jetztLinie();wach();preisHolen();
  if(fid){const e=document.getElementById(fid);if(e){if(val!==null&&!e.readOnly)e.value=val;e.focus({preventScroll:true});try{e.setSelectionRange(sel,sel)}catch{}}}
  if(scrollY!==y)scrollTo(0,y);
}
function geh(s){sicht=s;filter='';eLaden='';rOffen='';packF='';if(s==='mehr'&&!TAFEL){links=null;api('links').then(r=>{links=r;if(sicht==='mehr')zeig()}).catch(e=>toast(e.message));upd=null;updSehen();api('google').then(r=>{gListe=r.liste;gKonto=r.konto;if(sicht==='mehr')zeig()}).catch(()=>{})}zeig();scrollTo(0,0)}

/* ---------- Meldungen und Fenster ---------- */
let tt;
function toast(t,zurueck){
  $('#toast')?.remove();clearTimeout(tt);
  document.body.insertAdjacentHTML('beforeend',`<div id="toast" role="status"><span>${esc(t)}</span>${zurueck?'<button>Rückgängig</button>':'<span></span>'}</div>`);
  if(zurueck)$('#toast button').onclick=()=>{$('#toast')?.remove();zurueck()};
  tt=setTimeout(()=>$('#toast')?.remove(),zurueck?7000:4500);
}
function fenster(kopf,inhalt,fuss,klick,id='dlg'){
  let d=document.getElementById(id);
  if(!d){d=document.createElement('dialog');d.id=id;document.body.append(d);d.addEventListener('close',()=>{if(!d.open)d.innerHTML=''})}
  d.innerHTML=`<form novalidate><div class="dk"><h2>${esc(kopf)}</h2><button type="button" class="rund" data-d="zu" aria-label="Schließen">${ic('zu')}</button></div><div class="di">${inhalt}</div>${fuss?`<div class="df">${fuss}</div>`:''}</form>`;
  const f=$('form',d);
  d.onclick=e=>{if(e.target===d)return d.close();const b=e.target.closest('[data-d]');if(!b)return;if(b.dataset.d==='zu')return d.close();if(b.type!=='submit'){klick?.(b.dataset.d,f,b,d);alleWahl(f,b.dataset.d)}};
  f.onsubmit=e=>{e.preventDefault();klick?.('ok',f,e.submitter,d)};
  if(!d.open)d.showModal();
  d.scrollTop=0;
  return d;
}
const frage=(t,txt,ja,rot)=>new Promise(r=>{let ok=false;const d=fenster(t,`<p>${esc(txt)}</p>`,`<button type="button" class="kn" data-d="zu">Abbrechen</button><button class="kn ${rot?'rot':''} haupt">${esc(ja)}</button>`,()=>{ok=true;d.close()},'dlg2');d.addEventListener('close',()=>r(ok),{once:true})});
const personenWahl=(p,alle)=>{const L=alle?wer(p):p;return`<div class="wahl" data-w="p" role="group">${alle?`<button type="button" data-d="alle" aria-pressed="${!L.length}" class="wa">Alle</button>`:''}${leute().map(x=>`<button type="button" data-d="wahl" data-v="${x.id}" aria-pressed="${L.includes(x.id)}" style="--f:${esc(x.f)}">${esc(x.n)}</button>`).join('')}</div>`};
/* „Alle“ und einzelne Personen schließen sich aus */
const alleWahl=(f,a)=>{const k=$('[data-d=alle]',f);if(!k)return;const P=$$('[data-d=wahl]',k.parentNode);if(a==='alle'||P.length>1&&P.every(x=>x.getAttribute('aria-pressed')==='true'))P.forEach(x=>x.setAttribute('aria-pressed',false));k.setAttribute('aria-pressed',!P.some(x=>x.getAttribute('aria-pressed')==='true'))};
const tageWahl=t=>`<div class="wahl neutral sieben" data-w="wt" role="group" aria-label="Wochentage">${[1,2,3,4,5,6,0].map(x=>`<button type="button" data-d="wahl" data-v="${x}" aria-pressed="${t.includes(x)}" aria-label="${TAGE[x]}">${KT[x]}</button>`).join('')}</div>`;
const gewaehlt=(f,w)=>$$(`[data-w=${w}] [data-v][aria-pressed=true]`,f).map(b=>b.dataset.v);
const opt=(l,v)=>l.map(([k,t])=>`<option value="${k}" ${k===v?'selected':''}>${t}</option>`).join('');
const WDH=[['','Nie'],['tag','Jeden Tag'],['woche','Jede Woche'],['woche2','Alle zwei Wochen'],['monat','Jeden Monat'],['jahr','Jedes Jahr']];
const fehl=(f,t)=>{$('.fehler',f)?.remove();$('.di',f).insertAdjacentHTML('afterbegin',`<div class="fehler" role="alert">${esc(t)}</div>`);f.closest('dialog').scrollTop=0};
const setzen=(alt,neu)=>{const s={};for(const k of Object.keys(neu)){const v=neu[k]===''||neu[k]===false||neu[k]===undefined?null:neu[k];if(JSON.stringify(v)!==JSON.stringify(alt?.[k]??null))s[k]=v}return s};

/* Termine, die in Google entstanden sind, werden direkt dort geändert */
async function gTun(x,g,alles,text){
  try{extNimm(await api('gtermin',{...x,k:g.g.k,i:g.g.i,...(g.g.r&&!alles?{o:g.g.o}:{}),rev:ext.rev||''},90));toast(text);return true}
  catch(e){toast(e.netz?'Keine Verbindung. Termine aus Google lassen sich nur online ändern.':e.message);return false}
}
function gTerminForm(g,alles){
  fenster(alles?'Ganze Serie ändern':g.g.r?'Nur diesen Tag ändern':'Termin ändern',`<label class="f"><span>Was</span><input class="feld" name="t" maxlength="200" autocomplete="off" value="${esc(g.t)}"></label>
  ${alles?'':`<div class="zwei"><label class="f"><span>Datum</span><input class="feld" type="date" name="d" value="${esc(g.d)}"></label><label class="f"><span>Bis Datum</span><input class="feld" type="date" name="bis" value="${esc(g.bis)}"></label></div>`}
  ${alles&&!g.von?'':`<div class="zwei"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(g.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(g.ende)}"></label></div>`}
  <label class="f"><span>Ort</span><input class="feld" name="ort" maxlength="200" autocomplete="off" value="${esc(g.ort)}"></label><label class="f"><span>Notiz</span><textarea class="feld" name="notiz" maxlength="2000" rows="2">${esc(g.notiz)}</textarea></label>`,'<button class="kn haupt">Speichern</button>',async(a,f,b,d)=>{
    if(a!=='ok')return;
    const n={};for(const k of['t','d','bis','von','ende','ort','notiz'])if(f.elements[k])n[k]=f.elements[k].value.trim();
    if(!n.t)return fehl(f,'Bitte gib dem Termin einen Namen.');if('d'in n&&!n.d)return fehl(f,'Bitte wähle ein Datum.');
    if(n.bis&&n.bis<n.d)return fehl(f,'Das Bis-Datum liegt vor dem Beginn.');if(n.bis===n.d)n.bis='';if(!n.von&&n.ende||alles&&g.von&&!n.von)return fehl(f,'Bitte trag auch ein, wann der Termin beginnt.');
    const set={},zeit=['d','bis','von','ende'];for(const k of['t','ort','notiz'])if(n[k]!==(g[k]||'').trim())set[k]=n[k];
    if(zeit.some(k=>k in n&&n[k]!==(g[k]||'')))for(const k of zeit)if(k in n)set[k]=n[k];
    if(!Object.keys(set).length)return d.close();
    const k=$('.df .haupt',f);k.disabled=true;k.textContent='Wird gespeichert …';
    if(await gTun({was:'aendern',set},g,alles,'Gespeichert: '+n.t))d.close();else{k.disabled=false;k.textContent='Speichern'}
  });
}
/* Termin ansehen */
function terminZeigen(id,s){
  const g=ext.e?.[id];
  if(g)return fenster(g.t,`<p><b>${langD(g.d)}</b>${g.bis?' bis '+langD(g.bis):''}${g.von?', '+esc(g.von)+(g.ende?' bis '+esc(g.ende):''):''}</p>${g.ort?`<p style="margin-top:4px">${esc(g.ort)}</p>`:''}<div style="margin:12px 0">${marken(g.p).replace('class="marken"','class="marken links"')}</div><p class="leise">${g.g?'Dieser Termin steht in Google Kalender. Änderungen werden dort gespeichert.':'Dieser Termin kommt aus Google Kalender. Ändern oder löschen kannst du ihn nur dort.'}</p>`,!g.g?'':g.g.r?`<div class="serie"><span>Nur diesen Tag</span><button type="button" class="kn" data-d="einzel">Ändern</button><button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><span>Ganze Serie</span><button type="button" class="kn" data-d="serie">Ändern</button><button type="button" class="kn rot" data-d="serieWeg">Löschen</button></div>`:'<button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><button type="button" class="kn haupt" data-d="einzel">Ändern</button>',async(a,f,b,d)=>{
    if(a==='einzel'||a==='serie')gTerminForm(g,a==='serie');
    if(a==='einzelWeg'||a==='serieWeg'){const alles=a==='serieWeg';if(!await frage(alles?'Ganze Serie löschen?':'Termin löschen?',g.t+(alles?' wird mit allen Tagen':' am '+kurzD(g.d)+' wird')+' auch in Google Kalender gelöscht.','Löschen',1))return;d.close();await gTun({was:'weg'},g,alles,'Termin gelöscht')}
  });
  const e=D.term[id];if(!e)return;
  if(e.r&&D.reise[e.r]){sicht='reise';rOffen=e.r;packF='';zeig();return scrollTo(0,0)}
  const o={id,e,s,t:s,k:0,l:e.bis?diff(e.d,e.bis):0};
  if(!e.w)return terminForm(id,{...e});
  const bis=o.l?plus(s,o.l):'';
  fenster(titel(o),`<p><b>${langD(s)}</b>${bis?' bis '+langD(bis):''}${e.von?', '+esc(e.von)+(e.ende?' bis '+esc(e.ende):''):''}</p><p class="leise" style="margin:4px 0 14px">${esc([wieOft(e)+(e.wbis?' bis '+kurzD(e.wbis):''),e.ort,e.notiz].filter(Boolean).join('\n')).replace(/\n/g,'<br>')}</p>${e.art==='geb'?'':marken(e.p).replace('class="marken"','class="marken" style="justify-content:flex-start;max-width:none"')}${e.fahrt?`<div style="margin:14px -14px 0">${zFahrt(o).replace(/data-a="fahrer"/g,'data-d="fahrer"').replace(/<div class="oben">.*?<\/div>(?=<div class="fahrer">)/s,'')}</div>`:''}`,
  e.art==='geb'?`<button type="button" class="kn rot" data-d="serieWeg">Löschen</button><button type="button" class="kn haupt" data-d="serie">Ändern</button>`:
  `<div class="serie"><span>Nur diesen Tag</span><button type="button" class="kn" data-d="einzel">Ändern</button><button type="button" class="kn rot" data-d="einzelWeg">Löschen</button><span>Ganze Serie</span><button type="button" class="kn" data-d="serie">Ändern</button><button type="button" class="kn rot" data-d="serieWeg">Löschen</button></div>`,
  (a,f,b,d)=>{
    if(a==='fahrer'){d.close();fahrerWahl(id,s,b.dataset.k)}
    if(a==='serie')terminForm(id,{...e});
    if(a==='einzel'){const k={...e,d:s,bis:bis||'',b:fahrer(o,'b'),h:fahrer(o,'h')};for(const x of['w','wt','wbis','ex','f','ff'])delete k[x];terminForm(null,k,{id,s})}
    if(a==='einzelWeg'){d.close();tu({c:'term',id,set:{['ex.'+s]:1}});toast('Termin am '+kurzD(s)+' gelöscht',()=>tu({c:'term',id,set:{['ex.'+s]:null}}))}
    if(a==='serieWeg'){d.close();loeschen('term',id,'Termin gelöscht')}
  });
}
function loeschen(c,id,t){const alt=D[c][id];tu({c,id,del:1});toast(t,()=>tu({c,id,neu:1,set:alt}))}
/* Termin eintragen */
const ARTEN=[['termin','Termin'],['aufg','Aufgabe'],['geb','Geburtstag'],['ferien','Ferien']];
function terminForm(id,e,ausSerie){
  const art=e.art||'termin',fw=k=>{const F=leute().filter(p=>p.fahr),v=e[k]||'';return`<select class="feld" name="${k}">${opt([['','Noch offen'],...F.map(p=>[p.id,esc(p.n)]),...(v&&!F.some(p=>p.id===v)?[[esc(v),esc(pname(v))]]:[]),...(v==='geht allein'?[]:[['geht allein','Geht allein']])],esc(v))}</select>`};
  const d=fenster(id?'Termin ändern':ausSerie?'Nur diesen Tag ändern':'Neuer Termin',`
  ${ausSerie?'':`<div class="f"><div class="reiter" data-w="art">${ARTEN.filter(a=>!id||a[0]!=='aufg').map(([k,t])=>`<button type="button" data-d="art" data-v="${k}" aria-pressed="${art===k}">${t}</button>`).join('')}</div></div>`}
  <label class="f"><span data-l="t">Was</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label>
  <div class="f" data-z="termin"><span>Wer</span>${personenWahl(e.p||[],1)}</div>
  <div class="zwei"><label class="f"><span data-l="d">Datum</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f" data-z="termin ferien"><span>Bis Datum</span><input class="feld" type="date" name="bis" value="${esc(e.bis)}"></label><label class="f" data-z="geb"><span>Geburtsjahr</span><input class="feld" type="number" inputmode="numeric" name="gj" min="1900" max="2100" placeholder="wenn bekannt" value="${esc(e.gj)}"></label></div>
  <div class="zwei" data-z="termin"><label class="f"><span>Von</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><label class="f"><span>Bis</span><input class="feld" type="time" name="ende" value="${esc(e.ende)}"></label></div>
  <div data-z="termin" ${ausSerie?'hidden data-fest':''}><label class="f"><span>Wiederholen</span><select class="feld" name="w">${opt(WDH,e.w||'')}</select></label>
   <div class="f" data-y="woche">${tageWahl(e.wt?.length?e.wt:e.d?[wtag(e.d)]:[])}</div>
   <div data-y="w"><label class="f"><span>Letzter Tag der Serie</span><input class="feld" type="date" name="wbis" value="${esc(e.wbis)}"></label>
   <label class="schalter"><span>Entfällt an freien Tagen<small>an Feiertagen und in den Ferien, z. B. bei Schule oder Kindergarten</small></span><input type="checkbox" name="ff" ${e.ff?'checked':''}></label></div></div>
  <div data-z="termin"><label class="schalter"><span>Bringen und holen<small>Jemand muss hinfahren oder abholen</small></span><input type="checkbox" name="fahrt" ${e.fahrt?'checked':''}></label>
   <div class="zwei" data-y="fahrt"><label class="f"><span>Bringt</span>${fw('b')}</label><label class="f"><span>Holt ab</span>${fw('h')}</label></div>
  <label class="f" style="margin-top:8px"><span>Ort</span><input class="feld" name="ort" maxlength="120" autocomplete="off" value="${esc(e.ort)}"></label>
  <label class="f"><span>Notiz</span><textarea class="feld" name="notiz" maxlength="2000" rows="2">${esc(e.notiz)}</textarea></label></div>
  <div data-z="termin geb ferien"><label class="schalter"><span>Countdown auf der Startseite<small>Zeigt, wie viele Tage es noch sind</small></span><input type="checkbox" name="cd" ${e.cd?'checked':''}></label></div>`,
  `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,
  (a,f,b,dlg)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='art'&&b.dataset.v==='aufg')return aufgForm(null,{t:f.elements.t.value,d:f.elements.d.value,von:f.elements.von.value,p:gewaehlt(f,'p'),kal:1});
    if(a==='art'){$$('[data-w=art] button',f).forEach(x=>x.setAttribute('aria-pressed',x===b));lage()}
    if(a==='weg'){dlg.close();loeschen('term',id,'Termin gelöscht')}
    if(a==='ok'){
      const v=n=>f.elements[n].value.trim(),A=ausSerie?'termin':gewaehlt(f,'art')[0],T=A==='termin',n={t:v('t'),d:v('d')};
      if(!n.t)return fehl(f,A==='geb'?'Bitte trag ein, wer Geburtstag hat.':'Bitte gib dem Termin einen Namen.');
      if(!n.d)return fehl(f,'Bitte wähle ein Datum.');
      n.art=T?'':A;n.p=T?gewaehlt(f,'p'):[];if(!n.p.length)n.p='';
      n.bis=A!=='geb'&&v('bis')>n.d?v('bis'):'';
      if(A!=='geb'&&v('bis')&&v('bis')<n.d)return fehl(f,'Das Bis-Datum liegt vor dem Beginn.');
      n.von=T?v('von'):'';n.ende=T&&n.von?v('ende'):'';
      if(T&&!n.von&&v('ende'))return fehl(f,'Bitte trag auch ein, wann der Termin beginnt.');
      n.w=A==='geb'?'jahr':T?v('w'):'';
      const wt=gewaehlt(f,'wt').map(Number);
      n.wt=T&&/^woche/.test(n.w)?wt:'';if(n.wt&&!n.wt.length)return fehl(f,'Bitte wähle mindestens einen Wochentag.');
      n.wbis=T&&n.w?v('wbis'):'';if(n.wbis&&n.wbis<n.d)return fehl(f,'Der letzte Tag der Serie liegt vor dem Beginn.');
      n.ff=T&&n.w&&f.elements.ff.checked?1:'';n.fahrt=T&&f.elements.fahrt.checked?1:'';n.b=n.fahrt?v('b'):'';n.h=n.fahrt?v('h'):'';
      n.cd=f.elements.cd.checked?1:'';n.ort=T?v('ort'):'';n.notiz=T?v('notiz'):'';n.gj=A!=='geb'?'':+v('gj')>1800?+v('gj'):n.d.slice(0,4)<heute().slice(0,4)?+n.d.slice(0,4):'';
      dlg.close();
      if(id)tu({c:'term',id,set:setzen(D.term[id],n)});
      else tu(...(ausSerie?[{c:'term',id:ausSerie.id,set:{['ex.'+ausSerie.s]:1}}]:[]),{c:'term',id:neuId('t'),neu:1,set:setzen(null,n)});
      const naechst=n.w&&n.w!=='jahr'?'':', '+kurzD(n.d);
      toast('Gespeichert: '+n.t+(A==='geb'?'':naechst));
    }
  });
  const f=$('form',d),lage=()=>{
    const A=ausSerie?'termin':gewaehlt(f,'art')[0],w=f.elements.w.value;
    $$('[data-z]',f).forEach(x=>{if(!x.hasAttribute('data-fest'))x.hidden=!x.dataset.z.split(' ').includes(A)});
    $('[data-y=w]',f).hidden=!w;$('[data-y=woche]',f).hidden=!/^woche/.test(w);$('[data-y=fahrt]',f).hidden=!f.elements.fahrt.checked;
    $('[data-l=t]',f).textContent=A==='geb'?'Wer hat Geburtstag':'Was';$('[data-l=d]',f).textContent=A==='geb'?'Geburtstag':w?'Erster Tag':A==='ferien'?'Von':'Datum';
  };
  f.addEventListener('change',x=>{if(x.target.name==='d'&&x.target.value&&f.elements.w.value.startsWith('woche')&&gewaehlt(f,'wt').length<2)$$('[data-w=wt] button',f).forEach(b=>b.setAttribute('aria-pressed',+b.dataset.v===wtag(x.target.value)));
    if(x.target.name==='w'&&f.elements.d.value&&!gewaehlt(f,'wt').length)$(`[data-w=wt] [data-v="${wtag(f.elements.d.value)}"]`,f).setAttribute('aria-pressed',true);lage()});
  lage();if(!e.t&&!TAFEL)f.elements.t.focus();
}
/* Wer bringt, wer holt */
function fahrerWahl(id,s,k){
  const e=D.term[id];if(!e)return;const o={id,e,s,t:s,k:0,l:0},v=fahrer(o,k),F=leute().filter(p=>p.fahr);
  fenster((k==='b'?'Wer bringt':'Wer holt')+(e.p?.length?' '+e.p.map(pname).join(' und '):'')+'?',`<p class="leise" style="margin-bottom:14px">${esc(e.t)}, ${langD(s)}</p><div class="wahl" style="margin-bottom:16px">${F.map(p=>`<button type="button" data-d="nimm" data-v="${p.id}" aria-pressed="${v===p.id}" style="--f:${esc(p.f)}">${esc(p.n)}</button>`).join('')}<button type="button" data-d="nimm" data-v="geht allein" aria-pressed="${v==='geht allein'}" style="--f:#b9c6d2">Geht allein</button><button type="button" data-d="nimm" data-v="" aria-pressed="${!v}" style="--f:#b9c6d2">Noch offen</button></div>
  <label class="f"><span>Jemand anderer</span><div class="neu" style="margin:0"><input name="x" maxlength="40" autocomplete="off" placeholder="z. B. Oma" value="${esc(v&&!D.pers[v]&&v!=='geht allein'?v:'')}"><button class="kn haupt">Eintragen</button></div></label>
  ${e.w?'<label class="schalter"><span>Gilt für die ganze Serie<small>sonst nur an diesem Tag</small></span><input type="checkbox" name="immer"></label>':''}${F.length?'':'<p class="leise">Wer selbst fährt, legst du in den Einstellungen bei „Familie“ fest.</p>'}`,'',
  (a,f,b,d)=>{
    const x=a==='nimm'?b.dataset.v:a==='ok'?f.elements.x.value.trim():null;if(x===null||a==='ok'&&!x)return;
    d.close();const set={};
    if(!e.w)set[k]=x||null;
    else if(f.elements.immer.checked){set[k]=x||null;for(const[t,w]of Object.entries(e.f||{}))if(t>=s&&k in w){const r={...w};delete r[k];set['f.'+t]=Object.keys(r).length?r:null}}
    else set['f.'+s]={...(e.f?.[s]||{}),[k]:x};
    tu({c:'term',id,set});
  });
}
/* Aufgabe */
function tagWahl(d,n){
  const h=heute(),st=montag(h);let r=[1,2,3,4,5,6,0].map(x=>`<span class="leise">${KT[x]}</span>`).join('');
  for(let i=0;i<n;i++){const s=plus(st,i),z=s<h?0:tag(s).filter(o=>o.e.art!=='ferien').length+aufgAm(s).length;r+=`<button type="button" data-d="tag" data-v="${s}" aria-pressed="${s===d}" ${s<h?'disabled':''} aria-label="${langD(s)}, ${z} Einträge" class="${s===h?'h':''}">${tnr(s)}<small>${'•'.repeat(Math.min(z,4))}</small></button>`}
  return`<div class="tage">${r}</div>`;
}
/* Aufgabe auf einen Tag legen */
function planen(id){
  const e=D.aufg[id];if(!e)return;
  fenster('Einplanen: '+e.t,`<div class="f"><span>Wer</span>${personenWahl(e.p||[],1)}</div><label class="f"><span>Uhrzeit, wenn sie wichtig ist</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label><div class="f"><span>An welchem Tag</span>${tagWahl(e.d,21)}</div><p class="leise">Punkte zeigen, wie viel an dem Tag schon los ist. Ein Tipp auf den Tag plant ein.</p>`,'',(a,f,b,d)=>{
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='tag'){const p=gewaehlt(f,'p');d.close();legen(id,b.dataset.v,{von:f.elements.von.value,p:p.length?p:''})}
  });
}
function legen(id,s,mehr={}){
  const e=D.aufg[id];if(!e||e.w)return;
  const set=setzen(e,{d:s,...mehr}),alt=Object.fromEntries(Object.keys(set).map(k=>[k,e[k]??null]));if(!Object.keys(set).length)return;
  tu({c:'aufg',id,set});toast(s?'Eingeplant: '+(diff(heute(),s)<2?naheD(s).toLowerCase():langD(s)):'Nicht mehr eingeplant',()=>tu({c:'aufg',id,set:alt}));
}
function aufgForm(id,vor){
  const e=id?D.aufg[id]:{p:filter?[filter]:[],...vor};if(!e)return;
  const d=fenster(id?'Aufgabe ändern':'Neue Aufgabe',`${e.kal?`<div class="f"><div class="reiter">${ARTEN.map(([k,t])=>`<button type="button" data-d="art" data-v="${k}" aria-pressed="${k==='aufg'}">${t}</button>`).join('')}</div></div>`:''}<label class="f"><span>Was</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label><div class="f"><span>Wer</span>${personenWahl(e.p||[],1)}</div>
  <div class="f" data-y="tage"><span>Wann</span>${tagWahl(e.d,14)}</div>
  <div class="zwei"><label class="f"><span data-l="d">Datum</span><input class="feld" type="date" name="d" value="${esc(e.d)}"></label><label class="f"><span>Uhrzeit</span><input class="feld" type="time" name="von" value="${esc(e.von)}"></label></div>
  <label class="f"><span>Wiederholen</span><select class="feld" name="w">${opt(WDH,e.w||'')}</select></label><div class="f" data-y="woche">${tageWahl(e.wt?.length?e.wt:e.d?[wtag(e.d)]:[wtag(heute())])}</div><label class="schalter" data-y="w"><span>Entfällt an freien Tagen<small>an Feiertagen und in den Ferien</small></span><input type="checkbox" name="ff" ${e.ff?'checked':''}></label>
  <label class="f"><span>Notiz</span><input class="feld" name="notiz" maxlength="300" autocomplete="off" value="${esc(e.notiz)}"></label>`,
  `${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,dlg)=>{
    if(a==='art'&&b.dataset.v!=='aufg')return terminForm(null,{art:b.dataset.v,t:f.elements.t.value,d:f.elements.d.value||heute(),von:f.elements.von.value,p:gewaehlt(f,'p')});
    if(a==='wahl')b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');
    if(a==='tag'){f.elements.d.value=f.elements.d.value===b.dataset.v?'':b.dataset.v;lage({target:f.elements.d})}
    if(a==='weg'){dlg.close();loeschen('aufg',id,'Aufgabe gelöscht')}
    if(a==='ok'){const v=n=>f.elements[n].value.trim(),n={t:v('t'),d:v('d'),von:v('von'),w:v('w'),notiz:v('notiz'),p:gewaehlt(f,'p')};if(!n.t)return fehl(f,'Bitte schreib, was zu tun ist.');
      if(!n.p.length)n.p='';if((n.w||n.von)&&!n.d)n.d=heute();n.wt=/^woche/.test(n.w)?gewaehlt(f,'wt').map(Number):'';if(n.wt&&!n.wt.length)return fehl(f,'Bitte wähle mindestens einen Wochentag.');n.ff=n.w&&f.elements.ff.checked?1:'';
      dlg.close();const i=id||neuId('a');tu({c:'aufg',id:i,...(id?{}:{neu:1}),set:setzen(D.aufg[id],n)})}
  });
  const f=$('form',d),lage=x=>{const w=f.elements.w.value,t=f.elements.d.value;$('[data-y=woche]',f).hidden=!/^woche/.test(w);$('[data-y=w]',f).hidden=!w;$('[data-y=tage]',f).hidden=!!w;$('[data-l=d]',f).textContent=w?'Erster Tag':'Datum';
    $$('[data-d=tag]',f).forEach(b=>b.setAttribute('aria-pressed',b.dataset.v===t));
    if(x?.target?.name==='d'&&t&&gewaehlt(f,'wt').length<2)$$('[data-w=wt] button',f).forEach(b=>b.setAttribute('aria-pressed',+b.dataset.v===wtag(t)))};
  f.addEventListener('change',lage);lage();if(!e.t&&!TAFEL)f.elements.t.focus();
}
/* Einkauf. Mengen: Kürzel, Mehrzahl, Schritt für Plus und Minus, andere Schreibweisen */
const EINH=[['Stk.','Stk.',1,'stk stück x st'],['kg','kg',.5,''],['dag','dag',5,'dkg'],['g','g',50,''],['l','l',.5,'liter'],['ml','ml',100,''],['Packung','Packungen',1,'pkg pkg. packungen'],['Dose','Dosen',1,'dosen'],['Flasche','Flaschen',1,'flaschen'],['Becher','Becher',1,''],['Glas','Gläser',1,'gläser'],['Bund','Bund',1,''],['Sackerl','Sackerl',1,'']];
const einh=u=>{u=u.trim().toLowerCase();return!u?EINH[0]:EINH.find(e=>e[0].toLowerCase()===u||e[3].split(' ').includes(u))};
/* „1,5 kg“ zerlegen; Freies wie „2 l + 1 Dose“ bleibt, wie es ist */
const mTeile=t=>{const m=String(t||'').trim().match(/^(\d+(?:[.,]\d+)?|\d+\/[1-9]\d*)\s*([a-zäöüß]*\.?)$/i);if(!m)return null;const[a,b]=m[1].split('/');return{n:b?a/b:+a.replace(',','.'),u:m[2],e:einh(m[2])}};
const mBau=(n,e,u)=>(Math.round(n*100)/100+'').replace('.',',')+' '+(e?e[n>1?1:0]:u);
const mText=t=>{const m=mTeile(t);return m?mBau(m.n,m.e,m.u):t};
const mPlus=(a,b)=>{const x=mTeile(a),y=mTeile(b);return x&&y&&(x.e?x.e===y.e:x.u.toLowerCase()===y.u.toLowerCase())?mBau(x.n+y.n,x.e,x.u):a+' + '+b};
function einkaufen(text){
  const ops=[],akt={};let n=0;
  for(let t of text.split(/\n|,(?!\d)/)){
    t=t.replace(/^[\s\-•*]+/,'').trim();if(!t)continue;
    const m=t.match(/^(\d+(?:[.,/]\d+)?\s*(?:kg|dag|dkg|g|l|ml|cl|x|stk\.?|stück|pkg\.?|packung(?:en)?|packerl|dosen?|flaschen?|becher|bund|el|tl|zehen?|glas|gläser|sackerl)?)\s+(\D.*)$/i),menge=m?m[1]:'',name=(m?m[2]:t).slice(0,80),k=name.toLowerCase();
    if(akt[k])continue;akt[k]=1;n++;
    const da=Object.entries(D.eink).find(([,e])=>e.t.toLowerCase()===k),am=new Date().toISOString();
    if(da){const alt=da[1].offen?da[1].menge:'';ops.push({c:'eink',id:da[0],set:{offen:1,am,menge:alt&&menge?mPlus(alt,menge):menge||alt||null,...(eLaden&&da[1].laden&&da[1].laden!==eLaden?{laden:eLaden}:{})}})}
    else ops.push({c:'eink',id:neuId('i')+n,neu:1,set:{t:name[0].toUpperCase()+name.slice(1),abt:abtVon(name),offen:1,am,...(menge?{menge}:{}),...(eLaden?{laden:eLaden}:{})}});
  }
  tu(ops);return n;
}
function einkEdit(id){
  const e=D.eink[id];if(!e)return;
  const zeigE=f=>{const v=f.elements.menge.value.trim(),m=v&&mTeile(v);$$('[data-d=einheit]',f).forEach(x=>x.setAttribute('aria-pressed',!!m&&m.e===EINH[x.dataset.v]));$('[data-d=minus]',f).disabled=!m;$('[data-d=plus]',f).disabled=!!v&&!m};
  const d=fenster(e.t,`<div class="f"><span>Menge</span><div class="stufe"><button type="button" class="kn" data-d="minus" aria-label="Weniger">−</button><input class="feld" name="menge" maxlength="40" autocomplete="off" aria-label="Menge" placeholder="keine" value="${esc(e.menge?mText(e.menge):'')}"><button type="button" class="kn" data-d="plus" aria-label="Mehr">+</button></div><div class="wahl neutral">${EINH.map((x,i)=>`<button type="button" data-d="einheit" data-v="${i}" aria-pressed="false">${x[0]==='Stk.'?'Stück':x[0]}</button>`).join('')}</div></div><div class="zwei"><label class="f"><span>Was</span><input class="feld" name="t" maxlength="80" value="${esc(e.t)}"></label><label class="f"><span>Abteilung</span><select class="feld" name="abt">${opt(ABT.map(a=>[a[0],a[0]]),e.abt)}</select></label></div><div class="f"><span>Geschäft</span><div class="wahl neutral" data-w="laden">${['',...new Set([...laeden().map(x=>x[0]),...LAEDEN])].map(l=>`<button type="button" data-d="laden" data-v="${esc(l)}" aria-pressed="${(e.laden||'')===l}">${esc(l||'Egal')}</button>`).join('')}</div><input class="feld" name="laden" maxlength="30" autocomplete="off" aria-label="Anderes Geschäft" placeholder="Anderes Geschäft" style="margin-top:8px"></div>${PR.stand&&Object.keys(PR.stand).length?`<div class="f"><span>Preise heute</span><div class="liste rahmen" id="prh" data-id="${id}">${prodZeilen(id)}</div></div>`:''}${pFelder(e)}<label class="f"><span>Notiz</span><input class="feld" name="notiz" maxlength="120" autocomplete="off" placeholder="z. B. die im blauen Packerl" value="${esc(e.notiz)}"></label>${link(wgwSuche(e.t),'Auf wogibtswas.at nach Angeboten suchen','klein')}`,'<button type="button" class="kn rot" data-d="weg">Löschen</button><button class="kn haupt">Speichern</button>',(a,f,b,d)=>{
    const i=f.elements.menge,m=mTeile(i.value);
    if(a==='plus'||a==='minus'){
      if(!m){if(a==='plus'&&!i.value.trim())i.value=mBau(1,EINH[0]);return zeigE(f)}
      const st=m.e?.[2]||1,n=a==='plus'?(Math.floor(m.n/st+1e-9)+1)*st:(Math.ceil(m.n/st-1e-9)-1)*st;i.value=n>0?mBau(n,m.e,m.u):'';return zeigE(f)}
    if(a==='einheit'){const x=EINH[b.dataset.v],alt=m?.e,gr=y=>y[2]>=5;i.value=mBau(m&&!!alt&&gr(alt)===gr(x)?m.n:m&&!gr(x)&&!(alt&&gr(alt))?m.n:gr(x)?({dag:10,g:250,ml:250})[x[0]]:1,x);return zeigE(f)}
    if(a==='prod')return prodWahl(id,b.dataset.v);
    if(a==='laden'){$$('[data-d=laden]',f).forEach(x=>x.setAttribute('aria-pressed',x===b));f.elements.laden.value=''}
    if(a==='weg'){d.close();loeschen('eink',id,e.t+' gelöscht')}
    if(a==='ok'){const t=f.elements.t.value.trim();if(!t)return;const pr=pLesen(f,e);if(!pr)return;d.close();tu({c:'eink',id,set:{...pr,...setzen(e,{t,menge:mText(i.value.trim()),abt:f.elements.abt.value,laden:f.elements.laden.value.trim()||gewaehlt(f,'laden')[0]||'',notiz:f.elements.notiz.value.trim()})}})}});
  const f=$('form',d);f.addEventListener('input',x=>{if(x.target.setCustomValidity)$$('[data-p],[data-b]',f).forEach(y=>y.setCustomValidity(''))});f.elements.menge.oninput=()=>zeigE(f);zeigE(f);
}
function abtForm(l=eLaden){
  let L=abtFolge(l);
  const male=()=>L.map((n,i)=>`<div class="zeile"><span class="txt">${n}</span><button type="button" class="rund" data-d="hoch" data-v="${i}" aria-label="${n} weiter nach oben" ${i?'':'disabled'} style="transform:rotate(90deg)">${ic('rueck')}</button><button type="button" class="rund" data-d="runter" data-v="${i}" aria-label="${n} weiter nach unten" ${i<L.length-1?'':'disabled'} style="transform:rotate(90deg)">${ic('vor')}</button></div>`).join('');
  fenster(l?'Reihenfolge bei '+l:'Reihenfolge der Abteilungen',`<p class="leise" style="margin-bottom:12px">So, wie ihr durch das Geschäft geht.${l?' Gilt nur für '+esc(l)+'.':' Gilt überall, wo nichts Eigenes eingestellt ist.'}</p><div class="liste" id="abtl">${male()}</div>`,`${D.opt[abtId(l)]?'<button type="button" class="kn" data-d="weg">Zurücksetzen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    if(a==='hoch'||a==='runter'){const i=+b.dataset.v,j=i+(a==='hoch'?-1:1);[L[i],L[j]]=[L[j],L[i]];$('#abtl').innerHTML=male();const x=$(`[data-d=${a}][data-v="${j}"]`,f);(x.disabled?$(`[data-d=${a==='hoch'?'runter':'hoch'}][data-v="${j}"]`,f):x).focus()}
    if(a==='weg'){d.close();tu({c:'opt',id:abtId(l),del:1})}
    if(a==='ok'){d.close();tu({c:'opt',id:abtId(l),neu:1,set:{l:L.join('|')}});toast('Reihenfolge gespeichert')}
  });
}
/* Müllabfuhr */
const mDatum=s=>tnr(s)+'.'+(mnr(s)+1)+'.'+s.slice(0,4);
/* „5.1.“, „5.1.2027“ oder „2027-01-05“ aus freiem Text holen. Ohne Jahr ist der nächste solche Tag gemeint. */
function mLesen(t){
  const r=new Set(),gut=(j,m,d)=>{const s=j+'-'+zz(m)+'-'+zz(d);return m>=1&&m<=12&&d>=1&&iso(dt(j+'-'+zz(m)+'-01')).slice(0,7)===s.slice(0,7)&&d<=monatstage(s)?s:''};
  t=t.replace(/(\d{4})-(\d\d)-(\d\d)/g,(_,j,m,d)=>{const s=gut(+j,+m,+d);if(s)r.add(s);return' '});
  for(const[,d,m,j]of t.matchAll(/(\d{1,2})\.\s*(\d{1,2})\.?(?:\s*(\d{4}|\d{2})(?!\d|\.))?/g)){let s=gut(j?+(j.length===2?'20'+j:j):+heute().slice(0,4),+m,+d);if(s&&!j&&s<heute())s=gut(+heute().slice(0,4)+1,+m,+d);if(s)r.add(s)}
  return[...r].sort();
}
function muellForm(id){
  const m=D.muell[id]||{},h=heute(),x=Object.keys(m.x||{}).filter(s=>s>=h).sort(),nae=m.iv?mTage({...m,x:null},6):[];
  const d=fenster(id?m.t:'Tonne hinzufügen',`${id?'':`<div class="f"><div class="wahl neutral">${MART.map(([t])=>`<button type="button" data-d="art" data-v="${t}">${t}</button>`).join('')}</div></div>`}<label class="f"><span>Was wird abgeholt</span><input class="feld" name="t" maxlength="60" autocomplete="off" value="${esc(m.t)}"></label>
  <div class="f"><span>Farbe</span><div class="wahl" data-w="f">${MART.map(([t,f])=>`<button type="button" data-d="farbe" data-v="${f}" aria-pressed="${(m.f||MART[0][1])===f}" aria-label="Farbe wie ${t}" class="tf">${tonne(f)}</button>`).join('')}</div></div>
  <div class="zwei"><label class="f"><span>Wie oft</span><select class="feld" name="iv">${opt([['','Nur einzelne Tage'],['1','Jede Woche'],['2','Alle 2 Wochen'],['3','Alle 3 Wochen'],['4','Alle 4 Wochen'],['6','Alle 6 Wochen'],['8','Alle 8 Wochen']],String(m.iv||(id?'':'2')))}</select></label><label class="f" data-y="iv"><span>Nächste Abholung</span><input class="feld" type="date" name="d" value="${esc(nae[0]||m.d)}"></label></div>
  ${nae.length?`<div class="f" data-y="iv"><span>Verschoben, zum Beispiel wegen eines Feiertags?</span><div class="liste">${nae.map(s=>`<label class="zeile"><span class="txt">${langD(s)}${feiertag(s)?`<br><small class="spaet">${esc(feiertag(s))}, bitte prüfen</small>`:''}</span><input class="feld mv" type="date" data-alt="${s}" value="${s}" aria-label="Abholung vom ${langD(s)} verschieben"></label>`).join('')}</div></div>`:''}
  <label class="f"><span data-l="x">Einzelne Tage</span><textarea class="feld" name="x" rows="3" maxlength="4000" placeholder="12.1.2027, 9.2.2027">${x.map(mDatum).join(', ')}</textarea></label>`,`${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    const E=f.elements,farbe=c=>$$('[data-d=farbe]',f).forEach(x=>x.setAttribute('aria-pressed',x.dataset.v===c));
    if(a==='art'){E.t.value=b.dataset.v;farbe(mFarbe(b.dataset.v))}
    if(a==='farbe')farbe(b.dataset.v);
    if(a==='weg'){d.close();loeschen('muell',id,m.t+' gelöscht')}
    if(a==='ok'){
      const t=E.t.value.trim(),iv=+E.iv.value||'',neu=mLesen(E.x.value);if(!t)return fehl(f,'Bitte trag ein, was abgeholt wird.');
      if(iv&&!E.d.value)return fehl(f,'Bitte trag ein, wann das nächste Mal abgeholt wird.');
      if(E.x.value.trim()&&!neu.length)return fehl(f,'Ich erkenne kein Datum. Schreib die Tage so: 12.1.2027, 9.2.2027');
      if(!iv&&!neu.length)return fehl(f,'Bitte trag mindestens einen Tag ein.');
      const gleich=id&&iv===(m.iv||'')&&E.d.value===(nae[0]||m.d),set=setzen(m,{t,f:gewaehlt(f,'f')[0],iv,...(gleich?{}:{d:iv?E.d.value:'',ex:''})});
      const soll=new Set(neu);
      if(gleich)for(const i of $$('.mv',f))if(i.value!==i.dataset.alt){set['ex.'+i.dataset.alt]=1;if(i.value)soll.add(i.value)}
      for(const s of x)if(!soll.has(s))set['x.'+s]=null;
      for(const s of soll)if(!m.x?.[s])set['x.'+s]=1;
      d.close();tu({c:'muell',id:id||neuId('m'),neu:1,set});toast('Gespeichert: '+t);
    }
  });
  const f=$('form',d),lage=()=>{const w=!!f.elements.iv.value;$$('[data-y=iv]',f).forEach(e=>e.hidden=!w);$('[data-l=x]',f).textContent=w?'Zusätzliche Tage':'Abholtage'};
  f.elements.iv.onchange=lage;lage();
}
async function muellDatei(datei){
  let r;if(datei.size>1500000)return toast('Die Datei ist zu groß.');
  try{r=await api('kalenderdatei',{ics:await datei.text()},30)}catch(e){return toast(e.message)}
  if(!r.arten.length)return toast('In der Datei stehen keine Termine ab heute.');
  fenster('Abholtage übernehmen',`<p class="leise" style="margin-bottom:12px">Das steht in der Datei. Nimm weg, was ihr nicht braucht. Gibt es eine Tonne mit diesem Namen schon, werden ihre Tage ersetzt.</p><div class="liste">${r.arten.map(([t,L],i)=>`<label class="zeile">${tonne(mFarbe(t))}<span class="txt">${esc(t)}<br><small>${L.length===1?'1 Abholung':L.length+' Abholungen'}, nächste ${kurzD(L[0])}</small></span><input type="checkbox" name="m${i}" checked></label>`).join('')}</div>`,'<button class="kn haupt">Übernehmen</button>',(a,f,b,d)=>{
    if(a!=='ok')return;const W=r.arten.filter((_,i)=>f.elements['m'+i].checked);if(!W.length)return fehl(f,'Bitte wähl mindestens eine Tonne aus.');
    d.close();tu(W.map(([t,L],i)=>{const da=Object.entries(D.muell).find(([,m])=>m.t.toLowerCase()===t.toLowerCase());return{c:'muell',id:da?da[0]:neuId('m')+i,neu:1,set:{t,f:da?.[1].f||mFarbe(t),iv:null,d:null,ex:null,x:Object.fromEntries(L.map(s=>[s,1]))}}}));
    toast(W.length===1?'1 Tonne übernommen':W.length+' Tonnen übernommen');
  });
}
/* Essen */
function essenForm(s,k){
  const id='e'+s+'-'+k,e=D.essen[id]||{},alt={};
  for(const[i,x]of Object.entries(D.essen).sort((a,b)=>a[0]<b[0]?1:-1))if(i!==id&&x.t&&!alt[x.t.toLowerCase()])alt[x.t.toLowerCase()]=x;
  const V=Object.values(alt).slice(0,14);
  const d=fenster((k==='m'?'Mittagessen':'Abendessen')+' am '+TAGE[wtag(s)],`<label class="f"><span>Was gibt es</span><input class="feld" name="t" maxlength="120" autocomplete="off" value="${esc(e.t)}"></label>${V.length?`<div class="f"><span>Gab es schon</span><div class="wahl">${V.map((x,i)=>`<button type="button" data-d="alt" data-v="${i}">${esc(x.t)}</button>`).join('')}</div></div>`:''}<label class="f"><span>Zutaten, eine pro Zeile</span><textarea class="feld" name="z" rows="4" maxlength="2000" placeholder="500 g Faschiertes&#10;Spaghetti">${esc(e.z)}</textarea></label><label class="schalter"><span>Zutaten auf die Einkaufsliste</span><input type="checkbox" name="ek"></label>`,
  `${e.t?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,dlg)=>{
    if(a==='alt'){const x=V[b.dataset.v];f.elements.t.value=x.t;f.elements.z.value=x.z||''}
    if(a==='weg'){dlg.close();loeschen('essen',id,'Gelöscht')}
    if(a==='ok'){const t=f.elements.t.value.trim(),z=f.elements.z.value.trim();if(!t)return fehl(f,'Bitte trag ein, was es gibt.');dlg.close();tu({c:'essen',id,neu:1,set:setzen(D.essen[id],{t,z})});if(f.elements.ek.checked&&z){const n=einkaufen(z);toast(n+(n===1?' Zutat steht':' Zutaten stehen')+' auf der Einkaufsliste')}}
  });
  if(!e.t&&!TAFEL)$('[name=t]',d).focus();
}
/* Google Kalender verbinden */
/* Schlüssel für eine private GitHub-Ablage; er wird nur gespeichert, wenn GitHub ihn annimmt */
function ghForm(){
  fenster('GitHub-Schlüssel',`<p class="leise" style="margin-bottom:14px">Damit holt die Familienzentrale Updates auch aus einer privaten Ablage. Der Schlüssel bleibt auf eurem Server und wird hier nicht mehr angezeigt.</p><div class="f"><span>So bekommst du ihn</span><ol style="padding-left:22px;line-height:1.5"><li>github.com/settings/personal-access-tokens öffnen und „Generate new token“ wählen.</li><li>Einen Namen vergeben und die Laufzeit festlegen.</li><li>„Only select repositories“ wählen, dann nur „Familienzentrale“.</li><li>Bei den Berechtigungen „Contents“ auf „Read-only“ stellen.</li><li>„Generate token“ tippen und den Schlüssel kopieren.</li></ol></div><label class="f"><span>Schlüssel</span><input class="feld" type="password" name="s" maxlength="260" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="github_pat_…"></label>`,`${links?.gh?'<button type="button" class="kn rot" data-d="weg">Entfernen</button>':''}<button class="kn haupt">Prüfen und speichern</button>`,async(a,f,b,d)=>{
    if(a!=='ok'&&a!=='weg')return;const s=f.elements.s.value.trim(),k=$('.haupt',f);
    if(a==='ok'&&!s)return fehl(f,'Bitte füg den Schlüssel von GitHub ein.');
    k.disabled=true;
    try{await api('update',{was:'schluessel',s:a==='weg'?'':s});links.gh=a==='ok';d.close();toast(a==='ok'?'Schlüssel ist gespeichert':'Schlüssel ist entfernt');upd=null;zeig();updSehen()}catch(e){k.disabled=false;fehl(f,e.message)}
  });
}
const gWer=p=>`<div class="f"><span>Für wen</span><div class="wahl" data-w="p">${[...leute(),{id:'',n:'Alle',f:'#b9c6d2'}].map(x=>`<button type="button" data-d="wer" data-v="${x.id}" aria-pressed="${x.id===p}" style="--f:${esc(x.f)}">${esc(x.n)}</button>`).join('')}</div></div>`;
const gListen=(...x)=>`<ol style="padding-left:22px;line-height:1.5">${x.map(t=>`<li>${t}</li>`).join('')}</ol>`;
/* Schlüssel des Dienstkontos: einmalig, danach reicht das Freigeben der Kalender */
function gKontoForm(p,c){
  fenster('Google-Schlüssel einrichten',`<p class="leise" style="margin-bottom:14px">Damit die Familienzentrale in Google schreiben darf, braucht sie einen eigenen Zugang. Das ist einmal am Computer zu machen und kostet nichts.</p><div class="f"><span>So geht es</span>${gListen('console.cloud.google.com öffnen, anmelden und ein neues Projekt anlegen, z. B. „Familienzentrale“.','Oben nach „Google Calendar API“ suchen und „Aktivieren“ wählen.','Im Menü „IAM und Verwaltung“, dann „Dienstkonten“, „Dienstkonto erstellen“. Ein Name reicht, Rollen sind nicht nötig.','Das neue Dienstkonto anklicken, „Schlüssel“, „Schlüssel hinzufügen“, „Neuen Schlüssel erstellen“, „JSON“. Eine Datei wird heruntergeladen.')}</div><label class="f"><span>Diese Datei auswählen</span><input class="feld" type="file" name="s" accept=".json,application/json"></label><p class="leise">Der Schlüssel bleibt auf eurem Server und wird nicht mehr angezeigt. Lösch die Datei danach und schick sie niemandem.</p>`,'<button class="kn haupt">Prüfen und speichern</button>',async(a,f,b,d)=>{
    if(a!=='ok')return;const x=f.elements.s.files[0],k=$('.df .haupt',f);if(!x)return fehl(f,'Bitte wähl die JSON-Datei aus.');if(x.size>20000)return fehl(f,'Das ist nicht die richtige Datei.');
    k.disabled=true;k.textContent='Wird geprüft …';
    try{const r=await api('google',{was:'konto',s:await x.text()},40);gListe=r.liste;gKonto=r.konto;zeig();toast('Der Schlüssel funktioniert');gForm(p,c)}catch(e){k.disabled=false;k.textContent='Prüfen und speichern';fehl(f,e.message)}
  });
}
function gForm(p='',c='',nur=0){
  if(!nur&&!gKonto&&gListe===null)return api('google').then(r=>{gListe=r.liste;gKonto=r.konto;gForm(p,c)}).catch(e=>toast(e.message));
  const art=`<div class="f"><div class="reiter"><button type="button" data-d="art" data-v="" aria-pressed="${!nur}">Lesen und schreiben</button><button type="button" data-d="art" data-v="1" aria-pressed="${!!nur}">Nur lesen</button></div></div>`;
  fenster('Google Kalender verbinden',art+gWer(p)+(nur?`<div class="f"><span>So findest du die Adresse</span>${gListen('Am Computer calendar.google.com öffnen. In der App geht es nicht.','Zahnrad, dann Einstellungen.','Links den Kalender anklicken, dann „Kalender integrieren“.','„Privatadresse im iCal-Format“ kopieren. Sie heißt manchmal auch „Geheime Adresse“.')}</div>
  <label class="f"><span>Adresse einfügen</span><input class="feld" name="a" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="https://calendar.google.com/calendar/ical/…"></label><p class="leise">Die Adresse bleibt am Server und wird nirgends angezeigt. Gib sie sonst niemandem.</p>`:!gKonto?'<p>Dafür fehlt noch der Google-Schlüssel. Er wird einmal für die ganze Familie eingerichtet.</p>':`<div class="f"><span>Kalender freigeben</span>${gListen('Am Computer calendar.google.com öffnen, mit dem Konto, dem der Kalender gehört.','Zahnrad, Einstellungen, links den Kalender anklicken.','Bei „Für bestimmte Personen freigeben“ diese Adresse hinzufügen und „Änderungen an Terminen vornehmen“ wählen:')}<div class="adr" style="margin:8px 0"><input class="feld" id="gk" readonly value="${esc(gKonto)}" aria-label="Adresse der Familienzentrale"><button type="button" class="kn" data-d="kopie">Kopieren</button></div></div>
  <label class="f"><span>Kalender-ID</span><input class="feld" name="c" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="name@gmail.com" value="${esc(c)}"></label><p class="leise">Beim Hauptkalender ist das die Gmail-Adresse. Bei anderen steht sie unter „Kalender integrieren“. Eure kommenden Termine werden nach dem Verbinden in den Kalender eingetragen.</p>`),`<button class="kn haupt">${!nur&&!gKonto?'Schlüssel einrichten':'Verbinden'}</button>`,async(a,f,b,d)=>{
    if(a==='wer')$$('[data-d=wer]',f).forEach(x=>x.setAttribute('aria-pressed',x===b));
    const w=$('[data-d=wer][aria-pressed=true]',f);
    if(a==='kopie')return A.kopie({id:'gk'});
    if(a==='art')return gForm(w?w.dataset.v:null,f.elements.c?.value||c,b.dataset.v?1:0);
    if(a==='ok'){
      if(!nur&&!gKonto)return gKontoForm(w?w.dataset.v:null,c);
      const u=f.elements[nur?'a':'c'].value.trim(),k=$('.df .haupt',f);if(!w)return fehl(f,'Bitte wähl aus, zu wem der Kalender gehört.');if(!u)return fehl(f,nur?'Bitte füg die Adresse ein.':'Bitte trag die Kalender-ID ein.');
      k.disabled=true;k.textContent='Wird verbunden …';
      try{gListe=(await api('google',nur?{was:'neu',p:w.dataset.v,a:u}:{was:'schreib',p:w.dataset.v,c:u},40)).liste;d.close();zeig();
        if(nur){toast(gListe.at(-1).anz+' Termine aus Google übernommen');extern()}else{toast('Verbunden. Die Termine werden abgeglichen.');await extern(1);gListe=(await api('google')).liste;if(sicht==='mehr')zeig()}}
      catch(e){if(!$('.df .haupt',f))return toast(e.message);k.disabled=false;k.textContent='Verbinden';fehl(f,e.message)}
    }
  });
}
/* Person */
function persForm(id){
  const e=id?D.pers[id]:{f:FARBEN.find(f=>!leute().some(p=>p.f===f))||FARBEN[0]};
  fenster(id?e.n:'Neue Person',`<label class="f"><span>Name</span><input class="feld" name="n" maxlength="30" autocomplete="off" value="${esc(e.n)}"></label><div class="f"><span>Farbe</span><div class="farben" data-w="f">${FARBEN.map((f,i)=>`<button type="button" data-d="farbe" data-v="${f}" aria-label="Farbe ${i+1}" aria-pressed="${f===e.f}" style="--f:${f}"></button>`).join('')}</div></div><label class="schalter"><span>Fährt selbst<small>wird beim Bringen und Holen vorgeschlagen</small></span><input type="checkbox" name="fahr" ${e.fahr?'checked':''}></label>${id&&!TAFEL?'<button type="button" class="kn klein" data-d="google">Google Kalender verbinden</button>':''}`,
  `${id&&leute().length>1?'<button type="button" class="kn rot" data-d="weg">Entfernen</button>':''}<button class="kn haupt">Speichern</button>`,(a,f,b,d)=>{
    if(a==='google')return gForm(id);
    if(a==='farbe')$$('[data-w=f] button',f).forEach(x=>x.setAttribute('aria-pressed',x===b));
    if(a==='weg'){d.close();tu({c:'pers',id,set:{weg:1}});toast(e.n+' entfernt',()=>tu({c:'pers',id,set:{weg:null}}))}
    if(a==='ok'){const n=f.elements.n.value.trim();if(!n)return fehl(f,'Bitte trag einen Namen ein.');d.close();const set=setzen(id?e:null,{n,f:gewaehlt(f,'f')[0],fahr:f.elements.fahr.checked?1:''});if(!id)set.o=Math.max(0,...alleP().map(p=>p.o||0))+1;tu({c:'pers',id:id||neuId('p'),...(id?{}:{neu:1}),set})}});
}

/* ---------- Klicks ---------- */
/* ---------- Rechnungen lesen: Papier suchen, Text erkennen (PP-OCRv6, läuft im Gerät), Positionen heraussuchen ---------- */
function bonBild(src){
  const W0=src.width,H0=src.height,cv=(w,h)=>{const c=Object.assign(document.createElement('canvas'),{width:Math.max(1,w|0),height:Math.max(1,h|0)}),x=c.getContext('2d',{willReadFrequently:true});x.imageSmoothingQuality='high';return[c,x]};
  /* Papier suchen: helle Fläche im verkleinerten Bild */
  const k=240/Math.max(W0,H0),[a,ax]=cv(W0*k,H0*k);ax.drawImage(src,0,0,a.width,a.height);
  const d=ax.getImageData(0,0,a.width,a.height).data,g=new Float32Array(a.width*a.height);for(let i=0;i<g.length;i++)g[i]=.3*d[4*i]+.59*d[4*i+1]+.11*d[4*i+2];
  const hist=new Float64Array(256);for(const x of g)hist[x|0]++;
  let sum=0;hist.forEach((n,i)=>sum+=i*n);let wb=0,sb=0,best=0,t=0;for(let i=0;i<256;i++){wb+=hist[i];if(!wb||wb===g.length)continue;sb+=i*hist[i];const mb=sb/wb,mf=(sum-sb)/(g.length-wb),v=wb*(g.length-wb)*(mb-mf)**2;if(v>best){best=v;t=i}}
  const rand=(n,m,f)=>{let u=n,o=-1;for(let i=0;i<n;i++){let z=0;for(let j=0;j<m;j++)if(f(i,j)>t)z++;if(z>m*.1){u=Math.min(u,i);o=i}}return[u,o]};
  let[x0,x1]=rand(a.width,a.height,(i,j)=>g[j*a.width+i]),[y0,y1]=rand(a.height,a.width,(i,j)=>g[i*a.width+j]);
  if(x1-x0<a.width*.2||y1-y0<a.height*.15){x0=y0=0;x1=a.width-1;y1=a.height-1}
  const X=Math.max(0,(x0-2)/k),Y=Math.max(0,(y0-2)/k),B=Math.min(W0-X,(x1-x0+5)/k),H=Math.min(H0-Y,(y1-y0+5)/k);
  /* Groß zum Lesen, klein zum Finden der Textstücke */
  const s=Math.min(1,1500/B,5200/H),[b,bx]=cv(B*s,H*s);bx.drawImage(src,X,Y,B,H,0,0,b.width,b.height);
  const f=Math.min(1.5,BONFEIN/b.width,2400/b.height),w=Math.ceil(b.width*f/32)*32,h=Math.ceil(b.height*f/32)*32,[c,cx]=cv(w,h);cx.fillStyle='#888';cx.fillRect(0,0,w,h);cx.drawImage(b,0,0,b.width*f,b.height*f);
  const p=(c,x,w,h)=>({p:x.getImageData(0,0,w,h).data,w,h});
  return{gross:p(b,bx,b.width,b.height),klein:{...p(c,cx,w,h),f}};
}
let BONFEIN=736;
/* Schräg liegende, perspektivisch verzerrte Zettel: Aus der Neigung der langen Textstücke wird die Neigung an jeder Stelle geschätzt
   und jedes Stück entlang dieser Neigung auf die Höhe in der Bildmitte zurückgeführt. So kommen Name und Preis in dieselbe Zeile. */
function bonEben(E,breite){
  const L=E.filter(e=>e.b>e.h*4),mx=breite/2,M=[[1e-6,0,0],[0,1e-6,0],[0,0,1e-6]],R=[0,0,0];let my=0,n=0;for(const e of L){my+=e.y*e.b;n+=e.b}my=n?my/n:0;
  const q=e=>[1,(e.x-mx)/1e3,(e.y-my)/1e3],lg=()=>{const A=M.map((z,i)=>[...z,R[i]]);for(let i=0;i<3;i++){for(let j=0;j<3;j++)if(j!==i){const f=A[j][i]/A[i][i];for(let k=i;k<4;k++)A[j][k]-=f*A[i][k]}}return A.map((z,i)=>z[3]/z[i])};
  const med=L.map(e=>e.t).sort((a,b)=>a-b)[L.length>>1]||0;
  for(const e of L){if(Math.abs(e.t-med)>.12)continue;const v=q(e),w=(e.b/1e3)**2;for(let i=0;i<3;i++){R[i]+=w*v[i]*Math.tan(e.t);for(let j=0;j<3;j++)M[i][j]+=w*v[i]*v[j]}}
  for(let i=1;i<3;i++)M[i][i]+=.004*M[0][0];
  const[a,b,c]=L.length>3?lg():[Math.tan(med),0,0];
  return E.map(e=>{let x=e.x,y=e.y;const s=(mx-x)/12;for(let i=0;i<12;i++){y+=s*(a+b*(x+s/2-mx)/1e3+c*(y-my)/1e3);x+=s}return{text:e.text,xm:e.x-mx,m0:y,bbox:{x0:e.x-e.b/2+e.h*.25,x1:e.x+e.b/2-e.h*.25,y0:y-e.h*.36,y1:y+e.h*.36}}});
}
/* Erkannte Stücke nach ihrer Höhe im Bild zu Zeilen ordnen, damit Name und Preis zusammenbleiben */
function bonZeilen(W,neig=0){
  if(!W.length)return[];
  const hs=W.map(w=>w.bbox.y1-w.bbox.y0).sort((a,b)=>a-b),h=hs[hs.length>>1],Z=[];
  for(const w of [...W].sort((a,b)=>a.bbox.x0-b.bbox.x0)){
    const m=w.m0-neig*w.xm;let b=null,bd=h*.7;
    for(const z of Z){const l=z[z.length-1],d=Math.abs(l.m-m);if(l.bbox.x1<=w.bbox.x0+h*.6&&d<bd){bd=d;b=z}}
    (b||(Z.push([]),Z.at(-1))).push({...w,m});
  }
  Z.sort((a,b)=>a[0].m-b[0].m);
  /* Gewelltes Papier: ein Preis ohne Namen gehört zur Zeile knapp darüber oder darunter, der ein Preis fehlt */
  const np=z=>z.every(w=>/^[-–—\dOolI|.,€A-E*]+$/.test(w.text))&&/\d[.,]\s?\d\d/.test(z.map(w=>w.text).join(' ')),op=z=>!/\d[.,]\d\d\s*\S{0,2}$/.test(z.map(w=>w.text).join(' '))&&z.some(w=>/[a-zäöü]{3}/i.test(w.text));
  for(let i=0;i<Z.length;i++)if(np(Z[i])){const c=[Z[i-1],Z[i+1]].filter(z=>z&&op(z)&&z.at(-1).bbox.x1<=Z[i][0].bbox.x0).map(z=>[Math.abs(z.at(-1).m-Z[i][0].m),z]).sort((a,b)=>a[0]-b[0])[0];if(c&&c[0]<h*1.5){c[1].push(...Z[i]);Z.splice(i--,1)}}
  return Z.map(z=>{let t='';z.forEach((w,i)=>{t+=(i?' '.repeat(Math.max(1,Math.min(6,Math.round((w.bbox.x0-z[i-1].bbox.x1)/h)))):'')+w.text});return t});
}
const BONLAEDEN=[[/billa\s*plus/,'Billa Plus','lebensmittel'],[/b\s?i\s?l\s?l\s?a\b/,'Billa','lebensmittel'],[/h\s?o\s?f\s?e\s?r\b(?!\w)/,'Hofer','lebensmittel'],[/\blidl\b/,'Lidl','lebensmittel'],[/interspar/,'Interspar','lebensmittel'],[/eurospar/,'Eurospar','lebensmittel'],[/\bspar\b/,'Spar','lebensmittel'],[/penny/,'Penny','lebensmittel'],[/mpreis/,'MPreis','lebensmittel'],[/unimarkt/,'Unimarkt','lebensmittel'],[/denn.?s\b/,'denns','lebensmittel'],[/\bdm\b.{0,4}(drogerie|markt)|\bdm-?drogerie/,'dm','drogerie'],[/\bbipa\b/,'Bipa','drogerie'],[/apotheke/,'Apotheke','gesundheit'],[/\bomv\b/,'OMV','auto'],[/\bshell\b/,'Shell','auto'],[/\bjet\b.{0,12}(tank|austria)/,'JET','auto'],[/\beni\b/,'Eni','auto'],[/turm[oö]l/,'Turmöl','auto'],[/\bobi\b/,'OBI','wohnen'],[/bauhaus/,'Bauhaus','wohnen'],[/hornbach/,'Hornbach','wohnen'],[/\bikea\b/,'IKEA','wohnen'],[/fressnapf/,'Fressnapf','tier'],[/müller.{0,12}(drogerie|handel|gmbh)/,'Müller','drogerie'],[/\baction\b/,'Action','wohnen']];
const bonZahl=t=>{const m=t.replace(/[–—−]/g,'-').replace(/\s/g,'').replace(/[Oo]/g,'0').replace(/[lI|]/g,'1').replace(/S/g,'5').replace(/B/g,'8').match(/^(-?)(\d{1,4})[.,](\d\d)(-?)$/);return m?(m[1]||m[4]?-1:1)*Math.round(+m[2]*100+ +m[3])/100:NaN};
const BP='[-–—−]?\\s?[\\dOolI|]{1,4}\\s?[.,]\\s?[\\dOolISB|]{2}',rund=n=>Math.round(n*100)/100;
function bonLesen(Z){
  const alles=Z.join('\n').toLowerCase(),L=BONLAEDEN.find(([r])=>r.test(alles)),r={laden:L?.[1]||'',kat:L?.[2]||'',d:'',s:0,pos:[]},ohne=[];let treffer=0,fehlt=0;
  /* Datum: das jüngste, das nicht in der Zukunft liegt */
  for(const m of alles.matchAll(/(?<![\d.,])(\d{1,2})\s?[.,]\s?(\d{1,2})\s?[.,]\s?((?:20)?\d\d)(?!\d|[.,]\d)/g)){const j=m[3].length===2?'20'+m[3]:m[3],d=j+'-'+zz(m[2])+'-'+zz(m[1]);if(+m[2]<13&&+m[2]&&+m[1]&&+m[1]<32&&d<=plus(heute(),1)&&d>plus(heute(),-800)&&d>r.d)r.d=d}
  if(r.d>heute())r.d=heute();
  const SU=/\b(?:s\s?u\s?m\s?m\s?e|gesamt(?:summe|betrag)?|zu\s?zahlen|total|zahlbetrag|rechnungsbetrag|endbetrag|betrag)\b/i,NEIN=/zwischen|mwst|netto|brutto|ust|steuer|punkte|erspar|gespart|rabatt/i,ZAHL=/\b(?:bar|gegeben|bankomat|maestro|master\s?card|visa|debit|karte|kartenzahlung|rückgeld|retour|wechselgeld)\b/i;
  const pe=new RegExp('^(.*?)('+BP+')\\s*[-–]?\\s*(?:€|eur)?\\s*[.\'’]?\\s*([A-Z0-9*]{1,2})?[\\s.,|\'’:_-]*$','i'),mx=/^\W*(\d{1,3})\s*(?:stk\.?|st\.?)?\s*[x×*]\s*([\dOolI]{1,4}\s?[.,]\s?[\dOolISB]{2})\b/i,kg=/(\d{1,3}\s?[.,]\s?\d{2,3})\s?kg\s*[x×*]?\s*(\d{1,3}\s?[.,]\s?\d{2})/i;
  let start=0,offen='',vor=null,ende=false;const AB=/rabatt|gutschein|nachlass|ersparnis|coupo|bonus|preisvorteil|^-\s?\d+\s?%/i;
  const nach=(n,p,x)=>{const o={t:n,p,...x};r.pos.push(o);return o};
  const name=t=>t.replace(/ı/g,'i').trim().replace(/^(?:eur|€)\s+(?=\S)/i,'').replace(/\s+eur$/i,'').replace(/^[\s\W_]+(?=[\wäöüÄÖÜ])/,m=>/\d%/.test(t.slice(0,6))&&m.includes('-')?'-':'').replace(/\s+[A-E*]$/,'').replace(/[\s.:;,|_~*=-]+$/,'').replace(/\s+/g,' ').replace(/(?<=[a-zäöüß])1(?=[a-zäöüß])/g,'l').replace(/(?<=[a-zäöüß])0(?=[a-zäöüß])/g,'o').replace(/(\s(?:[1-6]|10|20|30|40|0[.,]\d{1,2}|1[.,]5))[1I|]$/,'$1l').trim();
  const betraege=[],ziffer=(a,b)=>{a=a.toFixed(2);b=b.toFixed(2);return a.length===b.length&&[...a].filter((c,i)=>c!==b[i]).length===1};
  for(const zeile of Z){
    const t=zeile.replace(/\s+$/,'');if(!t.trim())continue;const m=t.match(pe),p=m?bonZahl(m[2]):NaN;
    if(SU.test(t)&&!NEIN.test(t)){if(!isNaN(p)&&p>0){betraege.push([0,p]);treffer+=2}else fehlt++;if(r.pos.length)ende=true;continue}
    if(ZAHL.test(t)&&!/karten?(?:spiel|etui)/i.test(t)){if(!isNaN(p)&&p>0&&!/rück|retour|wechsel|gegeben|\bbar\b/i.test(t))betraege.push([1,p]);if(r.pos.length)ende=true;continue}
    if(/^\W*(?:eur|€)\W*$/i.test(m?.[1]||'-')&&p>0){betraege.push([2,p]);continue}
    if(ende)continue;
    if(/^\W*art\.?\s?\/\s?ean|^\W*(?:ean|art\.?[- ]?nr)\b|^\W*\d{8,14}\W*$/i.test(t)){offen='';if(!isNaN(p)&&/\s{2,}\S*\s?\d\d(?:\s?\S)?$/.test(t))fehlt++;continue}
    if(/^\W*(?:eur|€|rechnung|kassa?bon|beleg)\W*$/i.test(t)||/mwst|ust|uid|atu\d|tel\b|fax|filiale|www\.|\.at\b|uhr|kassa|bon[- ]?nr|zwischensumme/i.test(t)){offen='';continue}
    const k=t.match(kg);
    if(k){const q=+k[1].replace(/\s/g,'').replace(',','.'),e=bonZahl(k[2]),z=rund(q*e);
      if(vor&&(Math.abs(vor.p-z)<.03||ziffer(vor.p,z))){if(Math.abs(vor.p-z)>=.03)vor.p=z;vor.kg=q;treffer+=2}
      else if(offen){vor=nach(name(offen),!isNaN(p)&&Math.abs(p-z)<.03?p:z,{kg:q});offen=''}
      else vor=null;continue}
    const x=t.match(mx);
    if(x){const n=+x[1],e=bonZahl(x[2]),z=rund(n*e);
      if(vor&&Math.abs(vor.p-z)<.015&&n>1){vor.m=n;treffer+=2}else if(offen){vor=nach(name(offen),z,n>1?{m:n}:{});offen=''}else start=[n,e,z];continue}
    if(/^\W*[x×*]\s*\d/i.test(t))continue;
    if(isNaN(p)){if(/[a-zäöü]{3}/i.test(t)){offen=t;ohne.push([r.pos.length,name(t)])}continue}
    let n=name(m[1]),y={};
    const im=m[1].match(new RegExp('('+BP+')\\s*[x×]\\s*(\\d{1,2})\\s*$','i'));if(im&&Math.abs(bonZahl(im[1])*im[2]-p)<.015){n=name(m[1].slice(0,im.index));y.m=+im[2]}
    if(!/[a-zäöü]{2}/i.test(n)){if(offen)n=name(offen)+(n&&/%/.test(n)?' '+n:'');else if(vor&&p<0)n='Rabatt';else{fehlt++;continue}}
    if(start&&Math.abs(start[2]-p)<.015){if(start[0]>1)y.m=start[0];treffer+=2}start=0;offen='';
    vor=nach(n.slice(0,80),AB.test(n)?-Math.abs(p):p,y);
  }
  const A=betraege.map(x=>x[1]),zs0=rund(r.pos.reduce((a,x)=>a+x.p,0)),S0=A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>x[0]!==1)||[])[1],lu=ohne.filter(x=>x[0]>0&&x[0]<=r.pos.length&&!r.pos.some(y=>y.t===x[1]));
  /* Genau ein Name ohne Preis: Der Preis ergibt sich aus der Summe */
  if(S0&&lu.length===1&&Math.abs(rund(S0-zs0))>.005&&rund(S0-zs0)<200&&(S0<zs0)===AB.test(lu[0][1]))r.pos.splice(lu[0][0],0,{t:lu[0][1].slice(0,80),p:rund(S0-zs0),neu:1});
  /* Ein übersehenes oder falsch gelesenes Minus fällt an der Summe auf */
  else if(S0&&Math.abs(S0-zs0)>.005){const f=r.pos.filter(x=>Math.abs(zs0-2*x.p-S0)<.005);if(f.length===1)f[0].p=rund(-f[0].p)}
  const zs=rund(r.pos.reduce((a,x)=>a+x.p,0));
  r.s=A.find(a=>Math.abs(a-zs)<.005)||A.find((a,i)=>A.indexOf(a)!==i)||(betraege.find(x=>!x[0])||betraege[0]||[])[1]||0;r.passt=r.pos.length>0&&A.length>0&&Math.abs(r.s-zs)<.005;r.diff=r.s?rund(r.s-zs):0;if(!r.s)r.ohne=1;r.g=(r.passt?6:0)+treffer*2+(r.s?2:0)+r.pos.length-ohne.length-fehlt*3-Math.min(6,Math.abs(r.diff));
  return r;
}
let bonW=null,bonNr=0;const bonOffen={};
function bonWerk(melde){
  return bonW??=(async()=>{
    if(!window.DecompressionStream||!window.Worker)throw new Error('Dieser Browser ist zu alt für die Texterkennung. Bitte aktualisieren.');
    await api('lesen',{},170);
    const w=new Worker(location.pathname+'?lesen=arbeiter.js&v='+V);
    w.onmessage=({data:x})=>{if(x.laden!=null)return bonLaden?.(x.laden);const o=bonOffen[x.nr];if(!o)return;if(x.wie!=null)return o.wie?.(x.wie);delete bonOffen[x.nr];x.fehler?o.f(new Error(x.fehler)):o.g(x.erg||[])};
    const aus=()=>{for(const k in bonOffen){bonOffen[k].f(new Error('aus'));delete bonOffen[k]}w.terminate();bonW=null};w.onerror=aus;w.aus=aus;
    await bonFrag(w,{});return w;
  })().catch(e=>{bonW?.then?.(w=>w.terminate(),()=>{});bonW=null;throw /^(Dieser|Die |Der |Auf |Bitte)/.test(e?.message||'')?e:new Error('Die Texterkennung konnte nicht gestartet werden. Bitte noch einmal probieren.')});
}
let bonLaden=null;
const bonFrag=(w,x,wie)=>new Promise((g,f)=>{const nr=++bonNr;bonOffen[nr]={g,f,wie};w.postMessage({nr,...x},x.gross?[x.gross.p.buffer,x.klein.p.buffer]:[])});
const BONNEIG=[0,.006,-.006,.012,-.012,.02,-.02,.03,-.03];
/* Mehrere Fotos eines langen Zettels: Was unten auf dem einen und oben auf dem nächsten steht, zählt nur einmal */
const bonGleich=(a,b)=>{const n=t=>t.toLowerCase().replace(/[^a-zäöü0-9]/g,'').slice(0,40);a=n(a);b=n(b);if(a.length<3||b.length<3)return a===b?.5:0;let v=Array.from({length:b.length+1},(_,i)=>i);for(let i=1;i<=a.length;i++){const w=[i];for(let j=1;j<=b.length;j++)w[j]=Math.min(v[j]+1,w[j-1]+1,v[j-1]+(a[i-1]!==b[j-1]));v=w}return 1-v[b.length]/Math.max(a.length,b.length)>.7?1:0};
function bonNaht(A,B){let b=0,o=0;for(let k=2;k<=Math.min(A.length,B.length,60);k++){let g=0;for(let i=0;i<k;i++)g+=bonGleich(A[A.length-k+i],B[i]);if(g>=2&&g/k>=.55&&g/k*Math.sqrt(k)>b){b=g/k*Math.sqrt(k);o=k}}return[...A.slice(0,A.length-(o>>1)),...B.slice(o-(o>>1))]}
function bonBestes(WL){let b=null;for(const n of BONNEIG){const Z=WL.map(w=>bonZeilen(w,n)).reduce(bonNaht),r=bonLesen(Z);r.zeilen=Z;if(!b||r.g>b.g+.5)b=r}return b}
async function bonErkennen(bilder,melde,laden){
  bonLaden=laden;const w=await bonWerk(),n=bilder.length,Z=[];
  for(const[i,b]of bilder.entries()){const c=bonBild(b),br=c.gross.w;melde?.(i/n);let E;try{E=await bonFrag(w,c,x=>melde?.((i+x)/n))}catch(e){w.aus();throw new Error('Das Foto konnte nicht gelesen werden. Bitte noch einmal probieren.')}Z.push(bonEben(E,br))}
  return bonBestes(Z);
}
/* ---------- Ausgaben: Einkäufe mit Zahler, Statistik je Monat, Preise aus Rechnungen ---------- */
const AKAT=[['lebensmittel','Lebensmittel'],['drogerie','Drogerie und Haushalt'],['essen','Essen gehen'],['auto','Auto und Tanken'],['wohnen','Wohnen und Garten'],['kinder','Kinder'],['freizeit','Freizeit'],['gesundheit','Gesundheit'],['kleidung','Kleidung'],['tier','Haustier'],['sonst','Sonstiges']],akat=k=>AKAT.find(x=>x[0]===k)?.[1]||'Sonstiges';
let aMon=heute().slice(0,7)+'-01',aWer='';
const monPlus=(s,n)=>{const d=dt(s);d.setUTCMonth(d.getUTCMonth()+n);return iso(d)};
const geld=n=>(n<0?'−':'')+Math.abs(n).toFixed(2).replace('.',',').replace(/\B(?=(\d{3})+(?!\d))/g,'.')+' €',geldK=n=>n>=1000?Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g,'.'):String(Math.round(n));
/* Wörter vergleichbar machen, gleiche Dinge unter einem Namen */
const pnorm=t=>t.toLowerCase().replace(/ä/g,'ae').replace(/ö/g,'oe').replace(/ü/g,'ue').replace(/ß/g,'ss').normalize('NFD').replace(/[^a-z0-9]+/g,' ').replace(/toiletten ?papier|wc papier/g,'klopapier').replace(/tomaten?\b/g,'paradeiser').replace(/kartoffeln?/g,'erdaepfel').replace(/\bsahne/g,'obers').replace(/jogurt/g,'joghurt').replace(/\baepfel/g,'apfel').replace(/zahncreme/g,'zahnpasta').replace(/haushaltsrolle/g,'kuechenrolle').trim();
const pstamm=w=>w.length>4?w.replace(/(?:en|n|e)$/,''):w,FUELL=/^(?:bio|frische?[rs]?|und|mit|fuer|vom|von|der|die|das|\d+\w{0,3})$/;
function bonPasst(it,abt,po){
  const q=pnorm(it).split(' ').filter(w=>w.length>1&&!FUELL.test(w)).map(pstamm),W=pnorm(po).split(' ').map(pstamm);if(!q.length)return false;
  if(!q.every(s=>W.some(w=>w===s||s.length>3&&w.endsWith(s)||w.length>4&&s.startsWith(w))))return false;
  const a=abtVon(po);return!abt||abt==='Sonstiges'||a==='Sonstiges'||a===abt;
}
const bonMasse=t=>{const m=t.match(/(\d+(?:[.,]\d+)?)\s?(kg|dag|dkg|g|ml|cl|l)\b/i);if(!m)return{};const n=+m[1].replace(',','.'),[e,f]={kg:['g',1000],dag:['g',10],dkg:['g',10],g:['g',1],ml:['ml',1],cl:['ml',10],l:['ml',1000]}[m[2].toLowerCase()];return n>0?{e,q:n*f}:{}};
/* Alle bezahlten Artikel, die neuesten zuerst */
const bonAlle=()=>memo.bon??=Object.values(D.ausg).filter(a=>a.l&&a.pos&&a.d>plus(heute(),-365)).sort((a,b)=>a.d<b.d?1:-1).flatMap(a=>Object.values(a.pos).filter(x=>x?.p>0&&x.t&&x.z!=='-').map(x=>({k:pk(a.l),n:a.l,d:a.d,t:x.t,z:x.z,...(x.kg?{p:rund(x.p/x.kg),e:'g',q:1000}:{p:rund(x.p/(x.m||1)),...bonMasse(x.t)})})));
const bonPreise=(e,id)=>{const M=memo.bonp??={};if(M[id])return M[id];const r={},n=e.t.toLowerCase();for(const x of bonAlle())if(!r[x.k]&&(x.z?x.z===n:bonPasst(e.t,e.abt,x.t)))r[x.k]=x;return M[id]=r};
/* Zu welchem Artikel gehört eine Zeile der Rechnung: wie beim letzten Mal, sonst nach dem Namen */
function bonZu(t){
  const n=pnorm(t),f=Object.values(D.ausg).sort((a,b)=>a.d<b.d?1:-1).flatMap(a=>Object.values(a.pos||{})).find(x=>x?.z&&pnorm(x.t||'')===n);if(f)return f.z;
  return Object.values(D.eink).filter(e=>bonPasst(e.t,e.abt,t)).sort((a,b)=>b.t.length-a.t.length||(b.offen||0)-(a.offen||0))[0]?.t.toLowerCase()||'';
}
function ausgAnsicht(){
  const alle=Object.entries(D.ausg).filter(([,a])=>a.d&&isFinite(a.s)),zahler=[...leute().map(p=>p.id),''].filter(x=>alle.some(([,a])=>(a.w&&D.pers[a.w]?a.w:'')===x)),von=a=>a.w&&D.pers[a.w]?a.w:'';
  if(aWer&&!zahler.includes(aWer))aWer='';
  const F=alle.filter(([,a])=>!aWer||von(a)===aWer),je={};for(const[,a]of F)je[a.d.slice(0,7)]=rund((je[a.d.slice(0,7)]||0)+a.s);
  const m=aMon.slice(0,7),M=F.filter(([,a])=>a.d.slice(0,7)===m).sort((a,b)=>a[1].d<b[1].d?1:a[1].d>b[1].d?-1:(b[1].am||'')<(a[1].am||'')?-1:1),ges=je[m]||0,vm=monPlus(aMon,-1),vor=je[vm.slice(0,7)]||0;
  const gruppe=(f,name)=>{const z={};for(const[,a]of M){const k=f(a);z[k]=rund((z[k]||0)+a.s)}return Object.entries(z).sort((a,b)=>b[1]-a[1]).map(([k,v])=>[name(k),v])};
  const balken=(t,L,rest=7)=>{if(!L.length)return'';if(L.length>rest+1)L=[...L.slice(0,rest),['Übrige',rund(L.slice(rest).reduce((a,x)=>a+x[1],0))]];const mx=Math.max(...L.map(x=>x[1]),.01);return`<section class="stat"><h3>${t}</h3><dl>${L.map(([n,v])=>`<div><dt>${esc(n)}</dt><dd><b>${geld(v)}</b><small>${ges>0?Math.round(v/ges*100)+' %':''}</small></dd><i style="width:${Math.max(0,v/mx*100).toFixed(1)}%"></i></div>`).join('')}</dl></section>`};
  const MO=Array.from({length:12},(_,i)=>monPlus(heute().slice(0,7)+'-01',i-11)),mx=Math.max(...MO.map(x=>je[x.slice(0,7)]||0),1);
  return`<div class="knr" style="margin-bottom:14px"><button class="kn haupt" data-a="bonScan">${ic('bon')}Rechnung scannen</button><button class="kn" data-a="ausgNeu">Eintragen</button></div>
  ${!alle.length?'<div class="liste schmal"><div class="leer">Noch keine Ausgaben. Fotografiere eine Rechnung, dann stehen Summe, Geschäft und Artikel gleich da.</div></div>':`${zahler.length>1?`<div class="filter" role="group" aria-label="Wer gezahlt hat">${['*',...zahler].map(x=>x==='*'?`<button data-a="ausgWer" data-v="" aria-pressed="${!aWer}" style="--k:var(--tinte);--b:var(--druck)"><i></i>Alle</button>`:x?`<button data-a="ausgWer" data-v="${x}" aria-pressed="${aWer===x}" style="--k:${stark(pfarbe(x))};--b:${blass(pfarbe(x))}"><i></i>${esc(pname(x))}</button>`:'').join('')}</div>`:''}
  <div class="akopf"><button class="rund" data-a="ausgMon" data-n="-1" aria-label="Monat davor">${ic('rueck')}</button><div><h2>${MON[mnr(aMon)]} ${aMon.slice(0,4)}</h2><p class="asum">${geld(ges)}</p><p class="leise">${MON[mnr(vm)]}: ${geld(vor)}</p></div><button class="rund" data-a="ausgMon" data-n="1" aria-label="Monat danach" ${m>=heute().slice(0,7)?'disabled':''}>${ic('vor')}</button></div>
  <div class="amon" role="group" aria-label="Ausgaben der letzten zwölf Monate">${MO.map(x=>{const v=je[x.slice(0,7)]||0;return`<button data-a="ausgMon" data-s="${x}" aria-pressed="${x===aMon}" aria-label="${MON[mnr(x)]} ${x.slice(0,4)}: ${geld(v)}" title="${MON[mnr(x)]} ${x.slice(0,4)}: ${geld(v)}"><span><em>${v>0?geldK(v):''}</em><i style="height:${Math.max(v>0?2:0,v/mx*100).toFixed(1)}%"></i></span><small>${MON[mnr(x)].slice(0,3)}</small></button>`}).join('')}</div>
  ${M.length?`<div class="stats">${aWer?'':balken('Wer hat gezahlt',gruppe(von,k=>k?pname(k):'Nicht angegeben'))}${balken('Wofür',gruppe(a=>a.k||'sonst',akat))}${balken('Wo',gruppe(a=>a.l||'',k=>k||'Ohne Geschäft'))}</div>
  <h3 style="margin-bottom:8px">Einkäufe</h3><div class="liste">${M.map(([id,a])=>`<button class="zeile" data-a="ausg" data-id="${id}"><span class="txt">${esc(a.l||akat(a.k))}<br><small>${kurzD(a.d)}${von(a)?', '+esc(pname(a.w)):''}${a.n?', '+esc(a.n):''}</small></span><b class="betrag">${geld(a.s)}</b>${ic('vor')}</button>`).join('')}</div>`:`<div class="liste schmal"><div class="leer">In diesem Monat ist ${aWer?'von '+esc(pname(aWer))+' ':''}nichts eingetragen.</div></div>`}`}`;
}
function bonScan(){
  let aus=false;
  const d=fenster('Rechnung scannen',`<p class="leise" style="margin-bottom:14px">Der ganze Zettel soll auf dem Foto sein, auch Summe und Datum. Ist er lang, mach mehrere Fotos von oben nach unten und wähl sie zusammen aus.</p><div class="bonk"><label class="kn haupt">${ic('bon')}Foto machen<input type="file" accept="image/*" capture="environment" hidden></label><label class="kn">Fotos auswählen<input type="file" accept="image/*" multiple hidden></label></div><div id="bonst" role="status" hidden><p></p><progress max="1" value="0"></progress></div><p class="leise" style="margin-top:14px;font-size:14.5px">Das Foto wird auf deinem Gerät gelesen und danach nicht gespeichert.</p>`,'');
  d.addEventListener('close',()=>{aus=true},{once:true});
  for(const i of $$('input[type=file]',d))i.onchange=async()=>{
    const L=[...i.files].sort((a,b)=>a.lastModified-b.lastModified||a.name.localeCompare(b.name)).slice(0,6);if(!L.length)return;
    const st=$('#bonst',d),p=$('p',st),b=$('progress',st);$('.bonk',d).hidden=true;st.hidden=false;p.textContent='Die Texterkennung wird geladen. Beim ersten Mal sind das rund 13 MB.';b.removeAttribute('value');
    try{
      const B=[];for(const f of L)B.push(await createImageBitmap(f,{imageOrientation:'from-image'}).catch(()=>{throw new Error('Dieses Bild lässt sich nicht öffnen. Bitte ein Foto als JPG oder PNG nehmen.')}));
      const r=await bonErkennen(B,x=>{p.textContent='Die Rechnung wird gelesen …';b.value=x},x=>{b.value=x});B.forEach(x=>x.close?.());if(aus)return;
      if(!r.pos.length&&!r.s)throw new Error('Auf dem Foto war keine Rechnung zu erkennen. Mit mehr Licht und etwas näher geht es meistens.');
      d.close();ausgForm(null,r);
    }catch(x){if(aus)return;st.hidden=true;$('.bonk',d).hidden=false;i.value='';toast(x.message)}
  };
}
function ausgForm(id,r){
  const e=id?D.ausg[id]:{d:r?.d||heute(),l:r?.laden||'',s:r?.s||'',k:r?.kat||(r?.laden?'sonst':'lebensmittel'),w:LS.g('zahler')||'',pos:r?.pos.map(x=>x.p<0?x:{...x,z:bonZu(x.t)})};if(!e)return;
  const P=Object.values(e.pos||{}).filter(Boolean),A=Object.values(D.eink).map(x=>x.t).sort((a,b)=>a.localeCompare(b,'de')),eur=n=>n===''||n==null?'':String((+n).toFixed(2)).replace('.',',');
  const zeile=x=>{const z=x.z&&x.z!=='-'?x.z:'',da=!z||A.some(a=>a.toLowerCase()===z);return`<div class="pos${x.neu?' neu':''}${x.p<0?' ab':''}" data-m="${x.m||''}" data-kg="${x.kg||''}" data-z0="${esc(x.z||'')}"><input class="feld" data-t maxlength="80" autocomplete="off" aria-label="Was" value="${esc(x.t||'')}"><input class="feld" data-b inputmode="decimal" autocomplete="off" maxlength="9" aria-label="Preis" value="${eur(x.p)}"><button type="button" class="rund" data-d="posweg" aria-label="Zeile entfernen">${ic('zu')}</button><label><small>${x.kg?String(x.kg).replace('.',',')+' kg, ':x.m>1?x.m+' Stück, ':''}Preis merken für</small><select data-z><option value="">keinen Artikel</option>${da?'':`<option value="${esc(z)}" selected>${esc(z[0].toUpperCase()+z.slice(1))}</option>`}${A.map(a=>`<option value="${esc(a.toLowerCase())}" ${a.toLowerCase()===z?'selected':''}>${esc(a)}</option>`).join('')}</select></label></div>`};
  const d=fenster(id?'Ausgabe':r?'Rechnung prüfen':'Ausgabe eintragen',`<div class="zwei"><label class="f"><span>Geschäft</span><input class="feld" name="l" maxlength="40" autocomplete="off" list="aladen" value="${esc(e.l||'')}"><datalist id="aladen">${[...new Set([...Object.values(D.ausg).map(a=>a.l),...LAEDEN])].filter(Boolean).map(x=>`<option value="${esc(x)}">`).join('')}</datalist></label><label class="f"><span>Summe</span><input class="feld" name="s" inputmode="decimal" autocomplete="off" maxlength="10" placeholder="€" value="${eur(e.s)}"></label></div>
  <div class="f"><span>Wer hat gezahlt</span><div class="wahl" data-w="wer">${leute().map(p=>`<button type="button" data-d="wer" data-v="${p.id}" aria-pressed="${e.w===p.id}" style="--f:${esc(p.f)}">${esc(p.n)}</button>`).join('')}</div></div>
  <div class="zwei"><label class="f"><span>Datum</span><input${r&&!r.d?' aria-describedby="bondt"':''} class="feld" type="date" name="d" max="${heute()}" value="${e.d}">${r&&!r.d?'<small id="bondt">Auf dem Foto war keines zu sehen. Stimmt heute?</small>':''}</label><label class="f"><span>Wofür</span><select class="feld" name="k">${opt(AKAT,e.k||'sonst')}</select></label></div>
  <label class="f"><span>Notiz</span><input class="feld" name="n" maxlength="120" autocomplete="off" value="${esc(e.n||'')}"></label>
  <details class="f"${r||P.length?' open':''}><summary>Artikel auf der Rechnung</summary><p id="bonpr" role="status"></p><div id="posl">${P.map(zeile).join('')}</div><button type="button" class="kn klein" data-d="posneu">Zeile hinzufügen</button></details><label class="schalter" id="abh" hidden><span></span><input type="checkbox" name="ab" checked></label>`,`${id?'<button type="button" class="kn rot" data-d="weg">Löschen</button>':''}<button class="kn haupt">Speichern</button>`,async(a,f,b,d)=>{
    if(a==='wer')$$('[data-d=wer]',f).forEach(x=>x.setAttribute('aria-pressed',x===b&&x.getAttribute('aria-pressed')!=='true'));
    if(a==='posweg'){b.closest('.pos').remove();pruef()}
    if(a==='posneu'){$('#posl',f).insertAdjacentHTML('beforeend',zeile({}));$('#posl .pos:last-child [data-t]',f).focus()}
    if(a==='weg'){d.close();loeschen('ausg',id,'Ausgabe gelöscht')}
    if(a==='ok'){
      const s=zahlE(f.elements.s.value),L=lies();
      if(isNaN(s)||!s){f.elements.s.setCustomValidity('Bitte die Summe eintragen, zum Beispiel 23,40.');return f.elements.s.reportValidity()}
      const x=$$('.pos [data-b]',f).find(i=>i.value.trim()&&isNaN(zahlE(i.value)));if(x){x.setCustomValidity('Bitte einen Preis wie 2,99 eintragen.');return x.reportValidity()}
      if(!f.elements.d.value){f.elements.d.setCustomValidity('Bitte ein Datum wählen.');return f.elements.d.reportValidity()}
      const neu={d:f.elements.d.value,l:f.elements.l.value.trim(),s,k:f.elements.k.value,w:gewaehlt(f,'wer')[0]||'',n:f.elements.n.value.trim(),pos:L.length?L:''};
      if(!id&&Object.values(D.ausg).some(y=>y.d===neu.d&&y.s===neu.s&&(y.l||'')===neu.l)&&!await frage('Schon eingetragen?',`${neu.l||'Diese Ausgabe'} am ${kurzD(neu.d)} über ${geld(s)} gibt es schon.`,'Trotzdem speichern'))return;
      const ab=!$('#abh',f).hidden&&f.elements.ab.checked?offene(L):[];LS.s('zahler',neu.w);d.close();
      const i=id||neuId('a');aMon=neu.d.slice(0,7)+'-01';if(aWer&&aWer!==neu.w)aWer='';
      tu([{c:'ausg',id:i,...(id?{}:{neu:1}),set:id?setzen(e,neu):{...Object.fromEntries(Object.entries(neu).filter(([,v])=>v!=='')),am:new Date().toISOString()}},...ab.map(([q])=>({c:'eink',id:q,set:{offen:null,menge:null,am:new Date().toISOString()}}))]);
      toast(geld(s)+' gespeichert'+(ab.length?`, ${ab.length} ${ab.length===1?'Artikel':'Artikel'} abgehakt`:''));
    }
  }),f=$('form',d),zahlE=t=>{t=t.replace(/€|eur|\s/gi,'').replace(/[−–]/g,'-').replace(/\.(?=\d{3}(?:\D|$))/g,'');return/^-?\d{1,6}(?:[.,]\d{1,2})?$/.test(t)?+t.replace(',','.'):NaN},
  lies=()=>$$('.pos',f).map(z=>({t:$('[data-t]',z).value.trim(),p:zahlE($('[data-b]',z).value),z:$('[data-z]',z).value||(z.dataset.z0?'-':''),m:+z.dataset.m||0,kg:+z.dataset.kg||0})).filter(x=>x.t&&!isNaN(x.p)).map(x=>{if(!x.m)delete x.m;if(!x.kg)delete x.kg;if(!x.z)delete x.z;if(x.p<0)x.z='-';return x}),
  offene=L=>Object.entries(D.eink).filter(([,y])=>y.offen&&L.some(x=>x.z===y.t.toLowerCase())),
  pruef=()=>{
    const L=lies(),s=zahlE(f.elements.s.value),z=rund(L.reduce((a,x)=>a+x.p,0)),p=$('#bonpr',f),n=rund(s-z),o=id?[]:offene(L);
    p.className=!L.length?'':isNaN(s)?r?'falsch':'':n?'falsch':'gut';p.textContent=!L.length?'':isNaN(s)?r?`Die Summe war nicht lesbar. Die Artikel ergeben ${geld(z)}. Bitte vergleich das mit dem Zettel und trag die Summe oben ein.`:'':n?`Die Artikel ergeben ${geld(z)}. Auf die Summe ${n>0?'fehlen':'sind es um'} ${geld(Math.abs(n))}${n>0?'':' zu viel'}.`:'Die Artikel ergeben genau die Summe.';
    $$('.pos',f).forEach(y=>y.classList.toggle('ab',zahlE($('[data-b]',y).value)<0));$('#abh',f).hidden=!o.length;$('#abh span',f).textContent=o.length===1?o[0][1].t+' von der Einkaufsliste abhaken':o.length+' Artikel von der Einkaufsliste abhaken';
  };
  f.addEventListener('input',x=>{x.target.setCustomValidity?.('');pruef()});f.addEventListener('change',pruef);pruef();
}
/* ---------- Tage bis: Geburtstage, Feste, Ferien und eigene Countdowns auf einen Blick ---------- */
const montagNach=s=>plus(s,(8-wtag(s))%7);
/* Ferien in Wien und Niederösterreich nach den festen Regeln, für Jahre, zu denen noch nichts im Kalender steht */
function ferienRegel(j){
  const o=Object.entries(feiertage(j)).find(x=>x[1]==='Ostermontag')[0],sep=montagNach(j+'-09-01'),sa=plus(j+'-06-28',(6-wtag(j+'-06-28')+7)%7);
  return[['Semesterferien',montagNach(j+'-02-01'),plus(montagNach(j+'-02-01'),5)],['Osterferien',plus(o,-9),o],['Pfingstferien',plus(o,47),plus(o,49)],['Sommerferien',sa,plus(sep,-1)],['Herbstferien',j+'-10-27',j+'-10-31'],['Weihnachtsferien',wtag(j+'-12-23')===1?j+'-12-23':j+'-12-24',(j+1)+'-01-06']];
}
function tageBis(){
  const h=heute(),J=+h.slice(0,4),T=Object.entries(D.term),naechster=e=>{for(let i=0;i<=400;i++){const s=plus(h,i);if(beginnt(e,s))return s;if(!e.w&&s>e.d)return''}return''},nah=L=>L.sort((a,b)=>a.s<b.s?-1:a.s>b.s?1:0);
  const geb=[];for(const[id,e]of T)if(e.art==='geb'){const s=naechster(e);if(s)geb.push({s,t:titel({e,s}).replace(/ hat Geburtstag$/,''),a:'term',id,f:wer(e.p)[0]||leute().find(p=>p.n.toLowerCase()===(e.t||'').trim().toLowerCase())?.id,n0:(e.t||'').toLowerCase()})}
  /* Geburtstage, die nur im Google Kalender stehen */
  for(const[id,e]of Object.entries(ext.e||{}).sort((a,b)=>a[1].d<b[1].d?-1:1))if(e.d>=h&&!e.von&&/geburtstag/i.test(e.t||'')&&!/party|feier|einladung|geschenk/i.test(e.t)&&!geb.some(g=>g.n0===e.t.toLowerCase()||g.n0&&e.t.toLowerCase().includes(g.n0)))geb.push({s:e.d,t:e.t,a:'term',id,n0:e.t.toLowerCase(),f:wer(e.p)[0]});
  const jahr=f=>f(J)>=h?f(J):f(J+1),ostern=j=>plus(Object.entries(feiertage(j)).find(x=>x[1]==='Ostermontag')[0],-1);
  const feste=[{t:'Ostern',s:jahr(ostern)},{t:'Halloween',s:jahr(j=>j+'-10-31')},{t:'Weihnachten',s:jahr(j=>j+'-12-24')},{t:'Silvester',s:jahr(j=>j+'-12-31')}];
  const F=T.filter(([,e])=>e.art==='ferien'&&(e.bis||e.d)>=h).sort((a,b)=>a[1].d<b[1].d?-1:1),ferien=[],da=new Set;
  for(const[id,e]of F){const k=(e.t||'').toLowerCase();if(da.has(k))continue;da.add(k);ferien.push({t:e.t,s:e.d,bis:e.bis||e.d,a:'term',id})}
  for(const[t,s,bis]of[...ferienRegel(J-1),...ferienRegel(J),...ferienRegel(J+1)]){const k=t.slice(0,5).toLowerCase();if(bis<h||[...da].some(x=>x.includes(k)))continue;da.add(t.toLowerCase());ferien.push({t,s,bis,vor:1})}
  const mehr=reisen().filter(([,x])=>x.d&&x.d>=h).map(([id,x])=>({t:rTitel(x),s:x.d,a:'reise',id}));
  for(const[id,e]of T)if(e.cd&&e.art!=='geb'&&e.art!=='ferien'){const s=naechster(e);if(s)mehr.push({t:titel({e,s}),s,a:'term',id})}
  return{geb:nah(geb),feste:nah(feste),ferien:nah(ferien),mehr:nah(mehr)};
}
function tageAnsicht(){
  const h=heute(),L=tageBis(),ohne=L.geb.length>=4?[]:leute().filter(p=>!L.geb.some(g=>g.f===p.id||g.n0.includes(p.n.toLowerCase())));
  const karte=(x,gross)=>{
    const jetzt=x.bis&&x.s<=h,n=diff(h,jetzt?x.bis:x.s),dat=x.bis?kurzD(x.s)+' bis '+kurzD(x.bis):langD(x.s),z=jetzt?n+1:n;
    const i=`<span class="tbn">${!jetzt&&!n?'<b class="w">Heute</b>':`<b>${z}</b><small>${z===1?'Tag':'Tage'}</small>`}</span><span class="tbt"><b>${esc(x.t)}</b><small>${jetzt?'Läuft gerade, noch '+(n?'bis '+kurzD(x.bis):'heute'):dat}${x.vor?', voraussichtlich':''}</small></span>`,k=`class="tb${gross?' gross':''}"${x.f?` style="--k:${stark(pfarbe(x.f))}"`:''}`;
    return x.a?`<button ${k} data-a="${x.a}" data-id="${x.id}" data-s="${x.s}">${i}</button>`:`<div ${k}>${i}</div>`};
  const teil=(t,A,leer='')=>A.length||leer?`<section><h2>${t}</h2>${A.length?`<div class="tbs">${A.map(x=>karte(x)).join('')}</div>`:''}${leer}</section>`:'',erst=[...L.geb,...L.feste,...L.ferien,...L.mehr].filter(x=>x.s>=h).sort((a,b)=>a.s<b.s?-1:1)[0];
  return`<div class="tbseite">${erst?`<section><h2>Als Nächstes</h2>${karte(erst,1)}</section>`:''}
  ${teil('Geburtstage',L.geb,ohne.length?`<p class="leise" style="margin:${L.geb.length?12:0}px 0 8px">${L.geb.length?'Hier fehlt noch das Datum. Tipp auf den Namen:':'Tipp auf einen Namen und trag den Geburtstag ein:'}</p><div class="knr">${ohne.map(p=>`<button class="kn klein" data-a="gebNeu" data-id="${p.id}">${ic('plus')}${esc(p.n)}</button>`).join('')}</div>`:'')}
  ${teil('Feste',L.feste)}${teil('Ferien',L.ferien)}${teil('Außerdem',L.mehr)}
  <button class="kn" data-a="cdNeu">${ic('plus')}Eigenen Countdown anlegen</button></div>`;
}

const A={...reiseKlicks,updSehen:()=>{upd=null;zeig();updSehen()},updHolen:(b,k)=>updTun('holen',k),
  updZurueck:async(b,k)=>{if(await frage('Vorige Version zurückholen?','Eure Einträge bleiben erhalten. Neue Funktionen sind dann vorerst weg.','Zurückholen'))updTun('zurueck',$('[data-a=updZurueck]')||k)},gNeu:b=>gForm(b.p??null,b.v||''),gKonto:()=>gKontoForm(null,''),ghNeu:()=>ghForm(),
  gWeg:async b=>{const g=gListe.find(x=>x.id===b.id);if(!await frage('Verbindung trennen?','Die Termine aus '+(g?.n||'diesem Kalender')+' verschwinden aus der Familienzentrale. In Google bleibt alles, wie es ist.'+(g?.w?' Auch eure Termine, die schon dort stehen.':''),'Trennen',1))return;try{gListe=(await api('google',{was:'weg',id:b.id})).liste;zeig();extern()}catch(e){toast(e.message)}},
  geh:b=>geh(b.k),filter:b=>{filter=filter===b.id?'':b.id;zeig()},
  term:b=>terminZeigen(b.id,b.s),neuT:b=>terminForm(null,{d:b.s,von:b.v||'',p:filter?[filter]:[]}),tagAuf:b=>{kalArt='monat';mTag=b.s;mAb=b.s.slice(0,7)+'-01';zeig()},
  fahrer:b=>fahrerWahl(b.id,b.s,b.k),aufg:b=>aufgForm(b.id,b.s?{d:b.s}:{}),planen:b=>planen(b.id),aufgArt:b=>{aufgArt=b.k;LS.s('aufgArt',b.k);zeig()},wBl:b=>{wAb=+b.n?plus(wAb,+b.n):heute();zeig()},essen:b=>essenForm(b.s,b.k),pers:b=>persForm(b.id),
  haken:b=>{const a=D.aufg[b.id];if(!a)return;tu({c:'aufg',id:b.id,set:a.w?{['e.'+b.s]:a.e?.[b.s]?null:1}:{fertig:a.fertig?null:heute()}})},
  kauf:b=>{const e=D.eink[b.id];if(!e)return;const m=e.menge||null;tu({c:'eink',id:b.id,set:{offen:null,menge:null,am:new Date().toISOString()}});toast(e.t+' gekauft',()=>tu({c:'eink',id:b.id,set:{offen:1,menge:m}}))},
  laden2:b=>{eLaden=b.v;zeig()},abtFolge:()=>abtForm(),angebote:()=>angebote(),preisNeu:()=>preisNeu(1),bio:()=>tu({c:'opt',id:'bio',neu:1,set:{aus:D.opt.bio?.aus?null:1}}),eTeil:b=>{eTeil=b.k;zeig();scrollTo(0,0)},bonScan:()=>bonScan(),ausgNeu:()=>ausgForm(),ausg:b=>ausgForm(b.id),ausgWer:b=>{aWer=b.v;zeig()},ausgMon:b=>{const m=b.s||monPlus(aMon,+b.n);if(m.slice(0,7)<=heute().slice(0,7))aMon=m;zeig()},muell:b=>muellForm(b.id),
  raus:b=>{const L=muellAm(b.s).filter(([,m])=>!m.raus?.[b.s]),o=v=>L.map(([id])=>({c:'muell',id,set:{['raus.'+b.s]:v}}));tu(o(1));toast(mNamen(L)+(L.length===1?' ist draußen':' sind draußen'),()=>tu(o(null)))},
  muellDatei:()=>{const i=$('#mdatei');i.onchange=()=>{const f=i.files[0];i.value='';if(f)muellDatei(f)};i.click()},
  wieder:b=>tu({c:'eink',id:b.id,set:{offen:1,am:new Date().toISOString()}}),einkEdit:b=>einkEdit(b.id),
  tageAuf:()=>{kalArt='tage';geh('kal');scrollTo(0,0)},gebNeu:b=>terminForm(null,{d:'',von:'',p:[b.id],art:'geb',t:pname(b.id)}),cdNeu:()=>terminForm(null,{d:'',von:'',p:[],cd:1}),
  kalArt:b=>{kalArt=b.k;LS.s('kalArt',kalArt);zeig()},mTag:b=>{mTag=b.s;if(b.s.slice(0,7)!==mAb.slice(0,7))mAb=b.s.slice(0,7)+'-01';zeig()},
  blatt:b=>{const n=+b.n;if(kalArt==='monat'){if(!n){mAb=heute().slice(0,7)+'-01';mTag=heute()}else{const d=dt(mAb);d.setUTCMonth(d.getUTCMonth()+n);mAb=iso(d);mTag=mAb.slice(0,7)===heute().slice(0,7)?heute():mAb}}else ab=n?plus(ab,7*n):heute();zeig()},
  eBl:b=>{eAb=+b.n?plus(eAb,+b.n):heute();zeig()},
  zutaten:()=>{const z=[];for(let i=0;i<7;i++)for(const k of'ma'){const m=slot(plus(eAb,i),k);if(m?.z)z.push(m.z)}if(!z.length)return toast('In dieser Woche sind noch keine Zutaten eingetragen.');const n=einkaufen(z.join('\n'));toast(n+(n===1?' Zutat steht':' Zutaten stehen')+' auf der Einkaufsliste')},
  thema:b=>{LS.s('thema',b.k);thema();zeig()},
  kopie:async b=>{const i=document.getElementById(b.id);i.focus();i.select();let ok=false;try{await navigator.clipboard.writeText(i.value);ok=true}catch{try{ok=document.execCommand('copy')}catch{}}toast(ok?'Kopiert':'Bitte die markierte Adresse selbst kopieren')},
  linkneu:async b=>{if(!await frage('Neue Adresse erzeugen?',b.k==='tafel'?'Die alte Adresse funktioniert dann nicht mehr. Du musst die neue in Home Assistant eintragen.':'Das alte Abo wird nicht mehr aktualisiert. Du musst die neue Adresse überall neu eintragen.','Neu erzeugen'))return;try{links=await api('linkneu',{was:b.k});zeig();toast('Neue Adresse ist fertig')}catch(e){toast(e.message)}},
  sichern:()=>{const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([JSON.stringify(D)],{type:'application/json'}));a.download='familienzentrale-'+heute()+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000)},
  laden:()=>{const i=$('#datei');i.onchange=async()=>{const f=i.files[0];if(!f)return;let d;try{d=JSON.parse(await f.text())}catch{return toast('Das ist keine Sicherung der Familienzentrale.')}if(!await frage('Sicherung einspielen?','Alles, was jetzt eingetragen ist, wird durch den Stand aus der Datei ersetzt.','Ersetzen',1))return;try{const r=await api('import',{d});q=[];LS.s('q',q);srv=norm(r.d);LS.s('d',srv);bauen();zeig();toast('Sicherung eingespielt')}catch(e){toast(e.message)}};i.click()},
  pwneu:()=>fenster('Passwort ändern','<label class="f"><span>Altes Passwort</span><input class="feld" type="password" name="alt" autocomplete="current-password"></label><label class="f"><span>Neues Passwort, mindestens 8 Zeichen</span><input class="feld" type="password" name="pw" autocomplete="new-password"></label>','<button class="kn haupt">Passwort ändern</button>',async(a,f,b,d)=>{try{await api('passwort',{alt:f.elements.alt.value,pw:f.elements.pw.value});d.close();toast('Passwort geändert');geh('mehr')}catch(e){fehl(f,e.message)}}),
  abmelden:async()=>{if(!await frage('Dieses Gerät abmelden?',q.length?'Achtung: Einige Änderungen sind noch nicht am Server gespeichert und gehen verloren.':'Zum Anmelden brauchst du wieder das Passwort.','Abmelden'))return;try{await api('ab')}catch{}for(const k of['tok','d','q','ext'])LS.d(k);location.reload()}
};
document.addEventListener('click',e=>{const b=e.target.closest('[data-a]');if(b&&!b.closest('dialog'))A[b.dataset.a]?.(b.dataset,b)});
document.addEventListener('submit',e=>{const f=e.target;if(f.dataset.f==='eink'){e.preventDefault();const i=$('#einkNeu'),t=i.value;i.value='';if(t.trim())einkaufen(t);$('#einkNeu').focus()}
  if(f.dataset.f==='pack'){e.preventDefault();const i=$('#packNeu'),t=i.value.trim();i.value='';if(t)packDazu(t);$('#packNeu').focus()}
  if(f.dataset.f==='aufg'){e.preventDefault();const i=$('#aufgNeu'),t=i.value.trim();i.value='';if(t)tu({c:'aufg',id:neuId('a'),neu:1,set:{t,...(filter?{p:[filter]}:{})}});$('#aufgNeu').focus()}});
// Am PC: Aufgabe mit der Maus auf einen Tag ziehen
let zieh='';
document.addEventListener('dragstart',e=>{const z=e.target.closest?.('[data-zieh]');if(z){zieh=z.dataset.zieh;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',D.aufg[zieh]?.t||'')}});
document.addEventListener('dragover',e=>{const t=zieh&&e.target.closest?.('[data-tag]');$$('.ziel').forEach(x=>x!==t&&x.classList.remove('ziel'));if(t){e.preventDefault();t.classList.add('ziel')}});
document.addEventListener('drop',e=>{const t=zieh&&e.target.closest?.('[data-tag]');if(t){e.preventDefault();const s=t.dataset.tag;if(s&&s<heute())toast('Dieser Tag ist schon vorbei.');else legen(zieh,s)}});
document.addEventListener('dragend',()=>{zieh='';$$('.ziel').forEach(x=>x.classList.remove('ziel'))});
document.addEventListener('change',e=>{if(e.target.dataset.c==='packAus'){packAus=e.target.checked;zeig()}if(e.target.dataset.c==='icalWer'){icalWer=e.target.value;zeig()}});

/* ---------- Tür ---------- */
const schild='<div class="schild"><b>Familie</b></div>';
async function tuer(){
  document.body.classList.remove('da');$$('#kopf,#main,body>#nav,dialog').forEach(x=>x.remove());
  let da=true;try{da=(await api('status')).da}catch(e){document.body.innerHTML=`<div class="tuer">${schild}<div class="fehler">${esc(e.message)}</div><button class="kn haupt" onclick="location.reload()">Noch einmal versuchen</button></div>`;return}
  document.body.innerHTML=`<form class="tuer" novalidate>${schild}<h1>${da?'Anmelden':'Familienzentrale einrichten'}</h1><p>${da?'Mit eurem Familienpasswort. Dieses Gerät bleibt danach angemeldet.':'Leg ein gemeinsames Passwort für die ganze Familie fest.'}</p><div class="fehler" role="alert" hidden></div>${da?'':'<label class="f"><span>Einrichtungscode, steht am Server in daten/einrichtungscode.php</span><input class="feld" name="code" autocomplete="off" autocapitalize="none"></label>'}<label class="f"><span>${da?'Passwort':'Neues Passwort, mindestens 8 Zeichen'}</span><input class="feld" type="password" name="pw" autocomplete="${da?'current':'new'}-password"></label><button class="kn haupt">${da?'Anmelden':'Einrichten'}</button></form>`;
  const f=$('form');
  f.onsubmit=async e=>{e.preventDefault();e.stopPropagation();const b=$('button',f);b.disabled=true;
    try{const u=navigator.userAgent,r=await api(da?'login':'start',{pw:f.elements.pw.value,code:f.elements.code?.value,g:/iPad|iPhone|Android|Windows|Mac|Linux/.exec(u)?.[0]||'Gerät'});tok=r.token;LS.s('tok',tok);document.body.innerHTML='';srv=norm({});geladen=false;laeuft=false;await sync();if(!da){geh('mehr');toast('Fertig. Prüf bitte gleich, wer selbst fährt.')}else geh('heute');extern()}
    catch(x){b.disabled=false;const y=$('.fehler',f);if(!y)throw x;y.hidden=false;y.textContent=x.message}};
}
function tuerTafel(){document.body.innerHTML=`<div class="tuer">${schild}<h1>Diese Adresse gilt nicht mehr</h1><p>Öffne ${esc(ORT)} im Browser, melde dich an und kopiere in den Einstellungen die neue Adresse für Home Assistant.</p></div>`}

/* ---------- Start ---------- */
const dunkelMQ=matchMedia('(prefers-color-scheme:dark)');
function thema(){const t=LS.g('thema')||'auto';document.documentElement.dataset.t=t==='auto'?(dunkelMQ.matches?'dunkel':'hell'):t;$('meta[name=theme-color]').content=getComputedStyle(document.documentElement).getPropertyValue('--grund')}
dunkelMQ.addEventListener?.('change',thema);thema();
let letzt=Date.now(),tagJetzt=heute(),minJetzt=jetzt();
for(const e of['pointerdown','keydown','scroll'])addEventListener(e,()=>letzt=Date.now(),{passive:true});
// In einem eingebetteten Fenster steht die Breite beim Start manchmal noch nicht fest
const masz=()=>{const b=innerWidth>=900;if(innerWidth&&b!==breit){breit=b;if($('#main'))zeig()}};
addEventListener('resize',masz);if(window.ResizeObserver)new ResizeObserver(masz).observe(document.documentElement);
setInterval(()=>{
  if(document.hidden||!tok)return;
  masz();
  const u=$('#uhr');if(u)u.textContent=jetzt();jetztLinie();
  if(heute()!==tagJetzt){const a=tagJetzt;tagJetzt=heute();if(ab===a)ab=tagJetzt;if(eAb===a)eAb=tagJetzt;if(wAb===a)wAb=tagJetzt;if(mTag===a){mTag=tagJetzt;mAb=mTag.slice(0,7)+'-01'}memo={};zeig()}
  else if(jetzt()!==minJetzt&&sicht==='heute'&&!$('dialog[open]')){minJetzt=jetzt();zeig()}
  if(TAFEL&&Date.now()-letzt>18e4&&(sicht!=='heute'||scrollY>0||$('dialog[open]'))){$$('dialog[open]').forEach(d=>d.close());letzt=Date.now();geh('heute')}
},5000);
setInterval(()=>{if(!document.hidden)sync().then(()=>{if(Date.now()-extAm>(ext.w?9e3:12e4))extern()})},10000);
addEventListener('visibilitychange',()=>{if(!document.hidden)sync().then(()=>{if(ext.w)extern()})});addEventListener('online',()=>sync());
if('serviceWorker'in navigator&&!TAFEL)navigator.serviceWorker.register('./?sw=1').catch(()=>{});
if(tok){bauen();zeig();sync().then(()=>{extern();if(!geladen&&tok&&!$('#main'))document.body.innerHTML=`<div class="tuer">${schild}<div class="fehler">Keine Verbindung zum Server.</div><button class="kn haupt" onclick="location.reload()">Noch einmal versuchen</button></div>`})}else tuer();
</script></body></html>
