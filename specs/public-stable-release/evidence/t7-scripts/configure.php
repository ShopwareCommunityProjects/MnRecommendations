<?php
// T7 throwaway shop: configure a setup, the cart placement and the element through the Admin API
// (the same writes the administration makes). Usage: php configure.php
$base = 'http://localhost';
function req(string $method, string $path, ?array $body = null, ?string $token = null): array {
    global $base;
    $headers = "Content-Type: application/json\r\nAccept: application/json\r\n" . ($token ? "Authorization: Bearer $token\r\n" : '');
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true]]);
    $out = file_get_contents($base . $path, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);
    return [(int) $m[1], $out === '' ? null : json_decode($out, true), $http_response_header];
}
function id(): string { return bin2hex(random_bytes(16)); }
[$s, $tok] = req('POST', '/api/oauth/token', ['grant_type' => 'password', 'client_id' => 'administration', 'scopes' => 'write', 'username' => 'admin', 'password' => 'shopware']);
$token = $tok['access_token'] ?? exit("token failed $s\n");
[, $sc] = req('POST', '/api/search/sales-channel', ['filter' => [['type' => 'equals', 'field' => 'typeId', 'value' => '8a243080f92e4c719546314b577cf82b']], 'associations' => ['domains' => []]], $token);
$channel = $sc['data'][0]; $scId = $channel['id'];
$setupId = id();
[$s] = req('POST', '/api/mn-recommendation-setup', ['id' => $setupId, 'name' => 'T7 same category', 'type' => 'ruleBased', 'config' => ['v' => 1, 'rules' => [['type' => 'sameCategory']]], 'heading' => 'Similar products (T7)', 'maxProducts' => 8, 'active' => true], $token);
echo "setup create: $s\n";
[$s, $b] = req('POST', '/api/mn-recommendation-placement-setting', ['id' => id(), 'placement' => 'cart', 'salesChannelId' => $scId, 'setupId' => $setupId, 'active' => true], $token);
echo "cart placement create: $s " . ($s >= 300 ? json_encode($b) : '') . "\n";
// element: a block with the Recommendations element in the default product page layout
[, $pages] = req('POST', '/api/search/cms-page', ['filter' => [['type' => 'equals', 'field' => 'type', 'value' => 'product_detail']], 'associations' => ['sections' => []]], $token);
$page = $pages['data'][0]; $sectionId = $page['sections'][0]['id'] ?? $page['sections'][0];
[$s, $b] = req('POST', '/api/cms-block', ['id' => id(), 'sectionId' => $sectionId, 'type' => 'mn-recommendations', 'position' => 99, 'sectionPosition' => 'main',
    'slots' => [['type' => 'mn-recommendations', 'slot' => 'recommendations', 'config' => [
        'source' => ['source' => 'static', 'value' => 'fixed'], 'setupId' => ['source' => 'static', 'value' => $setupId],
        'boxLayout' => ['source' => 'static', 'value' => 'standard'], 'displayMode' => ['source' => 'static', 'value' => 'standard'], 'elMinWidth' => ['source' => 'static', 'value' => '300px']]]]], $token);
echo "element block create (layout {$page['name']}): $s " . ($s >= 300 ? json_encode($b) : '') . "\n";
file_put_contents('/tmp/t7-config.json', json_encode(['setupId' => $setupId, 'salesChannelId' => $scId, 'pageId' => $page['id']]));
