<?php

if (PHP_SAPI !== 'cli') {
    exit;
}
if (is_file(__DIR__."/.deploying")) { fwrite(STDERR, "Publicación incompleta. Revisa el despliegue.\n"); exit(1); }
umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_error_handler(function ($n, $s) {
    throw new ErrorException('runtime', 0, $n);
});
foreach (['Api', 'Analytics', 'Sessions', 'Report', 'Gemini', 'PathChart', 'Mail', 'Store'] as $module) {
    require_once __DIR__."/src/$module.php";
}
function optionsFor($args)
{
    $o = [];
    foreach ($args as $arg) {
        if (preg_match('/^--date=(\d{4}-\d\d-\d\d)$/D', $arg, $m)) {
            $o['date'] = $m[1];
        } else {
            requireOK(in_array($arg, ['--dry-run', '--test-send', '--health-check', '--scheduled', '--offline-check','--check-gemini'], true), 'arguments');
            $o[substr($arg, 2)] = true;
        }
    }
    requireOK(count(array_intersect(array_keys($o), ['dry-run', 'test-send', 'health-check', 'offline-check','check-gemini'])) <= 1 && !isset($o['scheduled'],$o['date']), 'arguments');
    return $o;
}
function configuration()
{
    $path = getenv('GA4_REPORT_CONFIG') ?: dirname(__DIR__).'/private/report.ini';
    requireOK(is_file($path), 'config_missing');
    $cfg = parse_ini_file(__DIR__.'/.env.example', false, INI_SCANNER_RAW);
    $cfg = array_replace($cfg, parse_ini_string(secret($path), false, INI_SCANNER_RAW));
    $private = dirname(realpath($path));
    foreach (['GA4_KEY'=>'ga4.json','GEMINI_KEY_FILE'=>'gemini.key'] as $field=>$file) {
        if ($cfg[$field] === '') $cfg[$field] = $private.'/'.$file;
    }
    if ($cfg['STATE_DIR'] === '') $cfg['STATE_DIR'] = dirname($private).'/storage';
    $cfg['GA4_ALLOWED_HOSTS'] = array_values(array_unique(array_map(
        fn ($host) => strtolower(trim($host)), explode(',', $cfg['GA4_ALLOWED_HOSTS'])
    )));
    requireOK(preg_match('/^[1-9][0-9]+$/D', $cfg['GA4_PROPERTY_ID']), 'scope');
    foreach ($cfg['GA4_ALLOWED_HOSTS'] as $host) {
        requireOK(filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !str_ends_with($host, '.'), 'scope');
    }
    foreach (['SITE_NAME', 'MAIL_FROM_NAME'] as $field) {
        $cfg[$field] = trim($cfg[$field], ' ');
        requireOK(preg_match('/^[^\p{C}\p{Zl}\p{Zp}]{1,120}$/uD', $cfg[$field]), 'configuration');
    }
    $zones = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
    requireOK(in_array($cfg['GA4_REPORT_TZ'], $zones, true) && in_array($cfg['REPORT_SCHEDULE_TZ'], $zones, true), 'timezone');
    foreach (['HISTORY_DAYS', 'LOG_DAYS', 'GEMINI_TIMEOUT', 'GEMINI_TOKENS', 'CHANGE_PERCENT', 'MIN_VIEWS_CHANGE', 'VIEWS_PER_USER', 'PAGE_SHARE'] as $k) {
        requireOK(is_numeric($cfg[$k]) && $cfg[$k] > 0, 'configuration');
    }
    if ($cfg['BIGQUERY_PROJECT'] !== '') {
        requireOK(preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $cfg['BIGQUERY_PROJECT'])
            && preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/D', $cfg['BIGQUERY_LOCATION'])
            && preg_match('/^[1-9][0-9]{0,17}$/D', $cfg['BIGQUERY_MAX_BYTES_BILLED']), 'configuration');
    }
    requireOK(preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $cfg['REPORT_SEND_TIME']), 'schedule');
    $map = json_decode($cfg['EVENT_MAP'], true, 512, JSON_THROW_ON_ERROR);
    requireOK(is_array($map) && !array_diff(array_keys($map), ['phone', 'whatsapp', 'form', 'signup']), 'events');
    foreach ($map as $name) {
        requireOK(preg_match('/^(?:@link|[a-zA-Z][a-zA-Z0-9_]{0,39})$/D', $name), 'events');
    }
    return $cfg;
}
function run($args, ?callable $api = null, ?callable $bigQuery = null)
{
    $o = optionsFor($args);
    foreach (['curl', 'openssl', 'pdo_sqlite', 'mbstring', 'json'] as $ext) {
        requireOK(extension_loaded($ext), 'extensions');
    }
    if (isset($o['offline-check'])) {
        echo 'PHP '.PHP_VERSION.' · '.PHP_BINARY.' · '.date_default_timezone_get()."\n";
        echo 'sendmail local '.(is_executable('/usr/sbin/sendmail') ? 'disponible' : 'por verificar')."\n";
        return;
    }
    $cfg = configuration();
    if (isset($o['check-gemini'])) {
        echo 'Gemini autenticado · '.checkGemini($cfg).PHP_EOL;
        return;
    }
    if (isset($o['scheduled']) && (new DateTimeImmutable('now', new DateTimeZone($cfg['REPORT_SCHEDULE_TZ'])))->format('H:i') !== $cfg['REPORT_SEND_TIME']) {
        return;
    }
    $health = isset($o['health-check']);
    $mode = $health ? 'health' : (isset($o['dry-run']) ? 'preview' : (isset($o['test-send']) ? 'test' : 'production'));
    requireOK($mode !== 'production' || $cfg['PRODUCTION'] === 'yes', 'production_disabled');
    $dir = $cfg['STATE_DIR'];
    requireOK(str_starts_with($dir, '/') && is_dir($dir) && !(fileperms($dir) & 077) && !str_starts_with(realpath($dir).'/', __DIR__.'/'), 'private_directory');
    $lock = guardLock($dir);
    $log = $dir.'/report-'.gmdate('Y-m-d').'.log';
    $run = null;
    try {
        $db = database($dir);
        prune($db, $dir, $cfg);
        if ($health) {
            $api ??= gaClient($cfg);
            $probeDay = gmdate('Y-m-d', time() - 86400);
            $probe = $api(':runReport', [
                'dateRanges' => [['startDate' => $probeDay, 'endDate' => $probeDay]],
                'metrics' => [['name' => 'sessions']],
                'dimensionFilter' => hostFilter($cfg['GA4_ALLOWED_HOSTS']),
            ]);
            $zone = $probe['metadata']['timeZone'] ?? '';
            requireOK(in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true), 'timezone');
            echo "GA4 · $zone\n";
            requireOK($cfg['GA4_REPORT_TZ'] === $zone, 'timezone');
        }
        $tz = $cfg['GA4_REPORT_TZ'];
        $days = period($o['date'] ?? null, $tz);
        $identity = implode('/', [$cfg['GA4_PROPERTY_ID'], $days[0], $cfg['REPORT_TO'], $mode]);
        $sending = in_array($mode, ['test', 'production'], true);
        if ($sending) {
            transportReady($cfg);
            requireOK(authorizedRecipient($cfg['REPORT_TO']), 'recipient');
            $existing = sql($db, 'SELECT state FROM deliveries WHERE identity=?', $identity)->fetchColumn();
            if ($existing === 'sent') {
                echo "Ya aceptado. Sin reenvío.\n";
                return;
            }
            requireOK(!$existing, 'delivery_unknown');
        }
        sql($db, 'INSERT INTO reports(created,day,mode,version,status) VALUES(?,?,?,?,?)', time(), $days[0], $mode, '1.0', 'running');
        $run = $db->lastInsertId();
        $data = collectData($api ?? gaClient($cfg), $days, $tz, $cfg['GA4_ALLOWED_HOSTS']);
        $sessionPages = [];
        $pathFlows = [];
        if ($cfg['BIGQUERY_PROJECT'] !== '' && $data['status']['pages'] === 'ok') {
            try {
                ['pages' => $sessionPages, 'flows' => $pathFlows] = fetchSessionPages($cfg, $days[0], $bigQuery);
                $data['status']['pageSessions'] = 'ok';
                foreach ($data['pages'] as $page) {
                    $views = $page['screenPageViews'] ?? null;
                    if ($views !== null && $views > 0 && !sessionCoverage($sessionPages[$page['pagePath']] ?? null, $views)) {
                        $data['status']['pageSessions'] = 'coverage';
                        break;
                    }
                }
            } catch (Throwable $error) {
                $sessionPages = [];
                $pathFlows = [];
                $data['status']['pageSessions'] = $error->getMessage() === 'session_export_missing' ? 'session_export_missing' : 'session_query';
            }
        }
        $partial = (bool)array_diff($data['status'], ['ok', 'empty']);
        if ($health) {
            echo json($data['status'])."\nGemini habilitado por configuración · ".$cfg['GEMINI_FREE_CONFIRMED']."\n";
            if ($cfg['GEMINI_FREE_CONFIRMED'] === 'yes') {
                echo 'Gemini autenticado · '.checkGemini($cfg).PHP_EOL;
            }
            transportReady($cfg);
            requireOK(authorizedRecipient($cfg['REPORT_TO']), 'recipient');
            requireOK(!empty($data['total']) && !$partial, 'review_queries');
            sql($db, "UPDATE reports SET status='checked' WHERE id=?", $run);
            return;
        }
        $model = reportModel($data, $cfg);
        $model['gemini_revision'] = 5;
        $ai = $cfg['GEMINI_FREE_CONFIRMED'] === 'yes' ? previousAnalysis($db, $data, $model) : null;
        // One analysis reservation per day in the schedule timezone, including previews.
        if ($ai === null && $cfg['GEMINI_FREE_CONFIRMED'] === 'yes') {
            $today = (new DateTimeImmutable('now', new DateTimeZone($cfg['REPORT_SCHEDULE_TZ'])))->format('Y-m-d');
            if (!sql($db, 'INSERT OR IGNORE INTO ai_budget VALUES (?)', $today)->rowCount()) {
                $cfg['GEMINI_FREE_CONFIRMED'] = 'no';
            }
        }
        $ai ??= introduction($data, $model, $cfg);
        $report = renderReport($data, $model, $ai, $mode === 'test', $sessionPages, $pathFlows);
        $snapshot = json(['data' => $data, 'report' => $model, 'intro' => $ai]);
        sql($db, 'UPDATE reports SET status=?,data=?,ai=?,checksum=? WHERE id=?', $partial ? 'partial' : 'generated', $snapshot, $ai[1], hash('sha256', json($report)), $run);
        if (!$sending) {
            foreach (['html' => previewReportHtml($report), 'txt' => $report['text'], 'json' => $snapshot] as $ext => $value) {
                saveFile("$dir/preview-$days[0].$ext", $value);
            }
            $status = $partial ? 'partial' : 'generated';
        } else {
            $id = hash('sha256', $identity);
            $mime = envelope($cfg, $report, $id);
            deliver($db, $identity, $id, fn () => sendMailOnce($cfg, $mime));
            $status = 'sent';
            sql($db, "UPDATE reports SET status='sent' WHERE id=?", $run);
        }
        $line = gmdate('c')." $mode $days[0] $status · ".$ai[1].(isset($ai[2]) ? ' · '.$ai[2] : '').($partial ? ' · cobertura parcial' : '')."\n";
        file_put_contents($log, $line, FILE_APPEND);
        echo $line;
    } catch (Throwable $e) {
        if ($run) {
            sql($db, 'UPDATE reports SET status=? WHERE id=?', $e->getMessage() === 'delivery_unknown' ? 'delivery_unknown' : 'failed', $run);
        }
        file_put_contents($log, gmdate('c')." $mode error ".safeReason($e)."\n", FILE_APPEND);
        throw $e;
    } finally {
        fclose($lock);
    }
}
function safeReason($e)
{
    $s = $e->getMessage();
    return $e instanceof RuntimeException && preg_match('/^(?:http_\d{1,3}|config_missing|private_file|private_directory|timezone|configuration|production_disabled|scope|model|recipient|sender|sendmail|delivery_unknown|busy|extensions|arguments|date|ga_unavailable|review_queries|events|schedule|signature|service_account|token|storage|already_reserved)$/D', $s) ? $s : 'runtime';
}
if (realpath($_SERVER["SCRIPT_FILENAME"]) !== __FILE__) {
    return;
}
try {
    run(array_slice($argv, 1));
} catch (Throwable $e) {
    fwrite(STDERR, 'GA4 Mail Reports · Error '.safeReason($e).". Revisa la configuración y el historial privado. No reenvíes sin comprobar el transporte.\n");
    exit(1);
}
