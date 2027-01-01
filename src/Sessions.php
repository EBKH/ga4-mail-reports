<?php

const PAGE_SESSION_LIMIT = 10;

function sessionClient($cfg)
{
    $key = json_decode(secret($cfg['GA4_KEY']), true, 512, JSON_THROW_ON_ERROR);
    $token = accessToken($key, 'httpJson', 'https://www.googleapis.com/auth/bigquery.readonly');
    $url = 'https://bigquery.googleapis.com/bigquery/v2/projects/'.$cfg['BIGQUERY_PROJECT'];
    return fn ($path, $body = null) => httpJson($url.$path, ['Authorization: Bearer '.$token, 'Content-Type: application/json'], $body, 1);
}

function sessionTable($client, $dataset, DateTimeImmutable $date)
{
    foreach (['events_', 'events_intraday_'] as $prefix) {
        $name = $prefix.$date->format('Ymd');
        try {
            $table = $client("/datasets/$dataset/tables/$name");
            $fields = array_column($table['schema']['fields'] ?? [], 'name');
            $batch = array_map(fn ($field) => in_array($field, $fields, true) ? $field : "CAST(NULL AS INT64) AS $field", ['batch_page_id', 'batch_ordering_id', 'batch_event_index']);
            return ['name' => $name, 'daily' => $prefix === 'events_', 'batch' => implode(', ', $batch)];
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'http_404') {
                throw $error;
            }
        }
    }
    return null;
}

function sessionSql($tables, $namespace)
{
    $sources = implode("\nUNION ALL\n", array_map(fn ($table) =>
        "SELECT event_date, event_name, event_timestamp, event_bundle_sequence_id, {$table['batch']},\n"
        ."  user_pseudo_id, event_params, device.web_info.hostname AS hostname\n"
        ."FROM `$namespace.{$table['name']}` WHERE platform = 'WEB'", $tables));
    return "WITH source AS (\n$sources\n),\n".<<<'SQL'
parameters AS (
  SELECT *,
    (SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id' LIMIT 1) AS sid,
    (SELECT value.string_value FROM UNNEST(event_params) WHERE key = 'page_location' LIMIT 1) AS url,
    (SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'engagement_time_msec' LIMIT 1) AS elapsed,
    (SELECT MAX(COALESCE(value.int_value, SAFE_CAST(value.string_value AS INT64)))
     FROM UNNEST(event_params) WHERE key IN ('session_engaged', 'is_engaged_session_event')) AS engaged
  FROM source
),
events AS (
  SELECT event_date, event_name, event_timestamp, event_bundle_sequence_id, batch_page_id,
    batch_ordering_id, batch_event_index, NULLIF(user_pseudo_id, '') AS uid, NULLIF(sid, 0) AS sid,
    CASE WHEN REGEXP_CONTAINS(url, r'(?i)^https?://')
      THEN COALESCE(REGEXP_EXTRACT(url, r'(?i)^https?://[^/?#]+(/[^?#]*)'), '/') END AS path,
    IF(elapsed >= 0, elapsed, NULL) AS elapsed, engaged
  FROM parameters
  WHERE LOWER(COALESCE(NET.HOST(url), hostname)) IN UNNEST(@hosts)
),
page_visits AS (
  SELECT path, uid, sid, COUNT(*) AS views
  FROM events
  WHERE event_date = @day AND event_name = 'page_view' AND path IS NOT NULL
  GROUP BY path, uid, sid
),
pages AS (
  SELECT path, SUM(views) AS views, COUNTIF(uid IS NOT NULL AND sid IS NOT NULL) AS sessions,
    SUM(IF(uid IS NULL OR sid IS NULL, views, 0)) AS unlinked
  FROM page_visits GROUP BY path
),
eligible AS (
  SELECT v.path, v.uid, v.sid
  FROM page_visits AS v JOIN pages AS p USING (path)
  WHERE p.unlinked = 0 AND p.sessions BETWEEN 1 AND @detail_limit
),
detail_sessions AS (SELECT DISTINCT uid, sid FROM eligible),
started AS (
  SELECT DISTINCT uid, sid FROM events
  WHERE event_date = @day AND event_name = 'session_start' AND uid IS NOT NULL AND sid IS NOT NULL
),
selected AS (SELECT * FROM detail_sessions UNION DISTINCT SELECT * FROM started),
session_events AS (
  SELECT e.*,
    COUNTIF(event_name = 'page_view' AND (batch_page_id IS NULL OR batch_ordering_id IS NULL OR batch_event_index IS NULL))
      OVER (PARTITION BY uid, sid) AS views_without_batch
  FROM events AS e JOIN selected USING (uid, sid)
),
summaries AS (
  SELECT uid, sid, MIN(event_timestamp) AS first_event,
    ARRAY_AGG(IF(event_name = 'page_view', COALESCE(path, 'Página desconocida'), NULL) IGNORE NULLS
      ORDER BY IF(views_without_batch = 0, batch_page_id, NULL), IF(views_without_batch = 0, batch_ordering_id, NULL),
        IF(views_without_batch = 0, batch_event_index, NULL), event_timestamp, event_bundle_sequence_id,
        batch_page_id, batch_ordering_id, batch_event_index) AS route,
    SUM(elapsed) AS total_ms,
    COUNTIF(engaged = 1) > 0 AS interacted,
    COUNTIF(engaged = 0) > 0 AS has_zero,
    NOT LOGICAL_OR(event_name = 'session_start')
      OR TIMESTAMP_ADD(TIMESTAMP_MICROS(MAX(event_timestamp)), INTERVAL 8 HOUR) > TIMESTAMP(@observed_until) AS partial
  FROM session_events GROUP BY uid, sid
),
numbered AS (
  SELECT *, ROW_NUMBER() OVER (ORDER BY first_event, uid, sid) AS number
  FROM summaries JOIN detail_sessions USING (uid, sid)
),
page_times AS (
  SELECT path, uid, sid, SUM(elapsed) AS page_ms FROM session_events GROUP BY path, uid, sid
),
details AS (
  SELECT e.path, ARRAY_AGG(STRUCT(
    s.number, s.route, t.page_ms, s.total_ms, s.partial,
    CASE WHEN s.interacted THEN 'engaged' WHEN s.has_zero AND NOT s.partial THEN 'bounce' ELSE 'unknown' END AS state
  ) ORDER BY s.number) AS session_rows
  FROM eligible AS e JOIN numbered AS s USING (uid, sid) LEFT JOIN page_times AS t USING (path, uid, sid)
  GROUP BY e.path
),
entry_paths AS (
  SELECT route[SAFE_OFFSET(0)] AS entry, partial,
    (SELECT page FROM UNNEST(route) AS page WITH OFFSET AS step
     WHERE step > 0 AND page != route[SAFE_OFFSET(0)] ORDER BY step LIMIT 1) AS next_path
  FROM summaries JOIN started USING (uid, sid)
  WHERE ARRAY_LENGTH(route) > 0
),
flows AS (
  SELECT entry, next_path, next_path IS NULL AND partial AS incomplete, COUNT(*) AS sessions
  FROM entry_paths GROUP BY entry, next_path, incomplete
)
SELECT TO_JSON_STRING(STRUCT(p.path, p.views, p.sessions, p.unlinked, IFNULL(d.session_rows, []) AS detail)) AS page
FROM pages AS p LEFT JOIN details AS d USING (path)
UNION ALL
SELECT TO_JSON_STRING(STRUCT(entry, next_path AS `following`, incomplete, sessions)) FROM flows
SQL;
}

function readSessionPages($client, $body)
{
    $result = $client('/queries', $body);
    $job = $result['jobReference']['jobId'] ?? '';
    $location = $result['jobReference']['location'] ?? $body['location'];
    $pages = [];
    $flows = [];
    $seen = [];
    do {
        $complete = ($result['jobComplete'] ?? false) === true;
        requireOK(empty($result['errors']), 'session_query');
        foreach ($result['rows'] ?? [] as $record) {
            $row = json_decode($record['f'][0]['v'] ?? '', true, 512, JSON_THROW_ON_ERROR);
            if (isset($row['entry'])) {
                requireOK(is_string($row['entry']) && array_key_exists('following', $row)
                    && ($row['following'] === null || is_string($row['following']))
                    && is_bool($row['incomplete'] ?? null) && is_int($row['sessions'] ?? null) && $row['sessions'] > 0, 'session_query');
                $flows[] = ['entry' => clean($row['entry']), 'following' => $row['following'] === null ? null : clean($row['following']),
                    'incomplete' => $row['incomplete'], 'sessions' => $row['sessions']];
                continue;
            }
            requireOK(is_string($row['path'] ?? null) && str_starts_with($row['path'], '/')
                && is_int($row['views'] ?? null) && $row['views'] > 0
                && is_int($row['sessions'] ?? null) && $row['sessions'] >= 0 && $row['sessions'] <= $row['views']
                && is_int($row['unlinked'] ?? null) && $row['unlinked'] >= 0 && $row['unlinked'] <= $row['views']
                && is_array($row['detail'] ?? null) && array_is_list($row['detail']) && count($row['detail']) <= PAGE_SESSION_LIMIT, 'session_query');
            $path = clean($row['path']);
            foreach ($row['detail'] as &$detail) {
                requireOK(is_int($detail['number'] ?? null) && $detail['number'] > 0
                    && is_bool($detail['partial'] ?? null) && is_array($detail['route'] ?? null) && $detail['route']
                    && !array_filter($detail['route'], fn ($value) => !is_string($value))
                    && in_array($detail['state'] ?? null, ['engaged', 'bounce', 'unknown'], true), 'session_query');
                foreach (['page_ms', 'total_ms'] as $field) {
                    requireOK(array_key_exists($field, $detail) && ($detail[$field] === null || (is_int($detail[$field]) && $detail[$field] >= 0)), 'session_query');
                }
                $detail['route'] = array_map('clean', $detail['route']);
            }
            unset($detail, $row['path']);
            // Do not merge different original paths collapsed by the report's privacy filter.
            $pages[$path] = array_key_exists($path, $pages) ? null : $row;
        }
        $token = $result['pageToken'] ?? '';
        if ($complete && $token === '') {
            return compact('pages', 'flows');
        }
        // A repeated cursor or a job still pending after its next poll is unavailable for this run.
        requireOK($job !== '' && !isset($seen[$token]), 'session_query');
        $seen[$token] = true;
        $params = ['location' => $location, 'timeoutMs' => '10000'];
        if ($token !== '') {
            $params['pageToken'] = $token;
        }
        $result = $client('/queries/'.rawurlencode($job).'?'.http_build_query($params));
    } while (true);
}

function sessionCoverage($export, $views)
{
    return $export !== null && is_numeric($views) && $views > 0 && $export['views'] === (int)$views
        && $export['unlinked'] === 0 && $export['sessions'] > 0
        && ($export['sessions'] > PAGE_SESSION_LIMIT || count($export['detail']) === $export['sessions']);
}

function fetchSessionPages($cfg, $day, $client = null)
{
    $client ??= sessionClient($cfg);
    $dataset = 'analytics_'.$cfg['GA4_PROPERTY_ID'];
    $date = new DateTimeImmutable($day, new DateTimeZone($cfg['GA4_REPORT_TZ']));
    $table = sessionTable($client, $dataset, $date);
    requireOK($table !== null, 'session_export_missing');
    $yesterday = sessionTable($client, $dataset, $date->modify('-1 day'));
    $nextDay = $date->modify('+1 day');
    $tomorrow = sessionTable($client, $dataset, $nextDay);
    $lastDate = $tomorrow ? $nextDay : $date;
    $lastTable = $tomorrow ?? $table;
    $end = $lastDate->modify('+1 day');
    if (!$lastTable['daily']) {
        $end = min($end, new DateTimeImmutable('now', $date->getTimezone()));
    }
    $parameter = fn ($name, $type, $value) => ['name' => $name, 'parameterType' => ['type' => $type], 'parameterValue' => ['value' => $value]];
    return readSessionPages($client, [
        'query' => sessionSql(array_filter([$yesterday, $table, $tomorrow]), $cfg['BIGQUERY_PROJECT'].'.'.$dataset),
        'useLegacySql' => false,
        'location' => $cfg['BIGQUERY_LOCATION'],
        'maximumBytesBilled' => $cfg['BIGQUERY_MAX_BYTES_BILLED'],
        'timeoutMs' => 10000,
        'parameterMode' => 'NAMED',
        'queryParameters' => [
            $parameter('day', 'STRING', $date->format('Ymd')),
            $parameter('observed_until', 'STRING', $end->format(DATE_ATOM)),
            $parameter('detail_limit', 'INT64', (string)PAGE_SESSION_LIMIT),
            ['name' => 'hosts', 'parameterType' => ['type' => 'ARRAY', 'arrayType' => ['type' => 'STRING']],
                'parameterValue' => ['arrayValues' => array_map(fn ($host) => ['value' => $host], $cfg['GA4_ALLOWED_HOSTS'])]],
        ],
    ]);
}
