<h1>Choose a new password</h1>
<form method="post" action="/reset" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="token" value="<?= $e($token) ?>">
  <label>New password <input type="password" name="password" minlength="10" required autocomplete="new-password"></label>
  <label>Again <input type="password" name="password2" minlength="10" required autocomplete="new-password"></label>
  <button type="submit">Save password</button>
</form>
