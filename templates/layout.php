<?php
// Page frame around every web page. Besides the template's own variables it
// gets $user, $csrf, $flash and $title from App::page(), and $content, the
// already-escaped HTML of the page template (so it is printed as is).
// Every other value goes through $e() to escape it.
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?> · SpamDam</title>
<link rel="stylesheet" href="/assets/style.css">
<script src="/assets/app.js" defer></script>
</head>
<body>
<header class="top">
  <a class="brand" href="/">SpamDam</a>
  <?php if ($user): ?>
  <nav>
    <a href="/">Addresses</a>
    <a href="/addresses/new">New address</a>
    <a href="/log">Mail log</a>
    <a href="/account">Account</a>
    <?php if ((int) $user['is_admin']): ?>
      <a href="/admin/users">Users</a>
      <a href="/admin/log">All mail</a>
    <?php endif ?>
    <form method="post" action="/logout" class="inline">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <button type="submit" class="link">Log out <?= $e($user['username']) ?></button>
    </form>
  </nav>
  <?php endif ?>
</header>
<main>
<?php if ($flash): ?><p class="flash"><?= $e($flash) ?></p><?php endif ?>
<?php if (!empty($errors)): ?>
  <ul class="errors"><?php foreach ($errors as $err): ?><li><?= $e($err) ?></li><?php endforeach ?></ul>
<?php endif ?>
<?php if (!empty($error)): ?><p class="errors"><?= $e($error) ?></p><?php endif ?>
<?= $content ?>
</main>
</body>
</html>
