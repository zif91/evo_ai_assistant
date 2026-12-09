<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;

/** Public clients, Authorization Code + S256, resource-bound opaque tokens. No token passthrough. */
final class OAuth
{
    public function __construct(private readonly array $config)
    {
        Storage::transactional(['mcp_oauth_clients','mcp_oauth_grants','mcp_oauth_codes','mcp_oauth_tokens']);
    }
    public static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function register(array $body): array
    {
        $uris = $body['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 8) {
            throw new ToolError('invalid_client_metadata', 'Provide 1–8 redirect_uris');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || strlen($uri) > 2000 || !$this->redirectAllowed($uri)) {
                throw new ToolError('invalid_redirect_uri', 'Redirect URI must use HTTPS, or HTTP on a loopback host; no credentials or fragments');
            }
        }
        if (($body['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            throw new ToolError('invalid_client_metadata', 'Only public clients with token_endpoint_auth_method=none and PKCE S256 are supported');
        }
        if (isset($body['grant_types']) && (!is_array($body['grant_types']) || array_diff($body['grant_types'], ['authorization_code','refresh_token']))) {
            throw new ToolError('invalid_client_metadata', 'Unsupported grant type');
        }
        if (isset($body['response_types']) && $body['response_types'] !== ['code']) {
            throw new ToolError('invalid_client_metadata', 'response_types must be [code]');
        }
        if (DB::table('mcp_oauth_clients')->count() >= 1000) {
            throw new ToolError('temporarily_unavailable', 'Client registration limit reached; contact the site administrator');
        }
        $name = $body['client_name'] ?? 'MCP client';
        if (!is_string($name) || mb_strlen($name) > 100) {
            throw new ToolError('invalid_client_metadata', 'client_name is too long');
        }
        $id = 'evo_'.self::random();
        DB::table('mcp_oauth_clients')->insert(['id' => $id,'issuer' => $this->config['issuer'],'name' => $name,'redirect_uris' => json_encode(array_values(array_unique($uris)), JSON_THROW_ON_ERROR),'created_at' => time()]);
        return ['client_id' => $id,'client_id_issued_at' => time(),'client_name' => $name,'redirect_uris' => $uris,'token_endpoint_auth_method' => 'none','grant_types' => ['authorization_code','refresh_token'],'response_types' => ['code']];
    }

    private function redirectAllowed(string $uri): bool
    {
        $p = parse_url($uri);
        return $p && filter_var($uri, FILTER_VALIDATE_URL) && !isset($p['user']) && !isset($p['pass']) && !isset($p['fragment']) && (($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost','127.0.0.1','[::1]'], true)));
    }

    public function authorization(array $query): array
    {
        foreach (['client_id','redirect_uri','response_type','code_challenge','code_challenge_method','resource'] as $key) {
            if (!is_string($query[$key] ?? null)) {
                throw new ToolError('invalid_request', "Missing or invalid $key");
            }
        }
        $client = DB::table('mcp_oauth_clients')->where('id', $query['client_id'])->where('issuer', $this->config['issuer'])->first();
        if (!$client || !in_array($query['redirect_uri'], json_decode($client->redirect_uris, true), true)) {
            throw new ToolError('invalid_request', 'Unknown client or redirect URI');
        }
        if ($query['response_type'] !== 'code' || $query['code_challenge_method'] !== 'S256' || !preg_match('/^[a-zA-Z0-9_-]{43}$/D', $query['code_challenge'])) {
            throw new ToolError('invalid_request', 'Authorization code with PKCE S256 is required');
        }
        if ($query['resource'] !== $this->config['resource']) {
            throw new ToolError('invalid_target', 'Incorrect MCP resource identifier');
        }
        $scope = $query['scope'] ?? 'read';
        $state = $query['state'] ?? '';
        if (!is_string($scope) || strlen($scope) > 200 || !is_string($state) || strlen($state) > 2048) {
            throw new ToolError('invalid_request', 'Invalid scope or state');
        }
        $requested = array_values(array_unique(array_filter(explode(' ', $scope))));
        if (array_diff($requested, [...$this->config['scopes'],'offline_access'])) {
            throw new ToolError('invalid_scope', 'Requested scopes are not enabled by this site');
        }
        $requested = array_values(array_intersect($requested, Principal::SCOPES));
        if (!$requested) {
            throw new ToolError('invalid_scope', 'At least one content scope is required');
        }
        return ['client' => $client,'query' => $query,'requested' => $requested,'state' => $state];
    }

    public function authorize(array $authorization, int $user, array $scopes, array $roots): string
    {
        if (!$scopes || array_diff($scopes, $authorization['requested'])) {
            throw new ToolError('invalid_scope', 'Choose only requested content scopes');
        }
        if (in_array('restore', $scopes, true) && !in_array('edit', $scopes, true)) {
            throw new ToolError('invalid_scope', 'Restoring versions also requires the edit scope');
        }
        $principal = new Principal($user, $scopes, $this->config['roots']);
        $principal->run(function () use ($principal, $scopes, $roots) {
            foreach ($scopes as $scope) {
                $principal->permission(match($scope) {
                    'publish' => 'publish_document','trash' => 'delete_document','edit','restore' => 'save_document',default => 'edit_document'
                });
            }
            foreach ($roots as $root) {
                $principal->resource($root);
            }
        });
        if (!$roots && $this->config['roots']) {
            $roots = $this->config['roots'];
        }
        $grant = self::random();
        $code = self::random();
        $q = $authorization['query'];
        DB::transaction(function () use ($grant, $code, $q, $user, $scopes, $roots) {
            DB::table('mcp_oauth_grants')->insert(['id' => $grant,'issuer' => $this->config['issuer'],'resource' => $this->config['resource'],'user_id' => $user,'client_id' => $q['client_id'],'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),'roots' => json_encode($roots, JSON_THROW_ON_ERROR),'created_at' => time(),'revoked_at' => null]);
            DB::table('mcp_oauth_codes')->insert(['hash' => self::hash($code),'grant_id' => $grant,'redirect_uri' => $q['redirect_uri'],'challenge' => $q['code_challenge'],'expires_at' => time() + 300,'used_at' => null]);
        });
        return $this->callback($authorization, ['code' => $code]);
    }

    public function callback(array $authorization, array $params): string
    {
        return $authorization['query']['redirect_uri'].(str_contains($authorization['query']['redirect_uri'], '?') ? '&' : '?').http_build_query($params + ['state' => $authorization['state'],'iss' => $this->config['issuer']], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(array $body): array
    {
        if (!is_string($body['client_id'] ?? null) || !DB::table('mcp_oauth_clients')->where('id', $body['client_id'])->where('issuer', $this->config['issuer'])->exists()) {
            throw new ToolError('invalid_client', 'Unknown client');
        }
        if (isset($body['resource']) && $body['resource'] !== $this->config['resource']) {
            throw new ToolError('invalid_target', 'Incorrect MCP resource');
        }
        return DB::transaction(function () use ($body) {
            if (($body['grant_type'] ?? '') === 'authorization_code') {
                foreach (['code','code_verifier','redirect_uri','resource'] as $key) {
                    if (!is_string($body[$key] ?? null)) {
                        throw new ToolError('invalid_request', "Missing $key");
                    }
                }
                if (!preg_match('/^[a-zA-Z0-9._~-]{43,128}$/D', $body['code_verifier'])) {
                    throw new ToolError('invalid_grant', 'Invalid PKCE verifier');
                }
                $code = DB::table('mcp_oauth_codes')->where('hash', self::hash($body['code']))->lockForUpdate()->first();
                if (!$code || $code->used_at !== null || (int)$code->expires_at < time() || $code->redirect_uri !== $body['redirect_uri']) {
                    throw new ToolError('invalid_grant', 'Authorization code is expired, used or invalid');
                }
                $challenge = rtrim(strtr(base64_encode(hash('sha256', $body['code_verifier'], true)), '+/', '-_'), '=');
                if (!hash_equals($code->challenge, $challenge)) {
                    throw new ToolError('invalid_grant', 'PKCE verification failed');
                }
                $grant = $this->grant($code->grant_id, $body['client_id']);
                DB::table('mcp_oauth_codes')->where('hash', $code->hash)->update(['used_at' => time()]);
            } elseif (($body['grant_type'] ?? '') === 'refresh_token') {
                if (!is_string($body['refresh_token'] ?? null)) {
                    throw new ToolError('invalid_request', 'Missing refresh_token');
                }
                $token = DB::table('mcp_oauth_tokens')->where('hash', self::hash($body['refresh_token']))->where('kind', 'refresh')->lockForUpdate()->first();
                if (!$token || (int)$token->expires_at < time()) {
                    throw new ToolError('invalid_grant', 'Refresh token is expired or invalid');
                }
                $grant = $this->grant($token->grant_id, $body['client_id']);
                if ($token->used_at !== null) {
                    DB::table('mcp_oauth_grants')->where('id', $grant->id)->update(['revoked_at' => time()]);
                    return ['error' => 'invalid_grant','error_description' => 'Refresh token reuse detected; reconnect to authorize again'];
                }
                if (isset($body['scope']) && $body['scope'] !== implode(' ', json_decode($grant->scopes, true))) {
                    throw new ToolError('invalid_scope', 'Refresh cannot change granted scopes; authorize again');
                }
                DB::table('mcp_oauth_tokens')->where('hash', $token->hash)->update(['used_at' => time()]);
            } else {
                throw new ToolError('unsupported_grant_type', 'Use authorization_code or refresh_token');
            }
            $principal = new Principal((int)$grant->user_id, json_decode($grant->scopes, true), json_decode($grant->roots, true));
            $principal->run(fn () => null);
            return $this->tokens($grant);
        });
    }

    private function grant(string $id, string $client): object
    {
        $grant = DB::table('mcp_oauth_grants')->where('id', $id)->where('client_id', $client)->first();
        if (!$grant || $grant->revoked_at !== null || $grant->issuer !== $this->config['issuer'] || $grant->resource !== $this->config['resource']) {
            throw new ToolError('invalid_grant', 'Access was revoked');
        }
        return $grant;
    }

    private function tokens(object $grant): array
    {
        $access = self::random();
        $refresh = self::random();
        foreach ([['access',$access,3600],['refresh',$refresh,30 * 86400]] as [$kind,$value,$ttl]) {
            DB::table('mcp_oauth_tokens')->insert(['hash' => self::hash($value),'grant_id' => $grant->id,'kind' => $kind,'expires_at' => time() + $ttl,'used_at' => null]);
        }
        return ['access_token' => $access,'token_type' => 'Bearer','expires_in' => 3600,'refresh_token' => $refresh,'scope' => implode(' ', json_decode($grant->scopes, true))];
    }

    public function authenticate(string $bearer): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $bearer)) {
            throw new ToolError('invalid_token', 'A valid access token is required');
        }
        $token = DB::table('mcp_oauth_tokens')->where('hash', self::hash($bearer))->where('kind', 'access')->first();
        if (!$token || (int)$token->expires_at <= time() || $token->used_at !== null) {
            throw new ToolError('invalid_token', 'Access token expired or invalid');
        }
        $grant = DB::table('mcp_oauth_grants')->where('id', $token->grant_id)->first();
        if (!$grant || $grant->revoked_at !== null || $grant->issuer !== $this->config['issuer'] || $grant->resource !== $this->config['resource']) {
            throw new ToolError('invalid_token', 'Access has been revoked');
        }
        // A later site-wide policy change can only reduce an existing grant.
        $scopes = array_values(array_intersect(json_decode($grant->scopes, true), $this->config['scopes']));
        if (!$scopes) {
            throw new ToolError('invalid_token', 'Granted scopes were disabled by the site');
        }
        $roots = json_decode($grant->roots, true);
        $principal = new Principal((int)$grant->user_id, $scopes, $this->config['roots']);
        $principal->run(function () use ($roots, $principal) {
            foreach ($roots as $root) {
                $principal->resource($root);
            }
        });
        if (!$roots) {
            $roots = $this->config['roots'];
        }
        return ['principal' => new Principal((int)$grant->user_id, $scopes, $roots),'grant_id' => $grant->id];
    }

    public function revoke(string $token, ?string $client = null): void
    {
        $row = DB::table('mcp_oauth_tokens')->where('hash', self::hash($token))->first();
        if (!$row) {
            return;
        }
        $query = DB::table('mcp_oauth_grants')->where('id', $row->grant_id);
        if ($client !== null) {
            $query->where('client_id', $client);
        }
        $query->update(['revoked_at' => time()]);
    }
}
