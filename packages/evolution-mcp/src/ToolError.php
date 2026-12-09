<?php

namespace EvolutionCMS\Mcp;

final class ToolError extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
