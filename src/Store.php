<?php

function database($dir)
{
    $db = new PDO('sqlite:'.$dir.'/history.sqlite');
    $db->exec(file_get_contents(__DIR__.'/../schema.sql'));
    return $db;
}
function sql($db, $q, ...$args)
{
    $s = $db->prepare($q);
    $s->execute($args);
    return $s;
}
function guardLock($dir)
{
    $lock = fopen($dir.'/report.lock', 'c');
    requireOK(flock($lock, LOCK_EX | LOCK_NB), 'busy');
    return $lock;
}
function deliver($db, $identity, $id, $send)
{
    // Commit the reservation before handing any bytes to the MTA. A crash leaves sending blocked.
    $s = sql($db, "INSERT OR IGNORE INTO deliveries VALUES (?,'sending',?,1,?)", $identity, $id, time());
    requireOK($s->rowCount() === 1, 'already_reserved');
    try {
        $send();
        $state = 'sent';
    } catch (Throwable $e) {
        $state = 'delivery_unknown';
    }
    sql($db, 'UPDATE deliveries SET state=?,updated=? WHERE identity=?', $state, time(), $identity);
    requireOK($state === 'sent', 'delivery_unknown');
}
function saveFile($path, $value)
{
    $tmp = $path.'.tmp';
    requireOK(file_put_contents($tmp, $value) === strlen($value) && rename($tmp, $path), 'storage');
}
function prune($db, $dir, $cfg)
{
    $cut = time() - 86400 * (int)$cfg['HISTORY_DAYS'];
    sql($db, 'DELETE FROM reports WHERE created<?', $cut);
    foreach (['report-*.log' => time() - 86400 * (int)$cfg['LOG_DAYS'], 'preview-*.*' => $cut] as $pattern => $before) {
        foreach (glob("$dir/$pattern") as $file) {
            if (filemtime($file) < $before) {
                unlink($file);
            }
        }
    }
}


function previousAnalysis($db, $data, $model)
{
    $rows = sql($db, 'SELECT data FROM reports WHERE day=? AND ai=? ORDER BY id DESC',
        $data['days'][0], 'Análisis con Gemini');
    while ($snapshot = $rows->fetchColumn()) {
        $saved = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        if ($saved['data'] === $data && $saved['report'] === $model) {
            return $saved['intro'];
        }
    }
    return null;
}
