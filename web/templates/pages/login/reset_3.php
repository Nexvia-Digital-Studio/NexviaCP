<?php
$nx_auth_step = 0;
require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-start.php";
?>
<form method="post" class="nx-auth-form">
	<div class="nx-auth-head">
		<h1 class="login-title">
			<?= tohtml(_("Forgot Password")) ?>
		</h1>
		<p class="nx-auth-subtitle">
			<?= tohtml($nx_auth_tr("Choose a strong new password for your account.", "Hesabınız için güçlü bir yeni parola belirleyin.")) ?>
		</p>
	</div>
	<?php if (!empty($error)) { ?>
		<p class="error nx-auth-error"><i class="fas fa-circle-exclamation"></i><span><?= tohtml($error) ?></span></p>
	<?php } ?>
	<div class="nx-auth-field">
		<input type="hidden" name="action" value="confirm">
		<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
		<input type="hidden" name="user" value="<?= tohtml($_GET["user"] ?? "") ?>">
		<input type="hidden" name="code" value="<?= tohtml($_GET["code"] ?? "") ?>">
		<label for="password" class="form-label"><?= tohtml(_("New Password")) ?></label>
		<div class="nx-input-wrap has-trailing">
			<i class="fas fa-lock nx-input-icon" aria-hidden="true"></i>
			<input type="password" class="form-control" name="password" id="password" autocomplete="new-password" required autofocus>
			<button type="button" class="nx-input-trailing" data-toggle-password="password" aria-label="<?= tohtml($nx_auth_tr("Show password", "Parolayı göster")) ?>">
				<i class="fas fa-eye"></i>
			</button>
		</div>
	</div>
	<div class="nx-auth-field">
		<label for="password_confirm" class="form-label"><?= tohtml(_("Confirm Password")) ?></label>
		<div class="nx-input-wrap has-trailing">
			<i class="fas fa-lock nx-input-icon" aria-hidden="true"></i>
			<input type="password" class="form-control" name="password_confirm" id="password_confirm" autocomplete="new-password" required>
			<button type="button" class="nx-input-trailing" data-toggle-password="password_confirm" aria-label="<?= tohtml($nx_auth_tr("Show password", "Parolayı göster")) ?>">
				<i class="fas fa-eye"></i>
			</button>
		</div>
	</div>
	<div class="nx-auth-actions">
		<button type="submit" class="button nx-auth-submit">
			<span><?= tohtml(_("Reset")) ?></span>
			<i class="fas fa-check"></i>
		</button>
		<a href="/login/" class="button button-secondary nx-auth-back">
			<i class="fas fa-arrow-left"></i>
			<span><?= tohtml(_("Back")) ?></span>
		</a>
	</div>
</form>
<?php require $_SERVER["HESTIA"] . "/web/templates/includes/login-shell-end.php"; ?>
