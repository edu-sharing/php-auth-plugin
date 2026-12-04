<?php
/**
 * Minimal reverse proxy for the rendering service 2 (used by index_rs2.html).
 *
 * The rendering web component sends its requests to `${render_url}/public/...`.
 * If the rendering service does not send CORS headers for your origin, the browser blocks them.
 * Setting render_url to this script (e.g. "rendering-proxy.php") routes all calls through your own origin:
 *
 *   rendering-proxy.php/public/renderdata  ->  <renderingService2.url>/public/renderdata
 *
 * The target is always the rendering service configured in the repository (or RENDERING_URL_INTERNAL),
 * so this cannot be abused as an open proxy.
 * In a real application, you would rather configure CORS on the rendering service! For demonstration only
 */
namespace EduSharingApiClient;

require_once __DIR__ . '/../vendor/autoload.php';

$privatekey = @file_get_contents(__DIR__ . '/data/private.key');
if (!$privatekey) {
    http_response_code(500);
    die('no private key');
}

$target = getenv('RENDERING_URL_INTERNAL') ?: null;
if (!$target) {
    $base   = new EduSharingHelperBase(getenv('BASE_URL_INTERNAL'), $privatekey, getenv('APP_ID') ?: 'sample-app');
    $target = $base->getRenderingServiceUrl();
}
if (!$target) {
    http_response_code(502);
    die('no rendering service 2 configured in the repository');
}
$target = rtrim($target, '/');

$path = $_SERVER['PATH_INFO'] ?? '';
if ($path === '' || $path[0] !== '/' || str_contains($path, '..')) {
    http_response_code(400);
    die('invalid path');
}
$url = $target . $path . (empty($_SERVER['QUERY_STRING']) ? '' : '?' . $_SERVER['QUERY_STRING']);

// public base of this proxy, used to rewrite redirects and cookies
$proxyPath = $_SERVER['SCRIPT_NAME'];

$forwardRequestHeaders = ['content-type', 'accept', 'accept-language', 'authorization', 'range',
    'if-none-match', 'if-modified-since', 'cookie'];
$requestHeaders = [];
foreach (getallheaders() as $name => $value) {
    if (in_array(strtolower($name), $forwardRequestHeaders, true)) {
        $requestHeaders[] = $name . ': ' . $value;
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$curl   = curl_init($url);
curl_setopt_array($curl, [
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $requestHeaders,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_HEADERFUNCTION => function ($curl, string $line) use ($target, $proxyPath) {
        $length = strlen($line);
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            http_response_code((int)$matches[1]);
            return $length;
        }
        $parts = explode(':', $line, 2);
        if (count($parts) !== 2) {
            return $length;
        }
        $name  = strtolower(trim($parts[0]));
        $value = trim($parts[1]);
        if (in_array($name, ['transfer-encoding', 'connection', 'keep-alive', 'content-length'], true)
            || str_starts_with($name, 'access-control-')) {
            return $length;
        }
        if ($name === 'location' && str_starts_with($value, $target)) {
            $value = $proxyPath . substr($value, strlen($target));
        }
        if ($name === 'set-cookie') {
            // bind the cookie to this proxy instead of the rendering service host
            $value = preg_replace('/;\s*domain=[^;]*/i', '', $value);
            $value = preg_replace('/;\s*path=[^;]*/i', '', $value) . '; Path=' . $proxyPath;
            header('Set-Cookie: ' . $value, false);
            return $length;
        }
        header(trim($parts[0]) . ': ' . $value);
        return $length;
    },
    // stream the body directly to the client (videos, pdfs, ...)
    CURLOPT_WRITEFUNCTION  => function ($curl, string $data) {
        echo $data;
        flush();
        return strlen($data);
    },
]);
if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
    curl_setopt($curl, CURLOPT_POSTFIELDS, file_get_contents('php://input'));
}
if ($method === 'HEAD') {
    curl_setopt($curl, CURLOPT_NOBODY, true);
}
if (!curl_exec($curl)) {
    if (!headers_sent()) {
        http_response_code(502);
        header('Content-Type: text/plain');
    }
    echo 'rendering proxy error: ' . curl_error($curl);
}
