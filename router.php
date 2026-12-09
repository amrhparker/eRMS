<?php
// Local PHP development server only.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$path = str_replace('\\', '/', $path);
if (preg_match('~(?:^|/)(?:config|data|vendor|includes)(?:/|$)|(?:^|/)(?:import(?:_test)?\.php|router\.php|composer\.(?:json|lock)|README\.md)(?:/|$)|\.sql(?:/|$)|(?:^|/)\.~i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
return false;
