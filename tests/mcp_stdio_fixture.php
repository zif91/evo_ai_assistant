<?php

/** Reuse the isolated real-Evolution test environment, never a deployed site. */
ob_start();
require __DIR__.'/run.php';
ob_end_clean();
$principal = new EvolutionCMS\Mcp\Principal(1, EvolutionCMS\Mcp\Principal::SCOPES);
(new EvolutionCMS\Mcp\Protocol($principal, new EvolutionCMS\Mcp\Content($principal)))->run();
