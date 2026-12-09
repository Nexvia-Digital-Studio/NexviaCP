<?php
$nx_auth_step = 0;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form method="get" action="/reset/" class="nx-auth-form">
	<div class="nx-auth-head">
		<h1 class="login-title">
			<?= tohtml(_("Forgot Password")) ?>
		</h1>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
	<p class="inline-success nx-auth-success">
		<i class="fas fa-circle-check"></i>
		<span><?= tohtml(_("Password reset code has been sent to your email address")) ?></span>
	</p>
	<div class="nx-auth-field">
		<input type="hidden" name="action" value="confirm">
		<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
		<input type="hidden" name="user" value="<?= tohtml($_GET["user"] ?? "") ?>">
		<label for="code" class="form-label"><?= tohtml(_("Reset Code")) ?></label>
		<div class="nx-input-wrap">
			<i class="fas fa-key nx-input-icon" aria-hidden="true"></i>
			<input type="text" class="form-control u-text-mono" name="code" id="code" required autofocus>
		</div>
	</div>
	<div class="nx-auth-actions">
		<button type="submit" class="button nx-auth-submit">
			<span><?= tohtml(_("Confirm")) ?></span>
			<i class="fas fa-check"></i>
		</button>
		<a href="/reset/" class="button button-secondary nx-auth-back">
			<i class="fas fa-arrow-left"></i>
			<span><?= tohtml(_("Back")) ?></span>
		</a>
	</div>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
