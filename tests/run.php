<?php

umask(0077);
set_error_handler(function ($n, $s) {
    throw new ErrorException($s);
});
foreach (glob(__DIR__.'/../src/*.php') as $f) {
    require_once $f;
}
$count = 0;
function check($ok, $label)
{
    global $count;
    if (!$ok) {
        throw new Exception($label);
    }$count++;
}
function fails($fn, $reason)
{
    try {
        $fn();
    } catch (Throwable $e) {
        check($e->getMessage() === $reason, $reason);
        return;
    }throw new Exception("Expected $reason");
}
$cfg = parse_ini_file(__DIR__.'/../.env.example', false, INI_SCANNER_RAW);
$tz = 'America/Mexico_City';
$days = period('2024-12-04', $tz);
check($days[7] === '2024-11-27', 'month');
check(period(null, $tz, new DateTimeImmutable('2025-01-02T01:00:00Z'))[0] === '2024-12-31', 'zone');
fails(fn () => period('2024-02-30', $tz), 'date');
$fixture = json_decode(file_get_contents(__DIR__.'/fixture.json'), true);
$bad = false;
$pages = 0;
$api = function ($path, $q = null) use (&$bad, &$pages, $fixture, $tz) {
    $catalog = ['dimensions' => [['apiName' => 'hostName']], 'metrics' => []];
    foreach (QUERIES as [$d,$m]) {
        foreach (['dimensions' => $d, 'metrics' => $m] as $k => $names) {
            foreach ($names as $name) {
                $catalog[$k][] = ['apiName' => $name];
            }
        }
    }
    if ($path === '/metadata') {
        return $catalog;
    }
    check(str_contains(json($q['dimensionFilter']), json(HOSTS)), 'host filter');
    $dims = array_column($q['dimensions'], 'name');
    $metrics = array_column($q['metrics'], 'name');
    if ($path === ':checkCompatibility') {
        if ($bad && count($metrics) > 1 && in_array('keyEvents', $metrics)) {
            throw new RuntimeException('http_400');
        }
        return [];
    }
    $key = array_search($dims, array_map(fn ($x) => $x[0], QUERIES), true);
    if ($key === 'total' && $q['dateRanges'][0]['endDate'] === '2024-12-03') {
        $key = 'previous';
    }
    if ($key === 'history') {
        check($q['dateRanges'][0] === ['startDate' => '2024-11-27', 'endDate' => '2024-12-03'], 'range');
    }
    if ($key === 'pages') {
        $pages++;
    }
    if ($bad && $key === 'cities') {
        throw new RuntimeException('http_503');
    }
    $rows = $fixture[$key];
    $r = ['metadata' => ['timeZone' => $tz], 'rowCount' => count($rows), 'dimensionHeaders' => $q['dimensions'], 'metricHeaders' => array_reverse($q['metrics'])];
    if ($bad && $key === 'countries') {
        $r['metadata']['subjectToThresholding'] = true;
    }
    foreach (array_slice($rows, (int)$q['offset'], 1) as $values) {
        $all = array_combine(array_merge(...(QUERIES[$key] ?? QUERIES['total'])), $values);
        $pack = fn ($names) => array_map(fn ($k) => ['value' => (string)$all[$k]], $names);
        $r['rows'][] = ['dimensionValues' => $pack($dims), 'metricValues' => $pack(array_reverse($metrics))];
    }return $r;
};
$data = collectData($api, $days, $tz);
check($pages === 2, 'pagination');
$m = reportModel($data, $cfg);
$s = $m['sections'];
check($s[0]['Vistas']['Cambio'] === '-30 (-30%)', 'change');
check($s[0]['Interacción']['Día'] === '76%' && $s[0]['Interacción']['Cambio'] === '+16 pp', 'rates');
check($s[1]['Vistas']['Media diaria (5/7)'] === '28.6' && $s[1]['Vistas']['2024-11-27'] === NA, 'coverage');
check($s[2]['1. /dojo']['Segundos por usuario activo'] === '96' && count($m['alerts']) === 1, 'dojo');
check(str_contains(delta(4, 0), 'no aplicable'), 'zero');
check(destination('https://wa.me.evil.test/123') === 'other' && destination('tel:+123') === 'phone', 'classification');
check(!str_contains(clean('/a%40example.org?token=secret'), 'example'), 'privacy');
$x = $data;
$x['links'] = [['eventName' => 'click', 'linkUrl' => 'phone', 'eventCount' => 7]];
$x['events'][] = ['eventName' => 'call', 'eventCount' => 3];
check(contacts($x, ['phone' => 'call'])['Clics de teléfono'] === 3, 'no double count');
check(contacts($data, [])['Inscripciones'] === 'Medición sin confirmar', 'unknown');
$bad = true;
$partial = collectData($api, $days, $tz);
check($partial['status']['cities'] === 'http_503' && $partial['status']['countries'] === 'subjectToThresholding' && $partial['total'][0]['sessions'] === 25, 'partial and split');
fails(fn () => collectData($api, $days, 'UTC'), 'timezone');
$tries = [429, 503, 200];
$wait = [];
retryRequest(function () use (&$tries) {
    return [array_shift($tries), '{}', '4'];
}, 3, function ($s) use (&$wait) {
    $wait[] = $s;
});
check($wait === [4, 4], 'retry after');
fails(fn () => retryRequest(fn () => [403, 'secret', '']), 'http_403');
fails(fn () => retryRequest(fn () => [429, 'secret', '120']), 'http_429');
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
check(accessToken(['type' => 'service_account', 'client_email' => 'test@example.org', 'private_key' => $pem], function ($url, $headers, $body) use ($key) {
    parse_str($body, $params);
    [$h,$p,$sig] = explode('.', $params['assertion']);
    $decode = fn ($s) => base64_decode(strtr($s, '-_', '+/'));
    check(openssl_verify("$h.$p", $decode($sig), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256) === 1, 'signature');
    check(json_decode($decode($p), true)['scope'] === 'https://www.googleapis.com/auth/analytics.readonly', 'scope');
    return ['access_token' => 'mock'];
}) === 'mock', 'auth');
$dir = sys_get_temp_dir().'/mkm-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$lock = guardLock($dir);
fails(fn () => guardLock($dir), 'busy');
$db = database($dir);
$calls = 0;
$send = function () use (&$calls) {
    $calls++;
};
deliver($db, 'prod', 'a', $send);
fails(fn () => deliver($db, 'prod', 'b', $send), 'already_reserved');
fails(fn () => deliver($db, 'test', 'c', fn () => throw new Exception('ambiguous')), 'delivery_unknown');
fails(fn () => deliver($db, 'test', 'd', $send), 'already_reserved');
check($calls === 1, 'once');
$ai = introduction($data, $m, $cfg);
$cfg['GEMINI_FREE_CONFIRMED'] = 'yes';
$cfg['GEMINI_MODEL'] = 'gemini-test';
$cfg['GEMINI_KEY_FILE'] = $dir.'/key';
file_put_contents($dir.'/key', 'fake');
check(array_slice(introduction($data, $m, $cfg, fn () => throw new Exception('http_429')),0,2) === $ai, 'fallback');
$mock = function ($invalid, ?array $findings = null) {
    return function ($url, $headers, $body, $tries, $timeout, $statuses) use ($invalid, $findings) {
        requireOK($tries === 3 && $statuses === [503] && !str_contains(json($body), '/dojo'));
        $summary = json_decode(explode("\n", $body['contents'][0]['parts'][0]['text'], 2)[1], true);
        requireOK(array_keys($summary['channels'][0]) === ['label', 'sessions'] && array_keys($summary['countries'][0]) === ['label', 'activeUsers']);
        $answer = ['findings' => $findings ?? [
            ['metric' => 'sessions', 'reference' => 'previous', 'direction' => 'lower'],
            ['metric' => 'engagementRate', 'reference' => 'previous', 'direction' => 'higher'],
        ]];
        if ($invalid) {
            $answer['findings'][0]['metric'] = 'Las inscripciones se duplicaron';
        }
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json($answer)]]]]]];
    };
};
$generated = introduction($data, $m, $cfg, $mock(false));
check($generated[1] === 'Análisis con Gemini' && str_contains($generated[0], 'Sesiones: 25 frente a 35') && str_contains($generated[0], $m['facts']['limit'][0]), 'generated insight');
fails(fn () => executiveIntroduction(['Demasiado breve.']), 'invalid');
fails(fn () => executiveIntroduction([str_repeat('palabra ', 181)]), 'invalid');
$falseComparison = [
    ['metric' => 'sessions', 'reference' => 'previous', 'direction' => 'higher'],
    ['metric' => 'engagementRate', 'reference' => 'previous', 'direction' => 'higher'],
];
fails(fn () => geminiComparisons($data, $falseComparison), 'invalid');
$unavailable = $data;
unset($unavailable['previous'][0]['sessions']);
$falseComparison[0]['direction'] = 'lower';
fails(fn () => geminiComparisons($unavailable, $falseComparison), 'invalid');
$equalRates = $data;
$equalRates['total'][0]['engagementRate'] = 0.1;
$equalRates['history'] = array_slice($data['history'], 0, 3);
foreach ($equalRates['history'] as &$day) {
    $day['engagementRate'] = 0.1;
}
unset($day);
$twoReferences = [
    ['metric' => 'engagementRate', 'reference' => 'history', 'direction' => 'equal'],
    ['metric' => 'engagementRate', 'reference' => 'previous', 'direction' => 'lower'],
];
$singleMetric = introduction($equalRates, reportModel($equalRates, $cfg), $cfg, $mock(false, $twoReferences));
check($singleMetric[1] === 'Análisis con Gemini' && str_contains($singleMetric[0], '10% frente a 10%'), 'average rounding does not reject equal rates');
check(str_contains($singleMetric[0], 'Sigue la métrica «Interacción»') && str_contains($singleMetric[0], 'con el día anterior y con la media de referencia'), 'recommendation follows the selected references');
$twoReferences[0]['direction'] = 'lower';
fails(fn () => geminiComparisons($equalRates, $twoReferences), 'invalid');
$equalRates['total'][0]['engagementRate'] = 0.1001;
$twoReferences[0]['direction'] = 'equal';
fails(fn () => geminiComparisons($equalRates, $twoReferences), 'invalid');
$otherMetrics = [
    ['metric' => 'newUsers', 'reference' => 'previous', 'direction' => 'lower'],
    ['metric' => 'keyEvents', 'reference' => 'previous', 'direction' => 'equal'],
];
$otherAnalysis = introduction($data, $m, $cfg, $mock(false, $otherMetrics));
check($otherAnalysis[1] === 'Análisis con Gemini' && str_contains($otherAnalysis[0], 'Sigue las métricas «Usuarios nuevos» y «Eventos clave»'), 'recommendation names the validated metrics');
$statuses = [503, 503, 200];
$attempt = function () use (&$statuses) { return [array_shift($statuses), '{}', '']; };
check(retryRequest($attempt, 3, fn () => null, [503]) === [] && $statuses === [], 'Gemini recovers from 503');
fails(fn () => retryRequest(fn () => [429, '{}', ''], 3, fn () => throw new Exception('unexpected retry'), [503]), 'http_429');
check(array_slice(introduction($data, $m, $cfg, $mock(true)),0,2) === $ai, 'unsupported claim');
$m2 = $m;
$m2['sections'][2]['<script>'] = ['x' => '&'];
check(str_contains(renderReport($data, $m2, $ai)['html'], '&lt;script&gt;'), 'escape');
$r = renderReport($data, $m, $ai, true);
check(substr_count($r['html'], '<h2') === 8, 'sections');
check(str_contains($r['html'], '<table border="1" cellpadding="6" cellspacing="0" width="100%"'), 'mail table attributes');
check(!str_contains($r['html'], '<caption') && str_contains($r['html'], 'scope="col"'), 'mail table headers');
$summaryHtml = mailSection(0, $m['sections'][0]);
check(substr_count($summaryHtml, '<table ') === 1 && substr_count($summaryHtml, '<tr>') === 7, 'compact summary');
check(str_contains($summaryHtml, '>Anterior</th>') && str_contains($summaryHtml, '>-30 (-30%)</td>'), 'summary values');
$historyHtml = mailSection(1, $m['sections'][1]);
check(substr_count($historyHtml, '<table ') === 2 && str_contains($historyHtml, '28.6 · (5/7)'), 'compact history and coverage');
check(str_contains($r['text'], 'Media diaria (5/7)') && str_contains($r['html'], 'Datos provisionales'), 'preserved report details');
$cfg['MAIL_FROM'] = 'test@example.org';
$cfg['REPORT_TO'] = 'fixture@hotmail.com';
check(!authorizedRecipient('other@example.org') && !authorizedRecipient("a@hotmail.com\r\nBcc: b@hotmail.com"),'recipient');
$mime = envelope($cfg, $r, 'test');
check(str_starts_with($mime, "From: MKM Digital Intelligence <test@example.org>\r\n"), 'visible sender identity');
check(str_contains($mime, 'multipart/alternative') && str_contains($mime, 'text/plain') && str_contains($mime, 'text/html'), 'mime');
if (isset($argv[1])) {
    $out = $argv[1];
    requireOK(is_dir($out));
    foreach (['html' => $r['html'], 'txt' => $r['text'], 'eml' => $mime] as $ext => $value) {
        saveFile("$out/ejemplo.$ext", $value);
    }
}
// Exercise the actual CLI orchestration with a private capture executable.
require __DIR__.'/../report.php';
fclose($lock);
$bad = false;
$adapter = "$dir/capture";
file_put_contents($adapter, "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> ".escapeshellarg("$dir/mail-args")."\ncat >> ".escapeshellarg("$dir/mail")."\n");
chmod($adapter, 0700);
putenv("MKM_CONFIG=$dir/report.ini");
$ini = "GA4_PROPERTY_ID=123456789\nSTATE_DIR=$dir\nREPORT_TO=fixture@hotmail.com\nMAIL_FROM=test@example.org\nMAIL_ADAPTER=$adapter\nGA4_REPORT_TZ=$tz\n";
file_put_contents("$dir/report.ini", $ini);
$args = ['--date=2024-12-04'];
fails(fn () => run($args, $api), 'production_disabled');
fails(fn () => run([...$args, '--test-send', '--dry-run'], $api), 'arguments');
check(safeReason(new RuntimeException('secret token')) === 'runtime', 'redaction');
ob_start();
run([...$args, '--dry-run'], $api);
check(!file_exists("$dir/mail") && is_file("$dir/preview-2024-12-04.json"), 'preview only');
run([...$args, '--test-send'], $api);
file_put_contents("$dir/report.ini", $ini."PRODUCTION=yes\n");
run($args, $api);
run($args, $api);
ob_end_clean();
check(substr_count(file_get_contents("$dir/mail"), 'Message-ID:') === 2, 'one test and one production');
check(file("$dir/mail-args", FILE_IGNORE_NEW_LINES) === ['-i', '-t', '-f', 'test@example.org', '-i', '-t', '-f', 'test@example.org'], 'envelope sender for test and production');
check(sql($db, "SELECT count(*) FROM deliveries WHERE state='sent' AND identity LIKE '123456789/%'")->fetchColumn() == 2, 'delivery ledger');
$broken = fn ($path, $q = null) => $path === '/metadata' ? $api($path) : throw new RuntimeException('http_503');
fails(fn () => collectData($broken, $days, $tz), 'ga_unavailable');
$db = null;
foreach (glob("$dir/*") as $f) {
    unlink($f);
}
rmdir($dir);
echo "$count comprobaciones correctas\n";
