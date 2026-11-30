<?php
if (!defined('IN_MANAGER_MODE') || !IN_MANAGER_MODE || empty($_SESSION['mgrValidated'])) return;
require_once dirname(__DIR__) . '/bootstrap.php';
$event = evo()->event;
$id = (int) ($event->params['id'] ?? 0);
$history = new \EvolutionCMS\ResourceVersions\History();
switch ($event->name) {
    case 'OnBeforeDocFormSave':
        if (($event->params['mode'] ?? '') === 'upd' && $id) $history->capture($id, 'before_save');
        \EvolutionCMS\ResourceVersions\History::$formSaving = true;
        break;
    case 'OnDocFormSave':
        \EvolutionCMS\ResourceVersions\History::$formSaving = false;
        if ($id) $history->capture($id, 'saved');
        break;
    case 'OnDocFormRender':
        if (!$id) break;
        $url = rtrim(MODX_SITE_URL, '/') . '/resource-versions/' . $id;
        ob_start(); require dirname(__DIR__) . '/views/tab.php'; $event->output(ob_get_clean());
        break;
}
