<?php

namespace EvolutionCMS\AiAssistant\Services;

/** OpenCode Go uses Console API keys; no manager cookie or OAuth token is forwarded. */
final class OpenCodeGo
{
    public const BASE_URL = 'https://opencode.ai/inference/go/openai/v1';
    public const MODELS_URL = 'https://opencode.ai/inference/go/v1/models';

    public static function normalizeModels(array $models): array
    {
        $result = [];
        foreach ($models as $model) {
            if (!is_array($model) || empty($model['id']) || ($model['type'] ?? '') !== 'chat'
                || empty($model['capabilities']['tools']['supported'])
                || (isset($model['go']) && empty($model['go']['monthly_usage']))
                || !in_array('text', $model['modalities']['output'] ?? [], true)) {
                continue;
            }
            $result[$model['id']] = ['id' => $model['id'], 'name' => $model['name'] ?? $model['id'],
                'context_length' => (int) ($model['limit']['context'] ?? 0)];
        }
        ksort($result);
        return array_values($result);
    }
}
