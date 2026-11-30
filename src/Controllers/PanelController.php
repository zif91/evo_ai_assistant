<?php

namespace EvolutionCMS\AiAssistant\Controllers;

use EvolutionCMS\AiAssistant\Support\ManagerSecurity;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

class PanelController extends Controller
{
    public function index(): Response
    {
        $baseUrl = rtrim(defined('MODX_SITE_URL') ? MODX_SITE_URL : '', '/');
        $language = evo()->getConfig('manager_language', 'en');
        $language = str_starts_with($language, 'ru') || $language === 'russian' ? 'ru' : 'en';
        $translations = require __DIR__ . '/../../lang/' . $language . '/messages.php';
        $translations = $translations['panel'];
        $assetVersion = substr(hash_file('sha256', __DIR__ . '/../../public/js/panel.js'),0,12) . substr(hash_file('sha256', __DIR__ . '/../../public/css/panel.css'),0,12);
        $config = [
            'assetVersion' => $assetVersion,
            'documentsEnabled' => \EvolutionCMS\AiAssistant\Support\ActionPolicy::allowed('list_documents', config('ai-assistant.actions', [])),
            'apiUrl' => $baseUrl . '/ai-assistant/api',
            'assetUrl' => $baseUrl . '/assets/ai-assistant',
            'isConfigured' => (bool) evo()->getConfig(evo()->getConfig('ai_assistant_provider') === 'opencode_go' ? 'ai_assistant_opencode_go_api_key' : 'ai_assistant_api_key', ''),
            'csrfToken' => ManagerSecurity::token(),
        ];
        return response(view('ai-assistant::panel', compact('config', 'translations'))->render())
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store')
            ->header('X-Frame-Options', 'SAMEORIGIN');
    }
}
