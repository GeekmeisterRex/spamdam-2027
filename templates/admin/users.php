<h1>Users</h1>
<p><a class="button" href="/admin/users/new">Add user</a></p>
<table>
  <thead><tr><th>Username</th><th>Name</th><th>Forwards to</th><th>New addresses</th><th>Addresses</th><th>Admin</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr>
      <td><?= $e($u['username']) ?></td>
      <td><?= $e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></td>
      <td><?= $e($u['email']) ?></td>
      <td><?= $e($u['prefix']) ?>NNNN@<?= $e($u['domain']) ?></td>
      <td><?= (int) $u['address_count'] ?></td>
      <td><?= (int) $u['is_admin'] ? 'Yes' : '' ?></td>
      <td><a href="/admin/users/<?= (int) $u['id'] ?>/edit">Edit</a></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
