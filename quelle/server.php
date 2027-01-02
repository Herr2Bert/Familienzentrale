<?php
/*
 * Familienzentrale: Kalender, Einkauf, Essen, Aufgaben und Packlisten für die Familie
 * Eine einzige Datei. Alle Daten liegen im Unterordner "daten" (wird beim ersten Start angelegt).
 * Neue Version: nur diese index.php ersetzen, den Ordner "daten" nicht anfassen.
 */
declare(strict_types=1);
const FZ_VERSION = '@@VERSION@@';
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
