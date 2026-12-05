<?php
/** @var string $content  @var string|null $title */
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? config('app.name')) ?></title>
<?php if (config('app.noindex', true)): ?>
<meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<style>
  :root { --ink:#000; --paper:#fff; --muted:#666; --ok:#0a7d3c; --bad:#c62828; }
  * { box-sizing: border-box; }
  body { margin:0; font:14px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color:var(--ink); background:var(--paper); }
  main { max-width:760px; margin:0 auto; padding:48px 16px; }
  h1 { font-size:22px; text-transform:uppercase; letter-spacing:.04em; margin:0 0 12px; }
  p  { color:var(--muted); margin:0 0 12px; }
</style>
</head>
<body>
<main>
<?= $content ?>
</main>
</body>
</html>
