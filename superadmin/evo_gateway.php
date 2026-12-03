<?php

/**
 * ARA EVOLUTION GATEWAY — PROXY HTTPS AISLADO PARA APPS DE TERCEROS
 *
 * Permite que apps externas (n8n, Make, Chatwoot, sistemas propios, CRM externos)
 * usen su propia instancia en Contabo sin exponer el VPS 2 ni la Global API Key.
 *
 * Uso:
 *   Base URL : https://ara.lyberate.app/evo
 *   Header   : apikey: aragw_xxxxxxxxxxxxxxxx
 *   Ejemplo  : POST https://ara.lyberate.app/evo/message/sendText/ext_mi_app
 */

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/meta.php';
require_once __DIR__ . '/lib/crm.php';

function gwJsonError($code, $message, $extra = [])
{
    http_response_code($code);
    saSendSecurityHeaders(true);
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: apikey, x-api-key, authorization, content-type, accept');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
    echo json_encode(array_merge(['error' => $message, 'status' => $code], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function gwIpInCidr($ip, $cidr)
{
    if (strpos($cidr, '/') === false) {
        return strcasecmp($ip, $cidr) === 0;
    }
    [$subnet, $mask] = explode('/', $cidr, 2);
    $ipBin  = @inet_pton($ip);
    $subBin = @inet_pton($subnet);
    if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
        return false;
    }
    $bits = intval($mask);
    $maxBits = strlen($ipBin) * 8;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    $rem   = $bits % 8;
    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
        return false;
    }
    if ($rem > 0) {
        $maskByte = (0xFF << (8 - $rem)) & 0xFF;
        if ((ord($ipBin[$bytes]) & $maskByte) !== (ord($subBin[$bytes]) & $maskByte)) {
            return false;
        }
    }
    return true;
}

function gwCheckAppIp($clientIp, $allowedCsv)
{
    $list = array_filter(array_map('trim', explode(',', (string)$allowedCsv)), static function ($v) {
        return $v !== '';
    });
    if (empty($list)) {
        return true;
    }
    foreach ($list as $rule) {
        if (gwIpInCidr($clientIp, $rule)) {
            return true;
        }
    }
    return false;
}

function gwCheckRateLimit($appId, $rpmLimit)
{
    $limit = intval($rpmLimit);
    if ($limit <= 0) {
        return [true, 0];
    }
    $file = rtrim(sys_get_temp_dir(), '/\\') . '/ara_evo_gw_rl_' . intval($appId) . '.json';
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        return [true, 0];
    }
    @flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $data = is_string($raw) && $raw !== '' ? @json_decode($raw, true) : null;
    $minuteBucket = intval(floor(time() / 60));
    if (!is_array($data) || intval($data['bucket'] ?? 0) !== $minuteBucket) {
        $data = ['bucket' => $minuteBucket, 'count' => 0];
    }
    $allowed = ($data['count'] < $limit);
    if ($allowed) {
        $data['count']++;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($data));
        fflush($fh);
    }
    @flock($fh, LOCK_UN);
    @fclose($fh);

    $retryAfter = max(1, 60 - (time() % 60));
    return [$allowed, $retryAfter];
}

function gwExtractApiKey()
{
    if (!empty($_SERVER['HTTP_APIKEY'])) {
        return trim((string)$_SERVER['HTTP_APIKEY']);
    }
    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        return trim((string)$_SERVER['HTTP_X_API_KEY']);
    }
    $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if ($auth !== '' && stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    if (!empty($_GET['apikey'])) {
        return trim((string)$_GET['apikey']);
    }
    return '';
}

function gwExtractRoutePath()
{
    $route = '';
    if (isset($_GET['_route'])) {
        $route = (string)$_GET['_route'];
    } elseif (!empty($_SERVER['PATH_INFO'])) {
        $route = (string)$_SERVER['PATH_INFO'];
    } else {
        $uriPath = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        if (strpos($uriPath, '/evo_gateway.php') === 0) {
            $route = substr($uriPath, strlen('/evo_gateway.php'));
        } elseif ($uriPath === '/evo' || strpos($uriPath, '/evo/') === 0) {
            $route = substr($uriPath, strlen('/evo'));
        }
    }

    $route = rawurldecode($route);
    if (strpos($route, "\0") !== false || strpos($route, '\\') !== false || strpos($route, '..') !== false) {
        gwJsonError(400, 'Ruta inválida.');
    }

    $segments = array_values(array_filter(explode('/', trim($route, '/')), static function ($seg) {
        return $seg !== '';
    }));
    return $segments;
}

// Preflight CORS
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: apikey, x-api-key, authorization, content-type, accept');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
    header('Access-Control-Max-Age: 86400');
    exit;
}

if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], true)) {
    gwJsonError(405, 'Método HTTP no permitido.');
}

// 1. Autenticación por Gateway Key
$apiKey = gwExtractApiKey();
if ($apiKey === '') {
    gwJsonError(401, 'Falta header apikey de Gateway.');
}

$app = saGetExternalAppByGatewayKey($apiKey);
if (!$app) {
    gwJsonError(401, 'Gateway API Key inválida.');
}

if (($app['status'] ?? '') !== 'active') {
    gwJsonError(403, 'Esta app externa se encuentra suspendida en ARA Super-Admin.');
}

// 2. Filtro opcional por IP permitida
$clientIp = saGetClientIp();
if (!gwCheckAppIp($clientIp, $app['allowed_ips'] ?? '')) {
    gwJsonError(403, 'IP no autorizada para esta aplicación.');
}

// 3. Rate limit por minuto
[$rlOk, $retryAfter] = gwCheckRateLimit($app['id'], $app['rate_limit_rpm'] ?? 60);
if (!$rlOk) {
    header('Retry-After: ' . $retryAfter);
    gwJsonError(429, 'Límite de peticiones por minuto excedido.', ['retry_after' => $retryAfter]);
}

// 4. Validación estricta de ruta e instancia
$segments = gwExtractRoutePath();
$allowedInstance = (string)$app['evolution_instance'];

// Healthcheck autenticado en /evo o /evo/health
if (empty($segments) || (count($segments) === 1 && strtolower($segments[0]) === 'health')) {
    http_response_code(200);
    saSendSecurityHeaders(true);
    header('Access-Control-Allow-Origin: *');
    echo json_encode([
        'ok'       => true,
        'gateway'  => 'ara-evolution',
        'app'      => (string)$app['app_name'],
        'instance' => $allowedInstance,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (count($segments) < 3) {
    gwJsonError(403, 'Ruta no permitida o incompleta en el Gateway.');
}

$namespace = $segments[0];
$action    = $segments[1];
$targetInst = $segments[count($segments) - 1];

$allowedNamespaces = [
    'message', 'chat', 'group', 'label', 'business', 'call',
    'settings', 'webhook', 'chatwoot', 'typebot', 'openai',
    'dify', 'flowise', 'n8n', 'evoai', 'evolutionBot', 'instance',
];

if (!in_array($namespace, $allowedNamespaces, true)) {
    gwJsonError(403, "Endpoint '/{$namespace}/...' bloqueado en Gateway externo.");
}

if ($namespace === 'instance') {
    $safeInstanceActions = ['connectionState', 'connect', 'restart', 'presence'];
    if (count($segments) !== 3 || !in_array($action, $safeInstanceActions, true)) {
        gwJsonError(403, 'Operación administrativa de instancia bloqueada en Gateway externo.');
    }
}

if (!hash_equals($allowedInstance, $targetInst)) {
    gwJsonError(403, 'Esta API Key no tiene permiso sobre la instancia solicitada.');
}

// 5. Reenvío transparente vía WireGuard hacia Contabo Evolution API
$cfg = saLoadCrmConfig();
$evoBaseUrl = rtrim((string)$cfg['evolution_base_url'], '/');
$evoGlobalKey = (string)$cfg['evolution_global_apikey'];
if ($evoBaseUrl === '' || $evoGlobalKey === '') {
    gwJsonError(503, 'Evolution API no está configurado en el servidor.');
}

$targetPath = '/' . implode('/', array_map('rawurlencode', $segments));
$fwdQuery = $_GET;
unset($fwdQuery['_route'], $fwdQuery['apikey']);
$targetUrl = $evoBaseUrl . $targetPath . (!empty($fwdQuery) ? '?' . http_build_query($fwdQuery) : '');

$ch = curl_init($targetUrl);
$headers = [
    'apikey: ' . $evoGlobalKey,
    'Accept: ' . ($_SERVER['HTTP_ACCEPT'] ?? 'application/json'),
    'X-Forwarded-For: ' . $clientIp,
];

$opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 35,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
];

$reqContentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
$respContentType = 'application/json';
$opts[CURLOPT_HEADERFUNCTION] = static function ($curl, $headerLine) use (&$respContentType) {
    $len = strlen($headerLine);
    if (stripos($headerLine, 'Content-Type:') === 0) {
        $val = trim(substr($headerLine, strlen('Content-Type:')));
        if ($val !== '') $respContentType = $val;
    }
    return $len;
};

if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    if (stripos($reqContentType, 'multipart/form-data') !== false && (!empty($_FILES) || !empty($_POST))) {
        $postFields = $_POST;
        foreach ($_FILES as $fieldKey => $fileInfo) {
            if (is_array($fileInfo['tmp_name'] ?? null)) {
                foreach ($fileInfo['tmp_name'] as $idx => $tmpPath) {
                    if ($tmpPath !== '' && is_uploaded_file($tmpPath)) {
                        $postFields["{$fieldKey}[{$idx}]"] = new CURLFile(
                            $tmpPath,
                            $fileInfo['type'][$idx] ?? 'application/octet-stream',
                            $fileInfo['name'][$idx] ?? 'file'
                        );
                    }
                }
            } elseif (!empty($fileInfo['tmp_name']) && is_uploaded_file($fileInfo['tmp_name'])) {
                $postFields[$fieldKey] = new CURLFile(
                    $fileInfo['tmp_name'],
                    $fileInfo['type'] ?? 'application/octet-stream',
                    $fileInfo['name'] ?? 'file'
                );
            }
        }
        $opts[CURLOPT_POSTFIELDS] = $postFields;
    } else {
        $rawBody = file_get_contents('php://input');
        if ($rawBody !== false && $rawBody !== '') {
            $headers[] = 'Content-Type: ' . ($reqContentType !== '' ? $reqContentType : 'application/json');
            $opts[CURLOPT_POSTFIELDS] = $rawBody;
        } elseif ($reqContentType !== '') {
            $headers[] = 'Content-Type: ' . $reqContentType;
        }
    }
}

$opts[CURLOPT_HTTPHEADER] = $headers;
curl_setopt_array($ch, $opts);

$rawResp  = curl_exec($ch);
$httpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
$curlErr  = curl_error($ch);
curl_close($ch);

if ($rawResp === false || $curlErr !== '') {
    gwJsonError(502, 'Error de comunicación con Evolution API (' . $curlErr . ').');
}

// Registrar métrica ligera de uso
try {
    $pdo = saGetMetaPdo();
    $pdo->prepare("UPDATE crm_external_apps SET requests_count = requests_count + 1, last_used_at = ? WHERE id = ?")
        ->execute([date('Y-m-d H:i:s'), intval($app['id'])]);
} catch (Throwable $ignored) {
}

http_response_code($httpCode ?: 200);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: apikey, x-api-key, authorization, content-type, accept');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Content-Type: ' . $respContentType);
echo $rawResp;
