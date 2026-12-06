<?php

const TITLES = ['Resumen ejecutivo', 'Tendencia de los siete días anteriores', 'Páginas', 'Geografía', 'Adquisición', 'Perfil', 'Intención comercial', 'Inteligencia y acciones'];
const NOTES = ['Los cambios comparan con el día anterior. Las tasas se comparan en puntos porcentuales (pp).', 'Cada media incluye solo los días con medición. Los usuarios diarios pueden repetirse.', 'No sumes usuarios entre páginas. El tiempo corresponde a interacción por usuario activo.', 'La ubicación es aproximada. Una persona puede aparecer en varias filas.', 'Los porcentajes usan las sesiones del día como base.', 'Nueva y recurrente describen sesiones.', 'Los clics no demuestran contactos. Una medición ausente no descarta consultas.', 'Los umbrales son orientativos. Una base pequeña puede amplificar las variaciones.'];
function esc($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function renderReport($data, $model, $analysis, $test = false)
{
    [$intro,$ai] = $analysis;
    $d = $data['days'];
    $subject = ($test ? '(PRUEBA) ' : '').'Master Karate Murayama | Actividad web — '.$d[0];
    $period = "Anterior $d[1] · Referencia $d[7] a $d[1] · ".$data['timezone'].' · Datos provisionales';
    $text = "$subject\n$period\n\n$ai\n$intro\n";
    $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc($subject).'</title></head><body style="margin:0;background:#edf1f4;color:#18283a;font:17px/1.5 Arial,sans-serif"><div style="max-width:640px;margin:auto;background:white;overflow-wrap:anywhere;word-break:break-word"><div style="padding:20px;background:#102c43;color:white"><b>MASTER KARATE MURAYAMA</b><h1 style="font-size:26px">'.($test ? 'PRUEBA · ' : '').'Actividad web · '.$d[0].'</h1>'.esc($period).'</div><div style="padding:18px"><strong>'.esc($ai).'</strong><p>'.str_replace("\n\n", '</p><p>', esc($intro)).'</p>';
    foreach (TITLES as $i => $title) {
        $title = ($i + 1).'. '.$title;
        $text .= "\n$title\n".NOTES[$i]."\n";
        $html .= '<h2 style="font-size:21px;border-top:3px solid #14746c;padding-top:14px">'.esc($title).'</h2><p>'.NOTES[$i].'</p>';
        foreach ($model['sections'][$i] ?: ['Estado' => [NA]] as $label => $lines) {
            $text .= "\n$label\n";
            $html .= '<table width="100%" style="table-layout:fixed;border-collapse:collapse;margin-bottom:14px;font:16px/1.45 Arial,sans-serif;color:#18283a"><caption style="text-align:left;background:#e1efed;padding:10px;font-weight:bold;word-break:break-word">'.esc($label).'</caption>';
            foreach ($lines as $k => $v) {
                $name = is_int($k) ? (string)($k + 1) : $k;
                $text .= "$name — $v\n";
                $html .= '<tr><th scope="row" width="46%" style="text-align:left;padding:8px;border-bottom:1px solid #ccd6dd;word-break:break-word">'.esc($name).'</th><td style="padding:8px;border-bottom:1px solid #ccd6dd">'.esc($v).'</td></tr>';
            }
            $html .= '</table>';
        }
    }
    $names = ['total' => 'Totales', 'previous' => 'Día anterior', 'history' => 'Serie', 'pages' => 'Páginas', 'countries' => 'Países', 'cities' => 'Ciudades', 'channels' => 'Canales', 'sources' => 'Fuentes', 'profile' => 'Perfil', 'devices' => 'Dispositivos', 'entries' => 'Entradas', 'events' => 'Eventos', 'links' => 'Enlaces'];
    foreach ($data['status'] as $key => $s) {
        if ($s !== 'ok') {
            $note = $names[$key].' — '.($s === 'empty' ? 'Sin filas verificables.' : 'Cobertura limitada. Revisa los datos disponibles ('.$s.').');
            $text .= "\n$note";
            $html .= '<p>'.esc($note).'</p>';
        }
    }
    $html .= '<p>Fuente · Google Analytics 4 · MKM Web · Solo el dominio principal y www.</p></div></div></body></html>';
    return compact('subject', 'text', 'html');
}
function authorizedRecipient($address)
{
    return filter_var($address, FILTER_VALIDATE_EMAIL) && str_ends_with(strtolower($address), '@hotmail.com');
}

function envelope($cfg, $report, $id)
{
    $from = $cfg['MAIL_FROM'];
    requireOK(filter_var($from, FILTER_VALIDATE_EMAIL) && preg_match('/^[\w.+-]+@[\w.-]+$/D', $from), 'sender');
    requireOK(authorizedRecipient($cfg['REPORT_TO']), 'recipient');
    $boundary = 'mkm_'.bin2hex(random_bytes(16));
    $headers = ['From: '.$from, 'To: '.$cfg['REPORT_TO'], 'Date: '.date(DATE_RFC2822), 'Message-ID: <'.$id.'@'.explode('@', $from)[1].'>', 'Subject: '.mb_encode_mimeheader($report['subject'], 'UTF-8', 'B', "\r\n", 9), 'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="'.$boundary.'"'];
    $mime = implode("\r\n", $headers)."\r\n\r\n";
    foreach (['plain' => 'text', 'html' => 'html'] as $type => $key) {
        $mime .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($report[$key]));
    }
    return $mime."--$boundary--\r\n";
}
function transportReady($cfg)
{
    requireOK(function_exists('proc_open') && str_starts_with($cfg['MAIL_ADAPTER'], '/') && is_executable($cfg['MAIL_ADAPTER']), 'sendmail');
    requireOK(filter_var($cfg['MAIL_FROM'], FILTER_VALIDATE_EMAIL), 'sender');
}
function sendMailOnce($cfg, $mime)
{
    transportReady($cfg);
    $p = proc_open([$cfg['MAIL_ADAPTER'], '-i', '-t'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    requireOK(is_resource($p), 'transport');
    $n = fwrite($pipes[0], $mime);
    fclose($pipes[0]);
    $exit = proc_close($p);
    requireOK($exit === 0 && $n === strlen($mime), 'delivery_unknown');
}
