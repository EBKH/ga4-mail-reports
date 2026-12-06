<?php

const LABELS = ['screenPageViews' => 'Vistas', 'activeUsers' => 'Usuarios activos', 'sessions' => 'Sesiones', 'engagementRate' => 'Interacción', 'newUsers' => 'Usuarios nuevos', 'keyEvents' => 'Eventos clave'];
const NA = 'Sin datos';
function fmt($n, $rate = false)
{
    return $n === null ? NA : round($n * ($rate ? 100 : 1), 1).($rate ? '%' : '');
}
function delta($a, $b, $rate = false)
{
    if ($a === null || $b === null) {
        return NA;
    }
    $d = $a - $b;
    $sign = $d > 0 ? '+' : '';
    if ($rate) {
        return $sign.round(100 * $d, 1).' pp';
    }
    return $sign.round($d, 1).' ('.($b > 0 ? $sign.round(100 * $d / $b, 1).'%' : 'porcentaje no aplicable').')';
}
function ranked($rows, $metric)
{
    usort($rows, fn ($a, $b) => ($b[$metric] ?? -1) <=> ($a[$metric] ?? -1));
    return $rows;
}
function contacts($data, $map)
{
    $out = [];
    foreach (['whatsapp' => 'Clics en WhatsApp', 'phone' => 'Clics de teléfono', 'form' => 'Formularios enviados', 'signup' => 'Inscripciones'] as $key => $label) {
        $event = $map[$key] ?? null;
        $count = null;
        if ($event !== null && $event !== '@link') {
            foreach ($data['events'] as $r) {
                if ($r['eventName'] === $event) {
                    $count = $r['eventCount'] ?? null;
                }
            }
        } elseif (in_array($key, ['phone', 'whatsapp'], true)) {
            foreach ($data['links'] as $r) {
                if ($r['linkUrl'] === $key && $r['eventName'] === 'click') {
                    $count = ($count ?? 0) + $r['eventCount'];
                }
            }
        }
        $out[$label] = $count ?? ($event === null ? 'Medición sin confirmar' : NA);
    }
    return $out;
}
function reportModel($data, $cfg)
{
    $days = $data['days'];
    $a = $data['total'][0] ?? [];
    $b = $data['previous'][0] ?? [];
    $series = [];
    foreach ($data['history'] as $r) {
        $series[$r['date']] = $r;
    }
    $sections = array_fill(0, 8, []);
    $facts = [];
    $alerts = [];
    foreach (LABELS as $k => $label) {
        $rate = $k === 'engagementRate';
        $x = $a[$k] ?? null;
        $y = $b[$k] ?? null;
        $sections[0][$label] = ['Día' => fmt($x, $rate), 'Anterior' => fmt($y, $rate), 'Cambio' => delta($x, $y, $rate)];
        if (!in_array($k, CORE)) {
            continue;
        }
        $values = [];
        $lines = [];
        foreach (array_reverse(array_slice($days, 1)) as $date) {
            $v = $series[str_replace('-', '', $date)][$k] ?? null;
            $lines[$date] = fmt($v, $rate);
            if ($v !== null) {
                $values[] = $v;
            }
        }
        $avg = $values ? array_sum($values) / count($values) : null;
        $lines['Media diaria ('.count($values).'/7)'] = fmt($avg, $rate);
        $lines['Día frente a media'] = delta($x, $avg, $rate);
        $sections[1][$label] = $lines;
    }
    $views = $a['screenPageViews'] ?? null;
    $prev = $b['screenPageViews'] ?? null;
    if ($prev > 0 && $views !== null && abs($views - $prev) >= $cfg['MIN_VIEWS_CHANGE'] && 100 * abs($views - $prev) / $prev >= $cfg['CHANGE_PERCENT']) {
        $alerts[] = 'Cambio de vistas frente al día anterior de '.delta($views, $prev).'.';
    }
    $topics = [];
    $i = 0;
    foreach (ranked($data['pages'], 'screenPageViews') as $r) {
        $v = $r['screenPageViews'] ?? null;
        $u = $r['activeUsers'] ?? null;
        $t = $r['userEngagementDuration'] ?? null;
        $path = $r['pagePath'];
        $sections[2][(++$i).'. '.$path] = ['Vistas' => fmt($v), 'Usuarios activos' => fmt($u), 'Segundos por usuario activo' => fmt($u > 0 && $t !== null ? $t / $u : null)];
        if ($views > 0 && $u > 0 && $v / $u >= $cfg['VIEWS_PER_USER'] && $v / $views >= $cfg['PAGE_SHARE']) {
            $pageLabel = preg_match('~/conoce-nuestro-dojo/?$~i', $path) ? 'La página del dojo' : "La página $i";
            $alerts[] = $pageLabel.' concentró ' .fmt($v / $views, true).' de las vistas, con '.fmt($v / $u).' vistas por usuario activo.';
        }
        if ($v > 0 && preg_match('/dojo|evento|torneo|seminario/i', $path)) {
            $topics[] = "Página $i con actividad de dojo o eventos ($v vistas).";
        }
    }
    foreach (['countries' => [3, 'País', 'country'], 'cities' => [3, 'Ciudad', 'city'], 'channels' => [4, 'Canal', 'sessionDefaultChannelGroup'], 'sources' => [4, 'Fuente y medio', 'sessionSourceMedium'], 'profile' => [5, 'Perfil', 'newVsReturning'], 'devices' => [5, 'Dispositivo', 'deviceCategory'], 'entries' => [5, 'Entrada', 'landingPage']] as $key => [$s,$title,$dim]) {
        $metric = $s === 3 ? 'activeUsers' : 'sessions';
        $lines = [];
        foreach (ranked($data[$key], $metric) as $r) {
            $name = $r[$dim];
            $name = ['new' => 'Nueva', 'returning' => 'Recurrente', '(not set)' => 'Desconocido', 'Unassigned' => 'Sin asignar', 'Direct' => 'Directo', 'Organic Search' => 'Búsqueda orgánica', 'Organic Social' => 'Social orgánico', 'Referral' => 'Referido'][$name] ?? $name;
            if ($key === 'cities') {
                $name .= ', '.$r['country'];
            }
            $v = $r[$metric] ?? null;
            $pct = $s === 4 && ($a['sessions'] ?? 0) > 0 && $v !== null ? ' ('.fmt($v / $a['sessions'], true).')' : '';
            $lines[(count($lines) + 1).'. '.$name] = fmt($v).$pct;
        }
        $sections[$s][$title.' · '.LABELS[$metric]] = $lines ?: ['Estado' => NA];
    }
    $sections[5]['Personas'] = ['Usuarios nuevos' => fmt($a['newUsers'] ?? null)];
    $contact = contacts($data, json_decode($cfg['EVENT_MAP'], true, 512, JSON_THROW_ON_ERROR));
    $sections[6]['Medición de contactos'] = ['Eventos clave' => fmt($a['keyEvents'] ?? null)] + $contact;
    foreach ($data['events'] as $r) {
        if (($r['keyEvents'] ?? 0) > 0) {
            $sections[6]['Detalle de eventos clave'][$r['eventName']] = fmt($r['keyEvents']);
        }
    }
    $actions = ['Verifica en GA4 que los clics de contacto y los formularios se registren una sola vez.', 'Compara las sesiones por canal con las del siguiente informe antes de ajustar la promoción.'];
    if ($sections[2]) {
        array_unshift($actions, 'Revisa en el teléfono si la página con más vistas facilita encontrar el horario y el contacto del dojo.');
    }
    $sections[7]['Señales orientativas'] = $alerts ?: ['Lectura' => 'Sin alertas calculables que superen los umbrales configurados.'];
    if ($topics) {
        $sections[7]['Contenido consultado'] = array_slice($topics, 0, 3);
    }
    $sections[7]['Acciones'] = $actions;
    $facts = [
        'evolution' => ['El '.$days[0].' se registró lo siguiente en el sitio de Master Karate Murayama. Vistas, '.fmt($views).'. Cambio frente al día anterior, '.delta($views, $prev).'.', 'La comparación diaria de Master Karate Murayama para el '.$days[0].' parte de '.fmt($prev).' vistas el día anterior y '.fmt($views).' en el periodo informado.'],
        'finding' => ['El resumen de actividad distingue usuarios activos ('.fmt($a['activeUsers'] ?? null).') y sesiones ('.fmt($a['sessions'] ?? null).'). Una persona puede volver varias veces y consultar más de una página durante su visita.'],
        'limit' => ['Los datos recientes pueden cambiar mientras Google termina de procesarlos. Con pocos usuarios, la actividad de una sola persona puede modificar mucho los porcentajes. Las vistas por sí solas no permiten saber si hubo contactos o inscripciones.', 'Conviene interpretar las diferencias con cautela. Las cifras recientes son provisionales y las muestras pequeñas pueden producir variaciones grandes. Una visita o un clic de contacto no confirman una inscripción.'],
        'action' => $actions,
        'close' => ['En el próximo informe, contrasta el resultado con la media diaria y revisa cuántos días tienen datos antes de decidir si el cambio merece seguimiento.']
    ];
    if (!isset($a['activeUsers'],$a['sessions'])) {
        $facts['finding'] = ['La información sobre usuarios o sesiones está incompleta. Consulta las secciones disponibles y comprueba la cobertura antes de comparar el alcance de las visitas.'];
    }
    if ($alerts) {
        array_unshift($facts['finding'], $alerts[0].' Esta señal merece seguimiento. Para interpretarla, conviene revisar la distribución por página y el número de usuarios activos que sustentan la comparación.');
    }
    if ($views !== null && $prev !== null) {
        $direction = $views > $prev ? 'subieron' : ($views < $prev ? 'bajaron' : 'se mantuvieron');
        $facts['evolution'][0] = "El $days[0], las vistas del sitio de Master Karate Murayama $direction de $prev a $views frente al día anterior. El cambio fue de ".delta($views, $prev).".";
        if ($views === $prev) {
            $facts['evolution'][0] = "El $days[0], el sitio de Master Karate Murayama registró $views vistas, la misma cifra que el día anterior.";
        }
    }
    if ($views === null || $prev === null) {
        $facts['evolution'] = ['La comparación de vistas está incompleta para el '.$days[0].'. El informe muestra por separado las mediciones disponibles y los periodos sin datos verificables.'];
    }
    return compact('sections', 'facts', 'alerts', 'contact');
}
