<?php /** @var array<int, array{name:string, detail:string, ok:bool}> $checks */ ?>
<h1>Server health</h1>
<p>Everything should be green before we go to the next phase.</p>
<table style="width:100%;border-collapse:collapse">
<?php foreach ($checks as $c): ?>
  <tr style="border-bottom:1px solid #eee">
    <td style="padding:8px 0;width:28px;font-weight:700;color:<?= $c['ok'] ? 'var(--ok)' : 'var(--bad)' ?>"><?= $c['ok'] ? 'OK' : 'FIX' ?></td>
    <td style="padding:8px 8px"><?= e($c['name']) ?></td>
    <td style="padding:8px 0;color:var(--muted);text-align:right"><?= e($c['detail']) ?></td>
  </tr>
<?php endforeach; ?>
</table>
