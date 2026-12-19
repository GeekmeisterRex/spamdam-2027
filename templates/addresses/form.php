<?php
// Shared by "New address" ($id === null) and "Edit address". Field values come
// back in $form after a failed submit, so the user doesn't lose their input.
?>
<h1><?= $e($title) ?></h1>
<form method="post" action="<?= $id === null ? '/addresses' : '/addresses/' . (int) $id ?>" class="card">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <label>Address
    <span class="addr">
      <input name="local_part" required maxlength="64" value="<?= $e($form['local_part']) ?>">
      @
      <select name="domain">
        <?php foreach ($domains as $d): ?>
          <option <?= $d === strtolower((string) $form['domain']) ? 'selected' : '' ?>><?= $e($d) ?></option>
        <?php endforeach ?>
      </select>
    </span>
  </label>
  <fieldset>
    <legend>When mail arrives</legend>
    <?php foreach (['active' => 'Forward it to me', 'webform' => 'Bounce it, and offer the sender a one-time form to reach me', 'disabled' => 'Drop it silently'] as $v => $label): ?>
      <label class="radio"><input type="radio" name="state" value="<?= $v ?>" <?= $form['state'] === $v ? 'checked' : '' ?>> <?= $e($label) ?></label>
    <?php endforeach ?>
  </fieldset>
  <label>Expires on <small>(leave empty for never; expired addresses drop mail)</small>
    <input type="date" name="expires_on" value="<?= $e($form['expires_on'] ?? '') ?>"></label>
  <fieldset>
    <legend>Logging</legend>
    <?php foreach (['none' => 'Nothing', 'stats' => 'Count and summary', 'headers' => 'Summary and headers', 'spool' => 'Full messages (kept for a short time)'] as $v => $label): ?>
      <label class="radio"><input type="radio" name="logging" value="<?= $v ?>" <?= $form['logging'] === $v ? 'checked' : '' ?>> <?= $e($label) ?></label>
    <?php endforeach ?>
  </fieldset>
  <label>Description <small>(e.g. which site you gave it to)</small>
    <input name="description" maxlength="255" value="<?= $e($form['description']) ?>"></label>
  <button type="submit"><?= $id === null ? 'Add address' : 'Save changes' ?></button>
</form>
<?php if ($id !== null): ?>
<form method="post" action="/addresses/<?= (int) $id ?>/delete" class="danger"
      data-confirm="Delete this address? Mail to it will bounce.">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <button type="submit" class="danger">Delete address</button>
</form>
<?php endif ?>
