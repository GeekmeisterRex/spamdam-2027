<h1>My account</h1>
<form method="post" action="/account" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <label>First name <input name="first_name" value="<?= $e($form['first_name']) ?>"></label>
  <label>Last name <input name="last_name" value="<?= $e($form['last_name']) ?>"></label>
  <label>Forward mail to <input type="email" name="email" required value="<?= $e($form['email']) ?>"></label>
  <fieldset>
    <legend>Change password (optional)</legend>
    <label>New password <input type="password" name="new_password" minlength="10" autocomplete="new-password"></label>
    <label>Again <input type="password" name="new_password2" minlength="10" autocomplete="new-password"></label>
  </fieldset>
  <label>Current password <small>(needed to change email or password)</small>
    <input type="password" name="current_password" autocomplete="current-password"></label>
  <button type="submit">Save</button>
</form>
