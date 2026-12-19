<h1>Log in</h1>
<form method="post" action="/login" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <label>Email or username <input name="login" autocomplete="username" required value="<?= $e($login ?? '') ?>"></label>
  <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
  <button type="submit">Log in</button>
  <p><a href="/forgot">Forgot your password?</a></p>
</form>
