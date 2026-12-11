<?php

function geminiComparisons($data, $findings)
{
    requireOK(is_array($findings) && array_is_list($findings) && count($findings) === 2);
    $sentences = [];
    $seen = [];
    foreach ($findings as $finding) {
        requireOK(is_array($finding) && count($finding) === 3);
        $metric = $finding['metric'] ?? '';
        $reference = $finding['reference'] ?? '';
        requireOK(is_string($metric) && isset(LABELS[$metric]) &&
            in_array($reference, ['previous', 'history'], true));
        requireOK(!isset($seen[$metric][$reference]));
        $seen[$metric][$reference] = true;

        $current = $data['total'][0][$metric] ?? null;
        $values = $reference === 'previous'
            ? array_column($data['previous'], $metric)
            : array_column($data['history'], $metric);
        requireOK(is_int($current) || is_float($current));
        requireOK($values !== [] && count(array_filter($values, 'is_numeric')) === count($values));
        $baseline = array_sum($values) / count($values);
        // Ignore rounding noise from summing and averaging GA4 values.
        $tolerance = 8 * PHP_FLOAT_EPSILON * max(abs($current), abs($baseline));
        $direction = abs($current - $baseline) <= $tolerance ? 0 : ($current <=> $baseline);
        requireOK(($finding['direction'] ?? null) === [-1 => 'lower', 'equal', 'higher'][$direction]);
        $rate = $metric === 'engagementRate';
        $label = $reference === 'previous'
            ? 'el día anterior'
            : 'la media de los '.count($values).' días de referencia con datos';
        $sentences[] = LABELS[$metric].': '.fmt($current, $rate).' frente a '.fmt($baseline, $rate).' en '.$label.'.';
    }
    return implode(' ', $sentences);
}

// Call after validating the comparisons. Suggestions use only their verified metric names.
function geminiRecommendation(array $findings): string
{
    $first = LABELS[$findings[0]['metric']];
    $second = LABELS[$findings[1]['metric']];
    if ($first === $second) {
        return "Sigue la métrica «{$first}» en los próximos informes y contrástala con el día anterior y con la media de referencia. Si esas comparaciones apuntan en sentidos distintos, revisa la serie diaria para ver si el último día fue excepcional o si la diferencia se mantiene.";
    }
    return "Sigue las métricas «{$first}» y «{$second}» en los próximos informes y compáralas con un mismo periodo de referencia. Así podrás comprobar si el patrón persiste o si depende del periodo elegido. Revisa la cobertura de ambas métricas antes de atribuir las diferencias a una causa.";
}

function executiveIntroduction(array $paragraphs): string
{
    $text = implode("\n\n", $paragraphs);
    $count = preg_match_all('/[\p{L}\p{N}]+(?:[-’][\p{L}\p{N}]+)*/u', $text);
    requireOK($count >= 100 && $count <= 180);
    return $text;
}

// The model analyzes aggregates. The application renders the verified numeric summary.
function introduction($data, $model, $cfg, $request = 'httpJson')
{
    $facts = $model['facts'];
    $fallback = [implode("\n\n", array_column(array_values($facts), 0)), 'Análisis automático sin IA'];
    if ($cfg['GEMINI_FREE_CONFIRMED'] !== 'yes') {
        return $fallback;
    }
    try {
        $id = $cfg['GEMINI_MODEL'];
        requireOK(preg_match('/^gemini-[a-z0-9.-]+$/D', $id));
        $key = secret($cfg['GEMINI_KEY_FILE']);
        requireOK(preg_match('/^[\w.-]+$/D', $key));
        $claimFields = [
            'metric' => ['type' => 'STRING', 'enum' => array_keys(LABELS)],
            'reference' => ['type' => 'STRING', 'enum' => ['previous', 'history']],
            'direction' => ['type' => 'STRING', 'enum' => ['lower', 'equal', 'higher']],
        ];
        $schema = ['findings' => [
            'type' => 'ARRAY', 'minItems' => 2, 'maxItems' => 2,
            'items' => ['type' => 'OBJECT', 'properties' => $claimFields, 'required' => array_keys($claimFields)],
        ]];
        $prompt = 'Analiza los agregados de GA4 para detectar dos comparaciones que juntas revelen un patrón útil. Elige libremente las métricas y las referencias disponibles. Compara el día actual con previous o con la media aritmética de los días medidos en history. Considera iguales las diferencias debidas solo al redondeo de punto flotante. Omite métricas ausentes. Devuelve cada comparación con metric, reference y direction. No devuelvas prosa, causas, conversiones ni otros campos.';
        $summary = [
            'date' => $data['days'][0],
            'total' => $data['total'][0] ?? [],
            'previous' => $data['previous'][0] ?? [],
            'history' => $data['history'],
            'coverage' => $data['status'],
        ];
        // Reduce untrusted dimensions to a fixed vocabulary or anonymous ranks.
        foreach (['pages' => 'pagePath', 'channels' => 'sessionDefaultChannelGroup', 'countries' => 'country'] as $group => $dim) {
            $metric = ['pages' => 'screenPageViews', 'channels' => 'sessions', 'countries' => 'activeUsers'][$group];
            foreach (array_slice(ranked($data[$group], $metric), 0, 3) as $row) {
                $label = match($group) {
                    'pages' => preg_match('/dojo/i', $row[$dim]) ? 'dojo' : (preg_match('/evento|torneo|seminario/i', $row[$dim]) ? 'evento' : 'otra'),
                    'channels' => in_array($row[$dim], ['Direct', 'Organic Search', 'Organic Social', 'Referral', 'Paid Search'], true) ? $row[$dim] : 'otro',
                    default => 'país por posición'
                };
                $measurements = array_intersect_key($row, array_flip($group === 'pages' ? [$metric, 'activeUsers'] : [$metric]));
                $summary[$group][] = ['label' => $label] + array_filter($measurements, 'is_numeric');
            }
        }
        $body = [
            'contents' => [['parts' => [['text' => $prompt."\n".json($summary)]]]],
            'generationConfig' => [
                'maxOutputTokens' => (int)$cfg['GEMINI_TOKENS'],
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => $schema,
                    'required' => array_keys($schema),
                ],
            ],
        ];
        $r = $request(
            "https://generativelanguage.googleapis.com/v1beta/models/$id:generateContent",
            ['Content-Type: application/json', 'x-goog-api-key: '.$key],
            $body, 3, (int)$cfg['GEMINI_TIMEOUT'], [503]
        );
        $candidate = $r['candidates'][0];
        requireOK($candidate['finishReason'] === 'STOP');
        $answer = json_decode($candidate['content']['parts'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        requireOK(is_array($answer) && array_keys($answer) === ['findings']);
        $comparisons = geminiComparisons($data, $answer['findings']);
        $intro = executiveIntroduction([
            $facts['evolution'][0],
            $comparisons,
            $facts['limit'][0],
            geminiRecommendation($answer['findings']),
        ]);
        return [$intro, 'Análisis con Gemini'];
    } catch (Throwable $e) {
        $reason = preg_match('/^(http_[0-9]{1,3}|private_file)$/D', $e->getMessage())
            ? $e->getMessage() : 'invalid_response';
        return [...$fallback, $reason];
    }
}


function checkGemini($cfg, $request = 'httpJson')
{
    $id = $cfg['GEMINI_MODEL'];
    requireOK(preg_match('/^gemini-[a-z0-9.-]+$/D', $id), 'model');
    $key = secret($cfg['GEMINI_KEY_FILE']);
    requireOK(preg_match('/^[\w.-]+$/D', $key), 'private_file');
    $model = $request('https://generativelanguage.googleapis.com/v1beta/models/'.$id,
        ['x-goog-api-key: '.$key], null, 1, (int)$cfg['GEMINI_TIMEOUT']);
    requireOK(($model['name'] ?? '') === 'models/'.$id &&
        in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true), 'model');
    return $id;
}
