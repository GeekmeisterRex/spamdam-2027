<?php
// A form with a button, not a link that confirms on GET: mail scanners that
// open every link in a message must not be able to confirm the address.
?>
<h1>Confirm your new forwarding address</h1>
<form method="post" action="/account/confirm-email" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="token" value="<?= $e($token) ?>">
  <p>Forward mail for your SpamDam addresses to <strong><?= $e($email) ?></strong>?</p>
  <button type="submit">Confirm</button>
</form>
