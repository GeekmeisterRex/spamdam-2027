<?php
// Stored headers and messages are untrusted mail content: they are shown
// escaped inside <pre>, never rendered as HTML.
?>
<h1>Message to <?= $e($row['address']) ?></h1>
<p><?= $e($row['received_at']) ?> UTC · <?= $e($row['disposition']) ?> · envelope sender <?= $e($row['envelope_sender'] ?: '(none)') ?></p>
<?php if ($row['headers'] !== null): ?>
  <h2>Headers</h2>
  <pre><?= $e($row['headers']) ?></pre>
<?php endif ?>
<?php if ($row['raw_message'] !== null): ?>
  <h2>Full message</h2>
  <pre><?= $e($row['raw_message']) ?></pre>
<?php endif ?>
