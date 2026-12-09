<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;

final class WebConfig
{
    public static function get(): array
    {
        $settings = DB::table('system_settings')->whereIn('setting_name', ['mcp_http_enabled','mcp_public_url','mcp_allowed_scopes','mcp_roots'])->pluck('setting_value', 'setting_name');
        $url = rtrim((string)($settings['mcp_public_url'] ?? ''), '/');
        $parts = parse_url($url);
        $local = in_array($parts['host'] ?? '', ['localhost','127.0.0.1','[::1]'], true);
        $valid = $parts && filter_var($url, FILTER_VALIDATE_URL) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']) && (($parts['scheme'] ?? '') === 'https' || ($local && ($parts['scheme'] ?? '') === 'http')) && str_ends_with($parts['path'] ?? '', '/evolution-mcp');
        $scopes = json_decode($settings['mcp_allowed_scopes'] ?? '["read"]', true);
        $roots = json_decode($settings['mcp_roots'] ?? '[]', true);
        if (!is_array($scopes) || !$scopes || array_diff($scopes, Principal::SCOPES)) {
            $valid = false;
            $scopes = ['read'];
        }
        if (!is_array($roots) || array_filter($roots, fn ($id) => !is_int($id) || $id < 1)) {
            $valid = false;
            $roots = [];
        }
        $origin = $parts ? ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '') : '';
        $basePath = $parts['path'] ?? '';
        return ['enabled' => $valid && ($settings['mcp_http_enabled'] ?? '0') === '1','url' => $url,'origin' => $origin,'resource' => $url.'/mcp','issuer' => $url.'/oauth','scopes' => $scopes,'roots' => $roots,
            'resource_metadata' => $origin.'/.well-known/oauth-protected-resource'.$basePath.'/mcp',
            'authorization_metadata' => $origin.'/.well-known/oauth-authorization-server'.$basePath.'/oauth'];
    }

    public static function csrf(): string
    {
        return $_SESSION['evolution_mcp_csrf'] ??= bin2hex(random_bytes(32));
    }
    public static function validCsrf(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['evolution_mcp_csrf']) && hash_equals($_SESSION['evolution_mcp_csrf'], $token);
    }
    public static function manager(): ?int
    {
        if (empty($_SESSION['mgrValidated']) || empty($_SESSION['mgrInternalKey'])) {
            return null;
        }
        $id = (int)$_SESSION['mgrInternalKey'];
        try {
            (new Principal($id))->run(fn () => null);
            return $id;
        } catch (\Throwable $e) {
            return null;
        }
    }
    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
