<h1><?= $e($title) ?></h1>
<form method="post" action="<?= $id === null ? '/admin/users' : '/admin/users/' . (int) $id ?>" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <label>Username <input name="username" required value="<?= $e($form['username']) ?>"></label>
  <label>First name <input name="first_name" value="<?= $e($form['first_name']) ?>"></label>
  <label>Last name <input name="last_name" value="<?= $e($form['last_name']) ?>"></label>
  <label>Forward mail to <input type="email" name="email" required value="<?= $e($form['email']) ?>"></label>
  <label>Address prefix <input name="prefix" required value="<?= $e($form['prefix']) ?>"></label>
  <label>Domain
    <select name="domain">
      <?php foreach ($domains as $d): ?>
        <option <?= $d === strtolower((string) $form['domain']) ? 'selected' : '' ?>><?= $e($d) ?></option>
      <?php endforeach ?>
    </select>
  </label>
  <label class="radio"><input type="checkbox" name="is_admin" value="1" <?= (int) $form['is_admin'] ? 'checked' : '' ?>> Administrator</label>
  <fieldset>
    <legend><?= $id === null ? 'Password' : 'Set a new password (optional)' ?></legend>
    <label>Password <input type="password" name="password" minlength="10" <?= $id === null ? 'required' : '' ?> autocomplete="new-password"></label>
    <label>Again <input type="password" name="password2" minlength="10" <?= $id === null ? 'required' : '' ?> autocomplete="new-password"></label>
  </fieldset>
  <button type="submit"><?= $id === null ? 'Add user' : 'Save changes' ?></button>
</form>
<?php if ($id !== null && (int) $id !== (int) $user['id']): ?>
<form method="post" action="/admin/users/<?= (int) $id ?>/delete" class="danger"
      data-confirm="Delete this user and all of their addresses?">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <button type="submit" class="danger">Delete user</button>
</form>
<?php endif ?>
