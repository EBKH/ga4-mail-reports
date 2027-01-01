<?php

function json($v)
{
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function requireOK($ok, $reason = 'invalid')
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
function secret($path)
{
    requireOK(str_starts_with($path, '/') && is_file($path) && !(fileperms($path) & 077) && !str_starts_with(realpath($path), dirname(__DIR__).'/'), 'private_file');
    return trim(file_get_contents($path));
}
function retryRequest(callable $request, int $tries = 3, ?callable $wait = null, ?array $retryStatuses = null)
{
    for ($i = 0;;$i++) {
        [$status,$body,$after] = $request();
        if ($status === 200) {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        }
        $delay = max(2 ** $i, is_numeric($after) ? (int)$after : strtotime($after ?: 'now') - time());
        if ($i + 1 >= $tries || !($retryStatuses === null ? ($status === 429 || $status >= 500) : in_array($status, $retryStatuses, true)) || $delay > 30) {
            throw new RuntimeException("http_$status");
        }
        ($wait ?? 'sleep')($delay);
    }
}
function httpJson($url, $headers, $payload = null, $tries = 3, $timeout = 25, ?array $retryStatuses = null)
{
    return retryRequest(function () use ($url, $headers, $payload, $timeout) {
        $after = '';
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => $timeout, CURLOPT_HEADERFUNCTION => function ($h, $line) use (&$after) {
            if (stripos($line, 'Retry-After:') === 0) {
                $after = trim(substr($line, 12));
            }
            return strlen($line);
        }]);
        if ($payload !== null) {
            curl_setopt($h, CURLOPT_POSTFIELDS, is_string($payload) ? $payload : json($payload));
        }
        $body = curl_exec($h);
        return [curl_getinfo($h, CURLINFO_RESPONSE_CODE), $body, $after];
    }, $tries, null, $retryStatuses);
}
function b64url($s)
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}
function accessToken($key, $request = 'httpJson', $scope = 'https://www.googleapis.com/auth/analytics.readonly')
{
    requireOK(($key['type'] ?? '') === 'service_account', 'service_account');
    $url = 'https://oauth2.googleapis.com/token';
    $now = time();
    $claims = ['iss' => $key['client_email'], 'scope' => $scope, 'aud' => $url, 'iat' => $now, 'exp' => $now + 3500];
    $jwt = b64url(json(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.b64url(json($claims));
    requireOK(openssl_sign($jwt, $sig, $key['private_key'], OPENSSL_ALGO_SHA256), 'signature');
    $r = $request($url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt.'.'.b64url($sig)]));
    requireOK(!empty($r['access_token']), 'token');
    return $r['access_token'];
}
function gaClient($cfg)
{
    $token = accessToken(json_decode(secret($cfg['GA4_KEY']), true, 512, JSON_THROW_ON_ERROR));
    return fn ($suffix, $body = null) => httpJson('https://analyticsdata.googleapis.com/v1beta/properties/'.$cfg['GA4_PROPERTY_ID'].$suffix, ['Authorization: Bearer '.$token, 'Content-Type: application/json'], $body);
}
