<h1>Mail log, all users</h1>
<table>
  <thead><tr><th>Received (UTC)</th><th>User</th><th>To</th><th>What happened</th><th>From</th><th>Subject</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td><?= $e($r['received_at']) ?></td>
      <td><?= $e($r['username']) ?></td>
      <td><?= $e($r['address']) ?></td>
      <td><?= $e($r['disposition']) ?></td>
      <td><?= $e($r['header_from'] !== '' ? $r['header_from'] : $r['envelope_sender']) ?></td>
      <td><?= $e($r['subject']) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
