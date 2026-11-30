<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>История ресурса #<?= $id ?></title>
<style>body{font:14px system-ui;margin:16px;color:#243044;background:#fff}a{color:#3657c8}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:10px;border-bottom:1px solid #dde2eb}th{background:#f5f7fa}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f5f7fa;padding:12px}button{background:#3657c8;color:#fff;border:0;padding:12px;border-radius:6px;cursor:pointer}.notice{padding:12px;background:#edf7ef}iframe{width:100%;height:350px;border:1px solid #ddd}.muted{color:#667085}section{margin:24px 0}</style></head><body>
<h2>История ресурса #<?= $id ?></h2>
<?php if ($message): ?><p class="notice"><?= $escape($message) ?></p><?php endif ?>
<p class="muted">Сначала откройте нужную версию и проверьте содержимое. При восстановлении текущее состояние тоже останется в истории.</p>
<?php if (!$total): ?><p>История пока пуста. Предыдущая версия появится при следующем сохранении ресурса.</p><?php else: ?>
<table><thead><tr><th>Версия</th><th>Дата сервера</th><th>Кто сохранил</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><td>#<?= $row->id ?><?= $row->hash === $hash ? ' · текущее состояние' : '' ?></td><td><?= $escape($row->created_at) ?></td><td><?= $escape($row->username ?? ($row->user_id ? 'Пользователь #' . $row->user_id : 'Система')) ?></td><td><a href="<?= $escape($base . '?page=' . $page . '&version=' . $row->id) ?>">Предпросмотр</a></td></tr><?php endforeach ?>
</tbody></table>
<nav><?php if ($page > 1): ?><a href="<?= $escape($base . '?page=' . ($page-1)) ?>">← Новее</a><?php endif ?> <?php if ($page*25 < $total): ?><a href="<?= $escape($base . '?page=' . ($page+1)) ?>">Старее →</a><?php endif ?></nav>
<?php endif ?>
<?php if ($snapshot): ?>
<section><h3>Версия #<?= $selected->id ?> · <?= $escape($snapshot['fields']['pagetitle']) ?></h3>
<p>Предпросмотр сохранённого HTML. Шаблон сайта, PHP, сниппеты и скрипты не исполняются.</p>
<?php $preview = '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;"><style>body{font:16px system-ui;padding:20px;line-height:1.6}</style></head><body>' . $snapshot['fields']['content'] . '</body></html>'; ?>
<iframe title="Предпросмотр сохранённого HTML" sandbox="" srcdoc="<?= $escape($preview) ?>"></iframe>
<details><summary>Поля ресурса</summary><table><?php foreach ($snapshot['fields'] as $name=>$value): if ($name === 'content') continue; ?><tr><th><?= $escape($name) ?></th><td><?= $escape($value) ?></td></tr><?php endforeach ?></table></details>
<details><summary>Исходный HTML</summary><pre><?= $escape($snapshot['fields']['content']) ?></pre></details>
<details open><summary>Значения TV (<?= count($snapshot['tvs']) ?>)</summary><?php foreach ($snapshot['tvs'] as $tv): ?><h4><?= $escape($tv['name']) ?></h4><pre><?= $escape($tv['value']) ?></pre><?php endforeach ?></details>
<form method="post" action="<?= $escape($base . '/restore') ?>" onsubmit="return confirm('Восстановить эту версию? Сохранённые поля и TV будут заменены. Несохранённые правки редактора потеряются при его обновлении.');">
<input type="hidden" name="_rv_token" value="<?= $escape(\EvolutionCMS\ResourceVersions\Access::token()) ?>"><input type="hidden" name="version" value="<?= $selected->id ?>"><input type="hidden" name="current_hash" value="<?= $hash ?>">
<p>После восстановления обновите редактор перед следующим сохранением, чтобы старые значения формы не перезаписали восстановленные.</p><button type="submit">Восстановить версию #<?= $selected->id ?></button></form></section>
<?php endif ?><?php if ($message): ?><script>
try {
    if (window.parent !== window && window.parent.document.getElementById('tabResourceVersions')) {
        window.parent.documentDirty = false;
        window.parent.location.reload();
    }
} catch (e) {}
</script><?php endif ?></body></html>
