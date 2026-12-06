<?php

const CORE = ['screenPageViews', 'activeUsers', 'sessions', 'engagementRate'];
const QUERIES = [
    'total' => [[], [...CORE, 'newUsers', 'keyEvents']],
    'history' => [['date'], CORE],
    'pages' => [['pagePath'], ['screenPageViews', 'activeUsers', 'userEngagementDuration']],
    'countries' => [['country'], ['activeUsers']],
    'cities' => [['country', 'city'], ['activeUsers']],
    'channels' => [['sessionDefaultChannelGroup'], ['sessions']],
    'sources' => [['sessionSourceMedium'], ['sessions']],
    'profile' => [['newVsReturning'], ['sessions']],
    'devices' => [['deviceCategory'], ['sessions']],
    'entries' => [['landingPage'], ['sessions']],
    'events' => [['eventName'], ['eventCount', 'keyEvents']],
    'links' => [['eventName', 'linkUrl'], ['eventCount']]
];
const HOSTS = ['masterkaratemurayama.com', 'www.masterkaratemurayama.com'];
function period($date, $tz, $now = null)
{
    $zone = new DateTimeZone($tz);
    $d = $date === null ? ($now ?? new DateTimeImmutable())->setTimezone($zone)->modify('-1 day') : new DateTimeImmutable($date, $zone);
    requireOK($date === null || $d->format('Y-m-d') === $date, 'date');
    return array_map(fn ($i) => $d->modify("-$i days")->format('Y-m-d'), range(0, 7));
}
function destination($url)
{
    if (preg_match('/^tel:\+?[0-9 ().-]+$/i', $url)) {
        return 'phone';
    }
    if (!in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true)) {
        return 'other';
    }
    return in_array(strtolower(parse_url($url, PHP_URL_HOST) ?? ''), ['wa.me', 'api.whatsapp.com', 'web.whatsapp.com', 'whatsapp.com'], true) ? 'whatsapp' : 'other';
}
function clean($v)
{
    $v = preg_split('/[?#]/', rawurldecode($v))[0];
    return preg_replace('/[^\s\/]*@[^\s\/]+|\+?\d[\d ().-]{6,}\d|[\x00-\x1F]/u', '[privado]', $v) ?: 'Desconocido';
}
function readPages($api, $body, $tz, &$warnings)
{
    $rows = [];
    $count = null;
    $seen = [];
    do {
        $r = $api(':runReport', $body + ['limit' => '10000', 'offset' => (string)count($rows)]);
        $meta = $r['metadata'] ?? [];
        requireOK(($meta['timeZone'] ?? null) === $tz, 'timezone');
        foreach (['subjectToThresholding', 'dataLossFromOtherRow', 'samplingMetadatas', 'dataTruncationReasons', 'schemaRestrictionResponse'] as $flag) {
            if (!empty($meta[$flag])) {
                $warnings[$flag] = true;
            }
        }
        $n = $r['rowCount'] ?? 0;
        requireOK($count === null || $count === $n, 'pagination');
        $count = $n;
        $batch = $r['rows'] ?? [];
        requireOK($batch || !$count, 'pagination');
        foreach ($batch as $row) {
            $out = [];
            foreach (['dimension', 'metric'] as $kind) {
                $names = array_column($r[$kind.'Headers'] ?? [], 'name');
                $values = $row[$kind.'Values'] ?? [];
                requireOK(count($values) === count($names) && !array_diff(array_column($body[$kind.'s'], 'name'), $names), 'headers');
                foreach ($names as $i => $name) {
                    $v = $values[$i]['value'] ?? null;
                    if ($kind === 'metric') {
                        requireOK(is_numeric($v) && is_finite((float)$v) && $v >= 0, 'metric');
                        $v += 0;
                    } else {
                        requireOK(is_string($v), 'dimension');
                    }
                    $out[$name] = $v;
                }
            }
            $id = json(array_intersect_key($out, array_flip(array_column($body['dimensions'], 'name'))));
            requireOK(!isset($seen[$id]), 'pagination');
            $seen[$id] = true;
            $rows[$id] = $out;
        }
        requireOK(count($rows) <= $count, 'pagination');
    } while (count($rows) < $count);
    return $rows;
}
function queryGroup($api, $catalog, $dims, $metrics, $range, $filter, $tz, &$warnings)
{
    $named = fn ($list) => array_map(fn ($n) => ['name' => $n], $list);
    $q = ['dimensions' => $named($dims), 'metrics' => $named($metrics), 'dimensionFilter' => $filter];
    try {
        requireOK(!array_diff([...$dims, 'hostName'], $catalog['dimensions']) && !array_diff($metrics, $catalog['metrics']), 'unsupported');
        $check = $api(':checkCompatibility', $q);
        foreach (['dimensionCompatibilities' => 'dimensionMetadata', 'metricCompatibilities' => 'metricMetadata'] as $group => $field) {
            foreach ($check[$group] ?? [] as $item) {
                if (in_array($item[$field]['apiName'] ?? '', [...$dims, ...$metrics, 'hostName'], true)) {
                    requireOK(($item['compatibility'] ?? '') === 'COMPATIBLE', 'unsupported');
                }
            }
        }
        $q['dateRanges'] = [$range];
        if ($dims) {
            $q['orderBys'] = array_map(fn ($d) => ['dimension' => ['dimensionName' => $d]], $dims);
        }
        return readPages($api, $q, $tz, $warnings);
    } catch (Throwable $e) {
        $reason = $e->getMessage();
        if ($reason === 'timezone' || in_array($reason, ['http_401', 'http_403'], true)) {
            throw $e;
        }
        if (count($metrics) > 1 && in_array($reason, ['unsupported', 'http_400'], true)) {
            $warnings['split'] = true;
            $merged = [];
            foreach ($metrics as $m) {
                foreach (queryGroup($api, $catalog, $dims, [$m], $range, $filter, $tz, $warnings) as $id => $row) {
                    $merged[$id] = ($merged[$id] ?? []) + $row;
                }
            }
            return $merged;
        }
        $warnings[preg_match('/^(http_\d+|unsupported|pagination|headers|metric|dimension)$/D', $reason) ? $reason : 'invalid'] = true;
        return [];
    }
}
function collectData($api, $days, $tz)
{
    $meta = $api('/metadata');
    $catalog = [];
    foreach (['dimensions', 'metrics'] as $k) {
        $catalog[$k] = array_column($meta[$k], 'apiName');
    }
    $host = ['filter' => ['fieldName' => 'hostName', 'inListFilter' => ['values' => HOSTS, 'caseSensitive' => false]]];
    $data = ['days' => $days, 'timezone' => $tz, 'status' => []];
    $any = false;
    foreach (QUERIES + ['previous' => QUERIES['total']] as $key => [$dims,$metrics]) {
        $end = $days[in_array($key, ['history', 'previous']) ? 1 : 0];
        $filter = $host;
        if ($key === 'links') {
            $filter = ['andGroup' => ['expressions' => [$host, ['filter' => ['fieldName' => 'eventName', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'click', 'caseSensitive' => true]]]]]];
        }
        $warnings = [];
        $rows = queryGroup($api, $catalog, $dims, $metrics, ['startDate' => $key === 'history' ? $days[7] : $end, 'endDate' => $end], $filter, $tz, $warnings);
        $data[$key] = [];
        foreach ($rows as $row) {
            foreach (array_diff($dims, ["date"]) as $dim) {
                $row[$dim] = $dim === 'linkUrl' ? destination($row[$dim]) : clean($row[$dim]);
            }
            $data[$key][] = $row;
        }
        $data['status'][$key] = $warnings ? implode(',', array_keys($warnings)) : ($rows ? 'ok' : 'empty');
        if (!in_array($key, ['previous', 'history']) && ($rows || !$warnings)) {
            $any = true;
        }
    }
    requireOK($any, 'ga_unavailable');
    return $data;
}
