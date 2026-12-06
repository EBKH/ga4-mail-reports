<?php

const TITLES = ['Resumen ejecutivo', 'Tendencia de los siete días anteriores', 'Páginas', 'Geografía', 'Adquisición', 'Perfil', 'Intención comercial', 'Inteligencia y acciones'];
const NOTES = ['Los cambios comparan con el día anterior. Las tasas se comparan en puntos porcentuales (pp).', 'Cada media incluye solo los días con medición. Los usuarios diarios pueden repetirse.', 'No sumes usuarios entre páginas. El tiempo corresponde a interacción por usuario activo.', 'La ubicación es aproximada. Una persona puede aparecer en varias filas.', 'Los porcentajes usan las sesiones del día como base.', 'Nueva y recurrente describen sesiones.', 'Los clics no demuestran contactos. Una medición ausente no descarta consultas.', 'Los umbrales son orientativos. Una base pequeña puede amplificar las variaciones.'];
function esc($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
// Use HTML attributes as well as inline styles: mail clients may discard CSS.
function mailTable($headers, $rows, $widths)
{
    $html = '<table border="1" cellpadding="6" cellspacing="0" width="100%" style="width:100%;border-collapse:collapse;table-layout:fixed;border:1px solid #b9c5cf;font-family:Arial,sans-serif;font-size:13px;color:#18283a;">';
    $html .= '<thead><tr>';
    foreach ($headers as $i => $header) {
        $html .= '<th scope="col" width="'.$widths[$i].'%" align="left" valign="top" bgcolor="#e1e8ee" style="background-color:#e1e8ee;border:1px solid #b9c5cf;padding:6px;text-align:left;overflow-wrap:anywhere;word-break:break-word;">'.esc($header).'</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $i => $value) {
            $html .= '<td align="left" valign="top" bgcolor="#ffffff" style="background-color:#ffffff;border:1px solid #b9c5cf;padding:6px;overflow-wrap:anywhere;word-break:break-word;">'.esc($value).'</td>';
        }
        $html .= '</tr>';
    }
    return $html.'</tbody></table>';
}

function mailSection($index, $groups)
{
    if ($index === 0) {
        $rows = [];
        foreach ($groups as $metric => $values) {
            $rows[] = [$metric, $values['Día'] ?? NA, $values['Anterior'] ?? NA, $values['Cambio'] ?? NA];
        }
        return mailTable(['Métrica', 'Día', 'Anterior', 'Cambio'], $rows, [32, 16, 20, 32]);
    }
    if ($index === 1) {
        // Two narrow tables keep dates and values legible on a phone.
        $html = '';
        foreach (array_chunk($groups, 2, true) as $pair) {
            $dates = [];
            foreach ($pair as $values) {
                foreach ($values as $label => $value) {
                    // The coverage count belongs to each metric, not the shared row label.
                    $key = str_starts_with($label, 'Media diaria (') ? 'Media diaria' : $label;
                    $dates[$key] = true;
                }
            }
            $rows = [];
            foreach (array_keys($dates) as $label) {
                $row = [$label];
                foreach ($pair as $values) {
                    if ($label === 'Media diaria') {
                        $value = NA;
                        foreach ($values as $name => $mean) {
                            if (str_starts_with($name, 'Media diaria (')) {
                                $value = $mean.' · '.substr($name, strlen('Media diaria '));
                                break;
                            }
                        }
                        $row[] = $value;
                    } else {
                        $row[] = $values[$label] ?? NA;
                    }
                }
                $rows[] = $row;
            }
            $widths = count($pair) === 2 ? [40, 30, 30] : [50, 50];
            $html .= mailTable(['Fecha / comparación', ...array_keys($pair)], $rows, $widths).'<p style="margin:0 0 10px;">&nbsp;</p>';
        }
        return $html;
    }
    $html = '';
    foreach ($groups as $label => $lines) {
        $rows = [];
        foreach ($lines as $k => $v) {
            $rows[] = [is_int($k) ? (string)($k + 1) : $k, $v];
        }
        $html .= '<p style="margin:10px 0 4px;font-size:14px;"><strong>'.esc($label).'</strong></p>';
        $html .= mailTable(['Indicador', 'Resultado'], $rows, [48, 52]);
    }
    return $html;
}

function renderReport($data, $model, $analysis, $test = false)
{
    [$intro,$ai] = $analysis;
    $d = $data['days'];
    $subject = ($test ? '(PRUEBA) ' : '').'Master Karate Murayama | Actividad web — '.$d[0];
    $period = "Anterior $d[1] · Referencia $d[7] a $d[1] · ".$data['timezone'].' · Datos provisionales';
    $text = "$subject\n$period\n\n$ai\n$intro\n";
    $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.esc($subject).'</title></head><body bgcolor="#ffffff" style="margin:0;padding:12px;color:#18283a;font-family:Arial,sans-serif;font-size:14px;line-height:1.4;">';
    // Dark text remains readable even if the recipient strips background colors.
    $html .= '<p style="margin:0;font-size:13px;color:#18283a;"><strong>MASTER KARATE MURAYAMA</strong></p><h1 style="margin:4px 0 8px;font-size:22px;color:#18283a;">'.($test ? 'PRUEBA · ' : '').'Actividad web · '.esc($d[0]).'</h1>';
    $html .= '<p style="margin:0 0 12px;font-size:12px;color:#334155;">'.esc($period).'</p><p><strong>'.esc($ai).'</strong></p><p>'.str_replace("\n\n", '</p><p>', esc($intro)).'</p>';
    foreach (TITLES as $i => $title) {
        $title = ($i + 1).'. '.$title;
        $text .= "\n$title\n".NOTES[$i]."\n";
        $groups = $model['sections'][$i] ?: ['Estado' => [NA]];
        $html .= '<h2 style="margin:22px 0 6px;font-size:17px;color:#18283a;">'.esc($title).'</h2>';
        $html .= mailSection($i, $groups);
        $html .= '<p style="margin:6px 0 12px;font-size:12px;color:#334155;">'.esc(NOTES[$i]).'</p>';
        foreach ($groups as $label => $lines) {
            $text .= "\n$label\n";
            foreach ($lines as $k => $v) {
                $name = is_int($k) ? (string)($k + 1) : $k;
                $text .= "$name — $v\n";
            }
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
    $html .= '<p style="font-size:12px;color:#334155;">Fuente · Google Analytics 4 · MKM Web · Solo el dominio principal y www.</p></body></html>';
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
    $headers = ['From: MKM Digital Intelligence <'.$from.'>', 'To: '.$cfg['REPORT_TO'], 'Date: '.date(DATE_RFC2822), 'Message-ID: <'.$id.'@'.explode('@', $from)[1].'>', 'Subject: '.mb_encode_mimeheader($report['subject'], 'UTF-8', 'B', "\r\n", 9), 'MIME-Version: 1.0', 'Content-Type: multipart/alternative; boundary="'.$boundary.'"'];
    $mime = implode("\r\n", $headers)."\r\n\r\n";
    foreach (['plain' => 'text', 'html' => 'html'] as $type => $key) {
        $mime .= "--$boundary\r\nContent-Type: text/$type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($report[$key]));
    }
    return $mime."--$boundary--\r\n";
}
function transportReady($cfg)
{
    requireOK(function_exists('proc_open') && str_starts_with($cfg['MAIL_ADAPTER'], '/') && is_executable($cfg['MAIL_ADAPTER']), 'sendmail');
    requireOK(filter_var($cfg['MAIL_FROM'], FILTER_VALIDATE_EMAIL) && preg_match('/^[\w.+-]+@[\w.-]+$/D', $cfg['MAIL_FROM']), 'sender');
}
function sendMailOnce($cfg, $mime)
{
    transportReady($cfg);
    // Request the same envelope sender as the visible From address; Exim may enforce its own policy.
    $p = proc_open([$cfg['MAIL_ADAPTER'], '-i', '-t', '-f', $cfg['MAIL_FROM']], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    requireOK(is_resource($p), 'transport');
    $n = fwrite($pipes[0], $mime);
    fclose($pipes[0]);
    $exit = proc_close($p);
    requireOK($exit === 0 && $n === strlen($mime), 'delivery_unknown');
}
