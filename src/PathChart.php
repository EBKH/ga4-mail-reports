<?php

const PATH_CHART_CID = 'recorridos@ga4-report.local';

function pathChartData($flows)
{
    $entryCounts = $nextCounts = [];
    foreach ($flows as $flow) {
        $entry = $flow['entry'];
        $entryCounts[$entry] = ($entryCounts[$entry] ?? 0) + $flow['sessions'];
        if ($flow['following'] !== null) {
            $page = $flow['following'];
            $nextCounts[$page] = ($nextCounts[$page] ?? 0) + $flow['sessions'];
        }
    }
    ksort($entryCounts);
    ksort($nextCounts);
    arsort($entryCounts);
    arsort($nextCounts);
    $topEntries = array_slice($entryCounts, 0, 4, true);
    $topNext = array_slice($nextCounts, 0, 4, true);

    $entries = $next = $links = $withoutNext = [];
    foreach ($flows as $flow) {
        $entry = isset($topEntries[$flow['entry']]) ? $flow['entry'] : 'Otras entradas';
        $following = $flow['following'];
        $count = $flow['sessions'];
        $entries[$entry] = ($entries[$entry] ?? 0) + $count;
        if ($following === null) {
            $label = $flow['incomplete'] ? 'Recorrido parcial' : 'Sin otra página registrada';
            $withoutNext[$entry][$label] = ($withoutNext[$entry][$label] ?? 0) + $count;
            continue;
        }
        $target = isset($topNext[$following]) ? $following : 'Otras páginas';
        $next[$target] = ($next[$target] ?? 0) + $count;
        $links[$entry][$target] = ($links[$entry][$target] ?? 0) + $count;
    }
    // Keep the ranked paths first, followed by the grouped remaining paths.
    $entries = $topEntries + $entries;
    return ['total' => array_sum($entries), 'entries' => $entries, 'next' => $topNext + $next, 'links' => $links, 'withoutNext' => $withoutNext];
}

function pathChartLabel($path)
{
    return $path === '/' ? 'Inicio (/)' : $path;
}

function pathRibbon($image, $x1, $x2, $y1, $y2, $height, $color)
{
    $top = $bottom = [];
    for ($i = 0; $i <= 20; $i++) {
        $t = $i / 20;
        $x = (int)round($x1 + ($x2 - $x1) * $t);
        $y = $y1 + ($y2 - $y1) * $t * $t * (3 - 2 * $t);
        array_push($top, $x, (int)round($y));
        array_unshift($bottom, $x, (int)round($y + $height));
    }
    imagefilledpolygon($image, [...$top, ...$bottom], $color);
}

function pathChartPng($chart)
{
    if (!function_exists('imagepng') || !$chart['total']) {
        return null;
    }
    $scale = 164 / $chart['total'];
    $top = 48;
    $gap = 27;
    $width = 620;
    $height = $top + 164 + $gap * (max(count($chart['entries']), count($chart['next'])) - 1) + 24;
    $image = imagecreatetruecolor($width, $height);
    $white = imagecolorallocate($image, 255, 255, 255);
    $ink = imagecolorallocate($image, 22, 43, 64);
    $blue = imagecolorallocate($image, 32, 80, 128);
    $colors = [];
    foreach ([[84, 145, 204], [44, 144, 126], [149, 110, 173], [191, 132, 60], [103, 132, 159]] as [$r, $g, $b]) {
        $colors[] = [imagecolorallocate($image, $r, $g, $b), imagecolorallocatealpha($image, $r, $g, $b, 91)];
    }
    imagefill($image, 0, 0, $white);
    imageantialias($image, true);

    $position = function ($counts) use ($top, $scale, $gap) {
        $y = $top;
        $positions = [];
        foreach ($counts as $label => $count) {
            $positions[$label] = $y;
            $y += $count * $scale + $gap;
        }
        return $positions;
    };
    $entryPositions = $position($chart['entries']);
    $nextPositions = $position($chart['next']);
    $nextOffsets = $nextPositions;
    $startY = $top;
    $entryColors = array_combine(array_keys($chart['entries']), array_slice($colors, 0, count($chart['entries'])));
    foreach ($chart['entries'] as $entry => $count) {
        $entryY = $entryPositions[$entry];
        $ribbonColor = $entryColors[$entry][1];
        pathRibbon($image, 24, 188, $startY, $entryY, $count * $scale, $ribbonColor);
        $startY += $count * $scale;
        foreach ($chart['next'] as $target => $_) {
            $n = $chart['links'][$entry][$target] ?? 0;
            if ($n > 0) {
                $bandHeight = $n * $scale;
                pathRibbon($image, 197, 410, $entryY, $nextOffsets[$target], $bandHeight, $ribbonColor);
                $entryY += $bandHeight;
                $nextOffsets[$target] += $bandHeight;
            }
        }
    }
    $drawNode = function ($x, $y, $count, $label, $color, $limit) use ($image, $white, $ink, $scale) {
        $top = (int)round($y);
        $bottom = max($top, (int)round($y + $count * $scale) - 1);
        imagefilledrectangle($image, $x, $top, $x + 8, $bottom, $color);
        $name = mb_convert_encoding(pathChartLabel($label), 'ISO-8859-1', 'UTF-8');
        $suffix = "  $count";
        $maxName = $limit - strlen($suffix);
        if (strlen($name) > $maxName) {
            $name = substr($name, 0, $maxName - 3).'...';
        }
        $text = $name.$suffix;
        $left = $x + 13;
        imagefilledrectangle($image, $left - 2, $top, $left + imagefontwidth(4) * strlen($text) + 2, $top + 15, $white);
        imagestring($image, 4, $left, $top, $text, $ink);
    };
    imagestring($image, 5, 15, 18, "Inicio de sesi\xf3n", $ink);
    imagestring($image, 5, 188, 18, "Primera p\xe1gina", $ink);
    imagestring($image, 5, 410, 18, "Siguiente p\xe1gina", $ink);
    $drawNode(15, $top, $chart['total'], 'Sesiones', $blue, 18);
    foreach ($chart['entries'] as $entry => $count) {
        $drawNode(188, $entryPositions[$entry], $count, $entry, $entryColors[$entry][0], 24);
    }
    foreach ($chart['next'] as $target => $count) {
        $drawNode(410, $nextPositions[$target], $count, $target, $blue, 24);
    }

    ob_start();
    try {
        return imagepng($image) ? base64_encode(ob_get_contents()) : null;
    } finally {
        ob_end_clean();
    }
}
