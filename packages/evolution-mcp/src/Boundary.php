<?php

namespace EvolutionCMS\Mcp;

final class Boundary
{
    public function handle($request, \Closure $next)
    {
        try {
            return $next($request);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'server_error','error_description' => 'MCP request failed. Check installation and configuration.'], 500)->header('Cache-Control', 'no-store');
        }
    }
}
