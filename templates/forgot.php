<h1>Reset your password</h1>
<form method="post" action="/forgot" class="card narrow">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <label>Your forwarding email address <input type="email" name="email" required autocomplete="email"></label>
  <button type="submit">Email me a reset link</button>
</form>
