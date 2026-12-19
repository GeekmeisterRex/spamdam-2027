<h1>Mail log<?= $address ? ' for ' . $e($address['address']) : '' ?></h1>
<?php if ($address): ?><p><a href="/log">Show all my addresses</a></p><?php endif ?>
<?php if (!$rows): ?>
  <p>Nothing logged yet.</p>
<?php else: ?>
<table>
  <thead><tr><th>Received (UTC)</th><th>To</th><th>What happened</th><th>From</th><th>Subject</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td><?= $e($r['received_at']) ?></td>
      <td><?= $e($r['address']) ?></td>
      <td><?= $e($r['disposition']) ?></td>
      <td><?= $e($r['header_from'] !== '' ? $r['header_from'] : $r['envelope_sender']) ?></td>
      <td><?= $e($r['subject']) ?></td>
      <td><?php if ($r['has_headers'] || $r['has_raw']): ?><a href="/log/<?= (int) $r['id'] ?>">Details</a><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
