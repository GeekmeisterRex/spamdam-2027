<h1>My addresses</h1>
<p><a class="button" href="/addresses/new">New address</a></p>
<?php if (!$addresses): ?>
  <p>You don't have any disposable addresses yet.</p>
<?php else: ?>
<table>
  <thead><tr><th>Address</th><th>Mail is</th><th>Expires</th><th>Hits</th><th>Logging</th><th>Description</th><th>Created</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($addresses as $a):
      $expired = $a['expires_on'] !== null && $a['expires_on'] < gmdate('Y-m-d'); ?>
    <tr class="state-<?= $e($expired ? 'disabled' : $a['state']) ?>">
      <td><?= $e($a['address']) ?></td>
      <td><?= $e(['active' => 'Forwarded', 'disabled' => 'Dropped', 'webform' => 'Bounced with form'][$a['state']]) ?><?= $expired ? ' (expired)' : '' ?></td>
      <td><?= $e($a['expires_on'] ?? 'Never') ?></td>
      <td><a href="/log?address=<?= (int) $a['id'] ?>"><?= (int) $a['hits'] ?></a></td>
      <td><?= $e($a['logging']) ?></td>
      <td><?= $e($a['description']) ?></td>
      <td><?= $e(substr((string) $a['created_at'], 0, 10)) ?></td>
      <td><a href="/addresses/<?= (int) $a['id'] ?>/edit">Edit</a></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
