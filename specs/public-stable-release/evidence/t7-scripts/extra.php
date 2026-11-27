<?php
// a role with the Recommendations privileges and a per-sales-channel config value (throwaway shop)
$cfg = json_decode(file_get_contents('/tmp/t7-config.json'), true);
function req($m, $p, $b, $t = null) { $c = stream_context_create(['http' => ['method' => $m, 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n" . ($t ? "Authorization: Bearer $t\r\n" : ''), 'content' => json_encode($b), 'ignore_errors' => true]]); $o = file_get_contents('http://localhost' . $p, false, $c); preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $mm); return [(int) $mm[1], json_decode((string) $o, true)]; }
[, $t] = req('POST', '/api/oauth/token', ['grant_type' => 'password', 'client_id' => 'administration', 'scope' => 'write user-verified', 'username' => 'admin', 'password' => 'shopware']);
$t = $t['access_token'];
[$s] = req('POST', '/api/acl-role', ['id' => bin2hex(random_bytes(16)), 'name' => 'T7 recommendations viewer', 'privileges' => ['mn_recommendation_setup.viewer', 'mn_recommendation_setup:read', 'mn_recommendation_statistics:read', 'mn_recommendation_placement_setting:read']], $t);
echo "role: $s\n";
[$s] = req('POST', '/api/_action/system-config?salesChannelId=' . $cfg['salesChannelId'], ['MnRecommendations.config.trackingEnabled' => true], $t);
echo "per-channel config: $s\n";
