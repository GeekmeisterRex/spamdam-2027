<h1>Send a short message</h1>
<p>The address you wrote to is closed. You can send one short message here and it will be forwarded to its owner.</p>
<form method="post" action="/flare" class="card">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="token" value="<?= $e($token) ?>">
  <label>Your email address <input type="email" name="sender" required value="<?= $e($form['sender'] ?? '') ?>"></label>
  <label>Subject <input name="subject" maxlength="150" required value="<?= $e($form['subject'] ?? '') ?>"></label>
  <label>Message <textarea name="message" rows="10" maxlength="5000" required><?= $e($form['message'] ?? '') ?></textarea></label>
  <?php /* Honeypot: hidden by CSS (.hp). People leave it empty; bots that fill every field get rejected. */ ?>
  <label class="hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
  <button type="submit">Send</button>
</form>
