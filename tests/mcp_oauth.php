<?php

use EvolutionCMS\Mcp\{OAuth,ToolError,WebConfig,HttpController};
use Illuminate\Support\Facades\DB;

$config = ['issuer' => 'https://example.test/evolution-mcp/oauth','resource' => 'https://example.test/evolution-mcp/mcp','scopes' => ['read','edit','publish','trash','restore'],'roots' => []];
$oauth = new OAuth($config);
$client = $oauth->register(['redirect_uris' => ['https://client.example/callback'],'client_name' => 'Fixture MCP','token_endpoint_auth_method' => 'none']);
check(!isset($client['client_secret']) && $client['token_endpoint_auth_method'] === 'none', 'OAuth registers a public client without shared secrets');
$verifier = OAuth::random();
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$query = ['client_id' => $client['client_id'],'redirect_uri' => 'https://client.example/callback','response_type' => 'code','resource' => $config['resource'],'scope' => 'read edit publish','state' => 'state-fixture','code_challenge' => $challenge,'code_challenge_method' => 'S256'];
function oauthFails(callable $action, string $code): bool
{
    try {
        $action();
        return false;
    } catch (ToolError $e) {
        return $e->reason === $code;
    }
}
check(oauthFails(fn () => $oauth->register(['redirect_uris' => ['http://evil.example/callback']]), 'invalid_redirect_uri'), 'OAuth rejects insecure non-loopback redirects');
$bad = $query;
$bad['redirect_uri'] = 'https://client.example/callback/other';
check(oauthFails(fn () => $oauth->authorization($bad), 'invalid_request'), 'OAuth requires exact registered redirect URI');
$bad = $query;
$bad['code_challenge_method'] = 'plain';
check(oauthFails(fn () => $oauth->authorization($bad), 'invalid_request'), 'OAuth requires PKCE S256 and rejects plain');
$bad = $query;
$bad['resource'] = 'https://other.example/mcp';
check(oauthFails(fn () => $oauth->authorization($bad), 'invalid_target'), 'OAuth refuses authorization for another audience');
$authorization = $oauth->authorization($query);
$url = $oauth->authorize($authorization, 1, ['read','edit'], []);
parse_str(parse_url($url, PHP_URL_QUERY), $callback);
check($callback['state'] === 'state-fixture' && $callback['iss'] === $config['issuer'], 'OAuth preserves state and includes exact issuer in authorization response');
$exchange = ['grant_type' => 'authorization_code','client_id' => $client['client_id'],'redirect_uri' => $query['redirect_uri'],'resource' => $config['resource'],'code' => $callback['code'],'code_verifier' => $verifier];
$bad = $exchange;
$bad['code_verifier'] = OAuth::random();
check(oauthFails(fn () => $oauth->exchange($bad), 'invalid_grant'), 'wrong PKCE verifier cannot exchange a code');
$tokens = $oauth->exchange($exchange);
check($tokens['token_type'] === 'Bearer' && $tokens['scope'] === 'read edit', 'OAuth returns only scopes actually approved by the manager');
check(oauthFails(fn () => $oauth->exchange($exchange), 'invalid_grant'), 'OAuth authorization code is single use');
$identity = $oauth->authenticate($tokens['access_token']);
check($identity['principal']->userId === 1 && $identity['principal']->scopes === ['read','edit'], 'access token resolves a CMS identity and exact grant');
check(!DB::table('mcp_oauth_tokens')->where('hash', $tokens['access_token'])->exists() && DB::table('mcp_oauth_tokens')->where('hash', OAuth::hash($tokens['access_token']))->exists(), 'OAuth stores token hashes, never raw access credentials');
check(oauthFails(fn () => $oauth->authenticate($tokens['refresh_token']), 'invalid_token'), 'refresh token cannot be used as an MCP access token');
$other = new OAuth(array_replace($config, ['resource' => 'https://other.example/mcp']));
check(oauthFails(fn () => $other->authenticate($tokens['access_token']), 'invalid_token'), 'access token cannot cross to a different MCP resource');
$refresh = ['grant_type' => 'refresh_token','client_id' => $client['client_id'],'refresh_token' => $tokens['refresh_token'],'resource' => $config['resource']];
$rotated = $oauth->exchange($refresh);
check($rotated['refresh_token'] !== $tokens['refresh_token'], 'OAuth rotates refresh tokens');
$reuse = $oauth->exchange($refresh);
check(($reuse['error'] ?? '') === 'invalid_grant' && oauthFails(fn () => $oauth->authenticate($rotated['access_token']), 'invalid_token'), 'refresh token replay revokes the complete grant');
$newUrl = $oauth->authorize($authorization, 1, ['read'], []);
parse_str(parse_url($newUrl, PHP_URL_QUERY), $cb);
$exchange['code'] = $cb['code'];
$tokens = $oauth->exchange($exchange);
$oauth->revoke($tokens['access_token'], $client['client_id']);
check(oauthFails(fn () => $oauth->authenticate($tokens['access_token']), 'invalid_token'), 'OAuth revocation immediately blocks access tokens');
check(oauthFails(fn () => $oauth->exchange(['grant_type' => 'refresh_token','client_id' => $client['client_id'],'refresh_token' => $tokens['refresh_token']]), 'invalid_grant'), 'OAuth revocation also blocks refresh tokens');
check(!WebConfig::validCsrf('wrong-token'), 'OAuth consent CSRF cannot be bypassed');

// Exercise the HTTP transport boundary against the same real Evolution/SQLite environment.
foreach (['mcp_http_enabled' => '1','mcp_public_url' => 'https://example.test/evolution-mcp','mcp_allowed_scopes' => '["read","edit","publish","trash","restore"]','mcp_roots' => '[]'] as $key => $value) {
    DB::table('system_settings')->where('setting_name', $key)->update(['setting_value' => $value]);
}
$web = new HttpController();
$managerSession = $_SESSION;
$_SESSION['mgrValidated'] = true;
$_SESSION['mgrInternalKey'] = 1;
$consentPage = $web->authorize(\Illuminate\Http\Request::create('/evolution-mcp/oauth/authorize', 'GET', $query));
$policy = $consentPage->headers->get('Content-Security-Policy');
check($consentPage->getStatusCode() === 200 && str_contains($policy, "form-action 'self' https://client.example;"), 'consent allows the registered callback origin after the POST redirect');
$invalidQuery = array_replace($query, ['redirect_uri' => 'https://other.example/callback']);
$refused = $web->authorize(\Illuminate\Http\Request::create('/evolution-mcp/oauth/authorize', 'GET', $invalidQuery));
check($refused->getStatusCode() === 400 && str_contains($refused->headers->get('Content-Security-Policy'), "form-action 'self';"), 'an unregistered callback cannot expand the form policy');
$_SESSION = $managerSession;
check($web->resourceMetadata()->getData(true)['resource'] === $config['resource'], 'HTTP publishes the exact configured resource metadata');
check($web->authorizationMetadata()->getData(true)['code_challenge_methods_supported'] === ['S256'], 'HTTP publishes discoverable PKCE S256 metadata');
$newUrl = $oauth->authorize($authorization, 1, ['read'], []);
parse_str(parse_url($newUrl, PHP_URL_QUERY), $cb);
$exchange['code'] = $cb['code'];
$fresh = $oauth->exchange($exchange);
function mcpHttp(HttpController $controller, mixed $body, ?string $token = null, array $extra = []): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
{
    $server = ['CONTENT_TYPE' => 'application/json','HTTP_ACCEPT' => 'application/json, text/event-stream','REMOTE_ADDR' => '192.0.2.19'] + $extra;
    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    return $controller->mcp(\Illuminate\Http\Request::create('https://example.test/evolution-mcp/mcp', 'POST', [], [], [], $server, json_encode($body)));
}
$modernBody = ['jsonrpc' => '2.0','id' => 99,'method' => 'server/discover','params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28','io.modelcontextprotocol/clientCapabilities' => (object)[]]]];
$modernHeaders = ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28','HTTP_MCP_METHOD' => 'server/discover'];
$unauth = mcpHttp($web, $modernBody);
check($unauth->getStatusCode() === 401 && str_contains($unauth->headers->get('WWW-Authenticate'), 'resource_metadata='), 'HTTP unauthenticated calls receive RFC 9728 challenge');
$httpModern = mcpHttp($web, $modernBody, $fresh['access_token'], $modernHeaders);
check($httpModern->getStatusCode() === 200 && $httpModern->getData(true)['result']['cacheScope'] === 'private', 'HTTP modern requests use metadata and private cache hints');
$badHeaders = $modernHeaders;
$badHeaders['HTTP_MCP_METHOD'] = 'tools/list';
check(mcpHttp($web, $modernBody, $fresh['access_token'], $badHeaders)->getData(true)['error']['code'] === -32020, 'HTTP rejects mismatched method headers');
check(mcpHttp($web, $modernBody, $fresh['access_token'], $modernHeaders + ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode() === 403, 'HTTP validates Origin to prevent DNS rebinding');
$callBody = $modernBody;
$callBody['method'] = 'tools/call';
$callBody['params']['name'] = 'evo_create_resource';
$callBody['params']['arguments'] = (object)[];
check(mcpHttp($web, $callBody, $fresh['access_token'], ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28','HTTP_MCP_METHOD' => 'tools/call','HTTP_MCP_NAME' => 'evo_create_resource'])->getStatusCode() === 403, 'HTTP refuses calls outside granted OAuth scopes before dispatch');
$init = mcpHttp($web, ['jsonrpc' => '2.0','id' => 1,'method' => 'initialize','params' => ['protocolVersion' => '2025-06-18','capabilities' => (object)[]]], $fresh['access_token']);
$sessionId = $init->headers->get('MCP-Session-Id');
check($init->getStatusCode() === 200 && is_string($sessionId) && strlen($sessionId) === 43, 'HTTP legacy initialize issues an opaque session');
$notification = mcpHttp($web, ['jsonrpc' => '2.0','method' => 'notifications/initialized'], $fresh['access_token'], ['HTTP_MCP_SESSION_ID' => $sessionId]);
check($notification->getStatusCode() === 202 && $notification->getContent() === '', 'HTTP initialized notification returns empty 202');
$listed = mcpHttp($web, ['jsonrpc' => '2.0','id' => 2,'method' => 'tools/list'], $fresh['access_token'], ['HTTP_MCP_SESSION_ID' => $sessionId,'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18']);
check($listed->getStatusCode() === 200 && count($listed->getData(true)['result']['tools']) === 8, 'HTTP session reconstructs initialized legacy state across requests');
$oauth->revoke($fresh['access_token']);
check(mcpHttp($web, $modernBody, $fresh['access_token'], $modernHeaders)->getStatusCode() === 401, 'HTTP denies a revoked access token immediately');
DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->update(['setting_value' => '0']);
check($web->resourceMetadata()->getStatusCode() === 404, 'HTTPS transport is disabled until the administrator enables it');
DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->update(['setting_value' => '1']);
DB::table('system_settings')->where('setting_name', 'mcp_roots')->update(['setting_value' => '["invalid"]']);
check(!WebConfig::get()['enabled'], 'invalid HTTP root policy disables access instead of expanding to the entire site');
DB::table('system_settings')->where('setting_name', 'mcp_roots')->update(['setting_value' => '[]']);
DB::table('system_settings')->where('setting_name', 'mcp_allowed_scopes')->update(['setting_value' => '["administrator"]']);
check(!WebConfig::get()['enabled'], 'invalid HTTP scope policy fails closed');
DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->update(['setting_value' => '0']);
DB::table('system_settings')->where('setting_name', 'mcp_allowed_scopes')->update(['setting_value' => '["read"]']);

check(WebConfig::suggestedUrl('https://example.test/cms/') === 'https://example.test/cms/evolution-mcp', 'setup proposes the correct subdirectory without enabling the server');
check(WebConfig::suggestedUrl('https://user@example.test/') === '' && !WebConfig::validUrl('https://example.test/../evolution-mcp'), 'setup rejects ambiguous or credential-bearing public URLs');
check(WebConfig::parseRoots(' 3, 5,3 ') === [3,5] && WebConfig::parseRoots(' ') === [], 'only a blank section field means unrestricted sections');
foreach (['0', '3,', '3,,5', '-1', null, ['3']] as $invalid) {
    check(oauthFails(fn () => WebConfig::parseRoots($invalid), 'invalid_request'), 'invalid section input fails closed');
}
check(!WebConfig::validScopes([['read']]) && !WebConfig::validScopes(['restore']), 'malformed scope choices cannot enable the server');
WebConfig::save('https://example.test/evolution-mcp', ['read'], []);
check(WebConfig::get()['enabled'] && WebConfig::get()['scopes'] === ['read'], 'admin can enable read-only access with an existing account');
check(oauthFails(fn () => WebConfig::save('https://example.test/evolution-mcp', ['read'], [2147483647]), 'invalid_request'), 'missing section is rejected before changing settings');
(new EvolutionCMS\Mcp\Installer())->install();
check(WebConfig::get()['enabled'] && WebConfig::get()['url'] === 'https://example.test/evolution-mcp', 'reinstall keeps the administrator-approved address and enabled policy');
WebConfig::disable();
check(!WebConfig::get()['enabled'] && !DB::table('mcp_oauth_grants')->whereNull('revoked_at')->exists(), 'disabling HTTPS also revokes every existing grant');
DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->update(['setting_value'=>'1']);
DB::table('system_settings')->where('setting_name', 'mcp_roots')->update(['setting_value'=>'{}']);
check(!WebConfig::get()['enabled'], 'a malformed stored roots object cannot open unrestricted access');

$oldManagerSession = $_SESSION;
$oldPost = $_POST;
$oldMethod = $_SERVER['REQUEST_METHOD'] ?? null;
function mcpSetupScreen(): string
{
    ob_start();
    require __DIR__.'/../packages/evolution-mcp/assets/settings.php';
    return ob_get_clean();
}
$_SESSION = ['mgrValidated'=>true, 'mgrInternalKey'=>1];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['mcp_action'=>'save','public_url'=>'https://example.test/subdir/evolution-mcp','roots'=>'','scopes'=>['read']];
check(str_contains(mcpSetupScreen(), 'Обновите страницу') && !WebConfig::get()['enabled'], 'wizard refuses changes without its session token');
$_POST['_mcp_token'] = WebConfig::csrf();
DB::table('user_attributes')->where('internalKey', 1)->update(['role'=>2]);
check(str_contains(mcpSetupScreen(), 'как администратор') && !WebConfig::get()['enabled'], 'wizard checks the active database role before accepting settings');
DB::table('user_attributes')->where('internalKey', 1)->update(['role'=>1]);
check(str_contains(mcpSetupScreen(), 'Скопировать URL') && WebConfig::get()['enabled'], 'administrator activates a subdirectory endpoint using the manager form');
WebConfig::disable();
$_SESSION = $oldManagerSession;
$_POST = $oldPost;
if ($oldMethod === null) {
    unset($_SERVER['REQUEST_METHOD']);
} else {
    $_SERVER['REQUEST_METHOD'] = $oldMethod;
}
